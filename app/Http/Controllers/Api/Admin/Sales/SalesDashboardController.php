<?php

namespace App\Http\Controllers\Api\Admin\Sales;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Sales\SalesDashboard;
use App\Application\Sales\SalesFilters;
use App\Application\Services\AdminFactory;
use App\Application\Services\TenantClock;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Admin\Authorization\CheckAdminPermissionUseCase;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Pipeline;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The sales dashboard (root docs/34 §3). Reading it needs `deal-read`; the
 * figures are over the deals the reader can read, so a restricted seller
 * sees their own and a `deal-read-all` reader sees everyone's.
 */
class SalesDashboardController extends Controller
{
    /** The longest period one request may ask about. */
    public const MAX_DAYS = 3 * 366;

    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private CheckAdminPermissionUseCase $permissions,
        private FieldViewerFactory $viewers,
        private SalesDashboard $dashboard,
        private TenantClock $clock,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $actor = AdminFactory::createFromModel($request->user());
        $this->authorize->execute($actor, 'deal-read');

        $viewer = $this->viewers->forAdmin($request->user());
        $readsAll = $viewer->readsEveryRow('deals');

        // Asked for by someone who reads only their own deals, one person's
        // figures are a refusal, not a filter quietly dropped.
        if ($request->filled('assigned_admin_id') && ! $readsAll) {
            throw new AuthorizationException(__('sales.person_needs_read_all'));
        }

        $validated = $request->validate([
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'pipeline_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'assigned_admin_id' => ['sometimes', 'nullable', 'string', Rule::exists('admins', 'id')],
            'group_by' => ['sometimes', 'nullable', 'string', Rule::in(array_column($this->dashboard->groupOptions($viewer), 'key'))],
        ]);

        $zone = $this->clock->zone();
        $today = $this->clock->now()->toDateString();
        $to = $validated['to'] ?? $today;
        $from = $validated['from'] ?? CarbonImmutable::parse($to)->startOfMonth()->subMonths(11)->toDateString();

        if ($to < $from) {
            throw ValidationException::withMessages(['to' => __('sales.to_before_from')]);
        }
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => __('sales.period_too_long', ['years' => 3])]);
        }

        $person = $validated['assigned_admin_id'] ?? null;

        $filters = new SalesFilters(
            from: CarbonImmutable::parse($from, $zone)->startOfDay()->utc(),
            until: CarbonImmutable::parse($to, $zone)->addDay()->startOfDay()->utc(),
            zone: $zone,
            pipeline: $this->pipeline($validated['pipeline_id'] ?? null),
            personId: $person,
            groupBy: $validated['group_by'] ?? SalesFilters::SOURCE,
        );

        $data = $this->dashboard->build(
            $viewer,
            $filters,
            $readsAll ? ($person !== null ? 'person' : 'all') : 'own',
            $this->permissions->execute($actor, 'event-read'),
        );

        $data['people'] = $readsAll
            ? Admin::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Admin $a) => ['id' => (string) $a->id, 'name' => $a->name])->values()->all()
            : null;

        return response()->json(['success' => true, 'data' => $data]);
    }

    /** `all` for every pipeline; nothing for the default one. */
    private function pipeline(?string $id): ?Pipeline
    {
        if ($id === 'all') {
            return null;
        }

        if ($id !== null && $id !== '') {
            return Pipeline::query()->find($id)
                ?? throw ValidationException::withMessages(['pipeline_id' => __('validation.exists', ['attribute' => 'pipeline'])]);
        }

        return Pipeline::query()->where('is_default', true)->first()
            ?? Pipeline::query()->where('is_active', true)->orderBy('position')->first();
    }
}
