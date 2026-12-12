<?php

namespace App\Http\Controllers\Api\Admin\Plans;

use App\Application\Plans\PlanStore;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Plans\SavePlanDocumentUseCase;
use App\Domain\Exceptions\CrmConflictException;
use App\Domain\Plans\PlanOwner;
use App\Http\Controllers\Controller;
use App\Models\Resource;
use App\Models\SpaceLayout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A space's layouts: named furniture arrangements kept as templates (root
 * docs/28 §6). Reading needs `resource-read`; everything else
 * `resource-manage`. Retired, never deleted.
 */
class LayoutController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private SavePlanDocumentUseCase $plans,
        private PlanStore $store,
    ) {}

    public function store(Request $request, string $resourceId): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'copy_from' => ['sometimes', 'nullable', 'string', 'max:36'],
        ]);

        $resource = Resource::findOrFail($resourceId);

        if ($resource->kind !== Resource::SPACE) {
            throw new CrmConflictException(__('plans.not_a_space'));
        }

        $source = isset($data['copy_from']) ? SpaceLayout::where('resource_id', $resource->id)->findOrFail($data['copy_from']) : null;

        $layout = $this->create($resource, $data['name'], $source, (string) $request->user()->id);

        return response()->json(['success' => true, 'data' => self::present($layout)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-read');

        $layout = SpaceLayout::with('resource')->findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->detail($layout)]);
    }

    public function saveDocument(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $data = $request->validate([
            'base_version' => ['required', 'integer', 'min:0'],
            'document' => ['required', 'array'],
            'structure_version' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $layout = SpaceLayout::with('resource')->findOrFail($id);

        $this->plans->saveLayout(
            $layout,
            (int) $data['base_version'],
            $request->input('document'),
            isset($data['structure_version']) ? (int) $data['structure_version'] : null,
            (string) $request->user()->id,
        );

        return response()->json(['success' => true, 'data' => $this->detail($layout->refresh()->load('resource'))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'position' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'accepted'],
        ]);

        $layout = SpaceLayout::with('resource')->findOrFail($id);
        $layout->update($data);

        return response()->json(['success' => true, 'data' => self::present($layout)]);
    }

    public function retire(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $layout = SpaceLayout::with('resource')->findOrFail($id);
        $layout->update(['is_active' => false]);

        return response()->json(['success' => true, 'data' => self::present($layout)]);
    }

    public function duplicate(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $data = $request->validate(['name' => ['sometimes', 'string', 'max:120']]);

        $source = SpaceLayout::with('resource')->findOrFail($id);
        $name = $data['name'] ?? __('plans.copy_of', ['name' => $source->name]);

        $layout = $this->create($source->resource, mb_substr($name, 0, 120), $source, (string) $request->user()->id);

        return response()->json(['success' => true, 'data' => self::present($layout)], 201);
    }

    /** @return array<string, mixed> */
    public static function present(SpaceLayout $layout): array
    {
        return [
            'id' => (string) $layout->id,
            'resource_id' => (string) $layout->resource_id,
            'name' => $layout->name,
            'current_version' => $layout->current_version,
            'structure_version' => $layout->structure_version,
            'stale' => $layout->isStale(),
            'capacity_seated' => $layout->capacity_seated,
            'capacity_standing' => $layout->capacity_standing,
            'element_count' => $layout->element_count,
            'extras_total' => (string) $layout->extras_total,
            'position' => $layout->position,
            'is_active' => $layout->is_active,
            'updated_at' => $layout->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(SpaceLayout $layout): array
    {
        $structure = $this->store->structure($layout->resource);
        $latest = $this->store->latest(PlanOwner::LAYOUT, (string) $layout->id);
        $document = $latest === null
            ? PlanOwner::emptyDocument((int) $structure['document']['bounds']['w'], (int) $structure['document']['bounds']['h'])
            : PlanStore::withObjects($latest->document);

        return self::present($layout) + [
            'document' => $document,
            'summary' => PlanStore::summaryWithObjects($latest?->summary),
            'updated_by' => $this->store->author($latest?->created_by_admin_id),
            'resource' => ['id' => (string) $layout->resource->id, 'name' => $layout->resource->name],
            'structure' => ['version' => $structure['version'], 'document' => $structure['document']],
        ];
    }

    private function create(Resource $resource, string $name, ?SpaceLayout $source, string $adminId): SpaceLayout
    {
        return DB::transaction(function () use ($resource, $name, $source, $adminId) {
            $layout = SpaceLayout::create([
                'resource_id' => $resource->id,
                'name' => $name,
                'position' => (int) SpaceLayout::where('resource_id', $resource->id)->max('position') + 1,
                'structure_version' => $resource->structure_version,
            ]);

            if ($source !== null) {
                $this->plans->copyLayout($source, $layout, $adminId);
            }

            return $layout->refresh()->load('resource');
        });
    }

    private function can(Request $request, string $permission): void
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), $permission);
    }
}
