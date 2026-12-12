<?php

namespace App\Http\Controllers\Api\Admin\Menus;

use App\Application\Menus\MenuPresenter;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Admin\Authorization\CheckAdminPermissionUseCase;
use App\Application\UseCases\Menus\SaveMenuUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Http\Controllers\Controller;
use App\Models\Menu;
use App\Models\MenuGroup;
use App\Models\MenuOption;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The tenant's menus (root docs/30 §4.1, §4.7).
 *
 * Read by whoever builds an event's menu (`menu-manage`, `deal-update` or
 * `event-manage`); written with `menu-manage`. Retired, never deleted.
 */
class MenuController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private CheckAdminPermissionUseCase $permissions,
        private SaveMenuUseCase $menus,
        private MenuPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->permissions->executeAny(AdminFactory::createFromModel($request->user()), ['menu-manage', 'deal-update', 'event-manage'])) {
            throw new AuthorizationException('Unauthorized.');
        }

        $all = $request->boolean('include_retired');

        $menus = Menu::query()
            ->with('groups.options')
            ->when(! $all, fn ($q) => $q->where('is_active', true))
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $menus->map(fn (Menu $m) => $this->present($m, $all))->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertManage($request);

        $menu = $this->menus->create($request->validate($this->rules()));

        return response()->json(['success' => true, 'data' => $this->present($menu)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->assertManage($request);
        $menu = Menu::findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->present($this->menus->update($menu, $request->validate($this->rules())))]);
    }

    public function retire(Request $request, string $id): JsonResponse
    {
        $this->assertManage($request);

        return response()->json(['success' => true, 'data' => $this->present($this->menus->retire(Menu::findOrFail($id)), true)]);
    }

    public function storePhoto(Request $request, string $id): JsonResponse
    {
        $this->assertManage($request);
        $menu = Menu::findOrFail($id);

        $request->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120']]);

        return response()->json(['success' => true, 'data' => $this->present($this->menus->setPhoto($menu, $request->file('photo')), true)]);
    }

    public function destroyPhoto(Request $request, string $id): JsonResponse
    {
        $this->assertManage($request);

        return response()->json(['success' => true, 'data' => $this->present($this->menus->removePhoto(Menu::findOrFail($id)), true)]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $this->assertManage($request);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['string', 'max:36'],
        ]);

        $this->menus->reorder($data['ids']);

        return $this->index($request);
    }

    /** @return array<string, mixed> */
    private function present(Menu $menu, bool $withRetired = false): array
    {
        $menu->loadMissing('groups.options');

        return $this->presenter->menu(
            $menu,
            $withRetired ? null : fn (MenuGroup $g) => $g->is_active,
            $withRetired ? null : fn (MenuOption $o) => $o->is_active,
        );
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'price_per_person' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'for_children' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'groups' => ['present', 'array', 'max:30'],
            'groups.*.id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'groups.*.name' => ['required', 'string', 'max:120'],
            'groups.*.min_choices' => ['required', 'integer', 'min:0', 'max:100'],
            'groups.*.max_choices' => ['required', 'integer', 'min:1', 'max:100', 'gte:groups.*.min_choices'],
            'groups.*.per_guest' => ['sometimes', 'boolean'],
            'groups.*.options' => ['present', 'array', 'max:100'],
            'groups.*.options.*.id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'groups.*.options.*.name' => ['required', 'string', 'max:160'],
            'groups.*.options.*.description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'groups.*.options.*.tags' => ['sometimes', 'array', 'max:'.count(Menu::TAGS)],
            'groups.*.options.*.tags.*' => ['string', Rule::in(Menu::TAGS)],
            'groups.*.options.*.allergens' => ['sometimes', 'array', 'max:'.count(Menu::ALLERGENS)],
            'groups.*.options.*.allergens.*' => ['string', Rule::in(Menu::ALLERGENS)],
            'groups.*.options.*.extra_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
        ];
    }

    private function assertManage(Request $request): void
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'menu-manage');
    }
}
