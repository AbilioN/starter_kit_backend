<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\FilterPresets\FilterPresetScreens;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Admin\Authorization\CheckAdminPermissionUseCase;
use App\Application\UseCases\FilterPreset\ListFilterPresetsUseCase;
use App\Application\UseCases\FilterPreset\SaveFilterPresetUseCase;
use App\Http\Controllers\Controller;
use App\Models\FilterPreset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Saved filters — a screen's query under a name, for one admin or for
 * everyone (CRM roadmap 2.2).
 *
 * Every route first requires the SCREEN's own read permission: a preset is a
 * way of using a screen, so someone who cannot open the agenda has no agenda
 * filters to save, list or change.
 */
class FilterPresetController extends Controller
{
    private const MANAGE_SHARED = 'filter-preset-manage';

    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private CheckAdminPermissionUseCase $permissions,
        private FieldViewerFactory $viewers,
        private FilterPresetScreens $screens,
        private SaveFilterPresetUseCase $save,
    ) {}

    public function index(Request $request, ListFilterPresetsUseCase $list): JsonResponse
    {
        $data = $request->validate([
            'screen' => ['required', 'string', Rule::in($this->screens->keys())],
        ]);

        $this->authorizeScreen($request, $data['screen']);

        return response()->json([
            'success' => true,
            'data' => $list->execute(
                $data['screen'],
                (string) $request->user()->id,
                $this->viewers->forAdmin($request->user()),
                $this->canManageShared($request),
            ),
            // Whether this admin may publish, so the panel can offer the
            // switch or leave it out rather than offer one that fails.
            'can_manage_shared' => $this->canManageShared($request),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'screen' => ['required', 'string', Rule::in($this->screens->keys())],
            'name' => ['required', 'string', 'max:80'],
            'filters' => ['present', 'array'],
            'is_shared' => ['sometimes', 'boolean'],
        ]);

        $this->authorizeScreen($request, $data['screen']);

        $preset = $this->save->create(
            screen: $data['screen'],
            name: $data['name'],
            filters: $data['filters'],
            shared: (bool) ($data['is_shared'] ?? false),
            adminId: (string) $request->user()->id,
            viewer: $this->viewers->forAdmin($request->user()),
            canManageShared: $this->canManageShared($request),
        );

        return response()->json(['success' => true, 'data' => $this->present($request, $preset)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $preset = FilterPreset::findOrFail($id);
        $this->authorizeScreen($request, $preset->screen);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'filters' => ['sometimes', 'array'],
            'is_shared' => ['sometimes', 'boolean'],
        ]);

        $preset = $this->save->update(
            preset: $preset,
            name: $data['name'] ?? null,
            filters: $data['filters'] ?? null,
            shared: array_key_exists('is_shared', $data) ? (bool) $data['is_shared'] : null,
            adminId: (string) $request->user()->id,
            viewer: $this->viewers->forAdmin($request->user()),
            canManageShared: $this->canManageShared($request),
        );

        return response()->json(['success' => true, 'data' => $this->present($request, $preset)]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $preset = FilterPreset::findOrFail($id);
        $this->authorizeScreen($request, $preset->screen);

        $this->save->delete($preset, (string) $request->user()->id, $this->canManageShared($request));

        return response()->json(['success' => true, 'data' => ['message' => 'Filter removed']]);
    }

    private function authorizeScreen(Request $request, string $screen): void
    {
        $this->authorize->execute(
            AdminFactory::createFromModel($request->user()),
            $this->screens->readPermission($screen),
        );
    }

    private function canManageShared(Request $request): bool
    {
        return $this->permissions->execute(AdminFactory::createFromModel($request->user()), self::MANAGE_SHARED);
    }

    /** @return array<string, mixed> */
    private function present(Request $request, FilterPreset $preset): array
    {
        return ListFilterPresetsUseCase::present($preset, (string) $request->user()->id, $this->canManageShared($request));
    }
}
