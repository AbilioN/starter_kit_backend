<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\UseCases\CustomField\FilterByCustomFieldsUseCase;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Admin\Authorization\CheckAdminPermissionUseCase;
use App\Application\UseCases\Agenda\BuildAgendaUseCase;
use App\Helpers\Settings;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One endpoint returns the whole agenda screen.
 *
 * Every navigation — a different week, a different grouping, a filter — returns
 * the entire state rather than a diff. It costs bandwidth and buys the absence
 * of a whole class of bug where the client and the server disagree about what
 * is on screen.
 *
 * The view and the date arrive as query parameters, not session state. MADCRM
 * keeps them in the session and the study says to change it: in the URL an
 * agenda view is linkable, and two tabs stop fighting over one cursor.
 */
class AgendaController extends Controller
{
    public function __construct(
        private BuildAgendaUseCase $buildAgenda,
        private AuthorizeActionUseCase $authorize,
        private CheckAdminPermissionUseCase $checkPermission,
        private FieldViewerFactory $viewers,
        private FilterByCustomFieldsUseCase $customFieldFilter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $admin = AdminFactory::createFromModel($request->user());
        $this->authorize->execute($admin, 'appointment-read');

        // Free on every plan, so this is a vertical hiding a screen it has no
        // use for rather than a paywall. Refused with a machine-readable code:
        // a feature that is off must SAY so, not answer with an empty diary —
        // the silent-skip mistake that made the AI chat look broken for three
        // days in August.
        // Absence means ON, matching the plan form: a tenant provisioned
        // before the agenda existed has no such row, and defaulting it off
        // would take the feature away from everyone who predates it.
        if (! (bool) Settings::get('features.agenda', true)) {
            return response()->json([
                'success' => false,
                'message' => 'The agenda is not enabled for this workspace.',
                'error' => 'feature_disabled',
                'feature' => 'agenda',
            ], 403);
        }

        $validated = $request->validate([
            'view' => ['sometimes', 'in:day,week,month'],
            'date' => ['sometimes', 'date'],
            'group_by' => ['sometimes', 'nullable', 'in:assigned_admin,type,status,city'],
            'type_id' => ['sometimes', 'nullable', 'string'],
            'status_id' => ['sometimes', 'nullable', 'string'],
            'assigned_admin_id' => ['sometimes', 'nullable', 'string'],
            // Several assignees — "my team". `me` stands for whoever is asking,
            // so one shared filter means "mine" for everyone who opens it.
            'assigned_admin_ids' => ['sometimes', 'nullable', 'array', 'max:100'],
            'assigned_admin_ids.*' => ['string', 'max:36'],
            // Free text over title, description and address.
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            // The tenant's own fields. Shape only here — WHICH keys are
            // allowed, and what each value must look like, is the catalogue's
            // answer and is decided per reader in
            // FilterByCustomFieldsUseCase. A key this reader may not see gets
            // the same 422 an invented key does, never a 403: a filter that
            // narrows results is an oracle that reads a hidden field's value
            // without ever putting it in a response.
            'custom' => ['sometimes', 'array'],
        ]);

        $customFilters = $this->customFieldFilter->parse(
            'appointments',
            (array) $request->input('custom', []),
            $this->viewers->forAdmin($request->user()),
        );

        $agenda = $this->buildAgenda->execute(
            view: $validated['view'] ?? 'week',
            date: CarbonImmutable::parse($validated['date'] ?? 'today'),
            filters: array_filter([
                'type_id' => $validated['type_id'] ?? null,
                'status_id' => $validated['status_id'] ?? null,
                'assigned_admin_ids' => $this->assignees($validated, (string) $request->user()->id),
                'q' => isset($validated['q']) ? trim($validated['q']) : null,
            ]) + ($customFilters === [] ? [] : ['custom' => $customFilters]),
            groupBy: $validated['group_by'] ?? null,
            // Card menus are filtered by what this admin may actually do, so a
            // card never offers an action that would be refused when clicked.
            allows: fn (?string $slug) => $slug === null
                || $this->checkPermission->execute($admin, $slug),
            // Built here, once per request, and never memoised on the
            // container: a viewer held by a singleton on a long-lived Horizon
            // worker would carry one tenant's admin into the next tenant's
            // job — the settings-cache bug with a worse blast radius.
            viewer: $this->viewers->forAdmin($request->user()),
        );

        return response()->json(['success' => true, 'data' => $agenda]);
    }

    /**
     * The single `assigned_admin_id` this endpoint always took, and the list
     * that arrived with saved filters, as one list — `me` resolved to whoever
     * is asking.
     *
     * @param  array<string, mixed>  $validated
     * @return array<int, string>
     */
    private function assignees(array $validated, string $me): array
    {
        $ids = array_merge(
            (array) ($validated['assigned_admin_ids'] ?? []),
            isset($validated['assigned_admin_id']) ? [$validated['assigned_admin_id']] : [],
        );

        return array_values(array_unique(array_map(
            fn (string $id) => $id === 'me' ? $me : $id,
            array_filter($ids, fn ($id) => is_string($id) && $id !== ''),
        )));
    }
}
