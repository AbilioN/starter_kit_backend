<?php

namespace App\Http\Controllers\Api\Admin\Plans;

use App\Application\Plans\PlanStore;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Plans\SavePlanDocumentUseCase;
use App\Http\Controllers\Controller;
use App\Models\Resource;
use App\Models\SpaceLayout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Resources and a space's structure (root docs/28 §3 and §6).
 *
 * `resource-read` to see them, `resource-manage` to create, change, retire
 * and draw. The list (and a resource's layouts) is also readable by whoever
 * may book a date, since a booking form chooses from it. Retire, never delete: layouts (and later bookings) point here.
 */
class ResourceController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private SavePlanDocumentUseCase $plans,
        private PlanStore $store,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->canChoose($request);

        $data = $request->validate(['include_retired' => ['sometimes', 'boolean']]);

        $resources = Resource::query()
            ->withCount(['layouts as layout_count' => fn ($q) => $q->where('is_active', true)])
            ->when(! ($data['include_retired'] ?? false), fn ($q) => $q->where('is_active', true))
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        return response()->json(['success' => true, 'data' => $resources->map(fn (Resource $r) => $this->resource($r))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $data = $request->validate($this->rules(creating: true));
        $data['position'] = (int) Resource::max('position') + 1;

        $resource = Resource::create($data);

        return response()->json(['success' => true, 'data' => $this->resource($resource->refresh())], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->canChoose($request);

        $resource = Resource::findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->resource($resource) + [
            'layouts' => $resource->layouts()->get()
                ->each(fn (SpaceLayout $l) => $l->setRelation('resource', $resource))
                ->map(fn (SpaceLayout $l) => LayoutController::present($l))
                ->values(),
        ]]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $data = $request->validate($this->rules(creating: false) + [
            'position' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'accepted'],
        ]);

        $resource = Resource::findOrFail($id);
        $resource->update($data);

        return response()->json(['success' => true, 'data' => $this->resource($resource->refresh())]);
    }

    public function retire(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $resource = Resource::findOrFail($id);
        $resource->update(['is_active' => false]);

        return response()->json(['success' => true, 'data' => $this->resource($resource)]);
    }

    public function structure(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-read');

        return response()->json(['success' => true, 'data' => $this->store->structure(Resource::findOrFail($id))]);
    }

    public function saveStructure(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $data = $request->validate([
            'base_version' => ['required', 'integer', 'min:0'],
            'document' => ['required', 'array'],
        ]);

        $resource = Resource::findOrFail($id);

        $saved = $this->plans->saveStructure($resource, (int) $data['base_version'], $request->input('document'), (string) $request->user()->id);

        return response()->json(['success' => true, 'data' => $this->store->present($saved)]);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:120'],
            'kind' => [$creating ? 'sometimes' : 'prohibited', Rule::in(Resource::KINDS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'booking_unit' => ['sometimes', Rule::in(Resource::BOOKING_UNITS)],
            'buffer_before_minutes' => ['sometimes', 'integer', 'min:0', 'max:10080'],
            'buffer_after_minutes' => ['sometimes', 'integer', 'min:0', 'max:10080'],
            'default_hold_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            // Adaptable (root docs/29 §5.5): the client may rearrange the
            // furniture of their own event's plan from the portal.
            'customer_can_rearrange' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The list of spaces and their layouts is also what a booking form picks
     * from, so whoever may book a date (for a deal, or for the tenant's own
     * event) may read it. The plans themselves stay behind `resource-read`.
     */
    private function canChoose(Request $request): void
    {
        $this->authorize->executeAny(AdminFactory::createFromModel($request->user()), ['resource-read', 'event-manage', 'deal-update']);
    }

    private function can(Request $request, string $permission): void
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), $permission);
    }

    /** @return array<string, mixed> */
    private function resource(Resource $resource): array
    {
        return [
            'id' => (string) $resource->id,
            'name' => $resource->name,
            'kind' => $resource->kind,
            'description' => $resource->description,
            'booking_unit' => $resource->booking_unit,
            'buffer_before_minutes' => $resource->buffer_before_minutes,
            'buffer_after_minutes' => $resource->buffer_after_minutes,
            'default_hold_days' => $resource->default_hold_days,
            'area_m2' => $resource->area_m2 === null ? null : (float) $resource->area_m2,
            'structure_version' => $resource->structure_version,
            'position' => $resource->position,
            'is_active' => $resource->is_active,
            'customer_can_rearrange' => (bool) $resource->customer_can_rearrange,
            'layout_count' => (int) ($resource->layout_count ?? $resource->layouts()->where('is_active', true)->count()),
            'created_at' => $resource->created_at?->toIso8601String(),
            'updated_at' => $resource->updated_at?->toIso8601String(),
        ];
    }
}
