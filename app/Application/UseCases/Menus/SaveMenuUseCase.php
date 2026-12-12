<?php

namespace App\Application\UseCases\Menus;

use App\Application\Platform\ConnectedTenant;
use App\Models\Menu;
use App\Models\MenuGroup;
use App\Models\MenuOption;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The tenant's menu catalogue (root docs/30 §4.1, §4.7).
 *
 * A menu is saved whole: groups and options that carry an `id` are updated
 * (and active again if they had been retired), those without one are
 * created, and the menu's existing ones left out are retired — never
 * deleted, because event selections point at them. Each row is saved one by
 * one, never in bulk, so every change reaches the audit log.
 */
class SaveMenuUseCase
{
    public function __construct(private ConnectedTenant $tenant) {}

    /** @param array<string, mixed> $data */
    public function create(array $data): Menu
    {
        return DB::transaction(function () use ($data) {
            $menu = new Menu(['position' => (int) Menu::query()->max('position') + 1]);

            return $this->write($menu, $data);
        });
    }

    /** @param array<string, mixed> $data */
    public function update(Menu $menu, array $data): Menu
    {
        return DB::transaction(fn () => $this->write(Menu::query()->whereKey($menu->id)->lockForUpdate()->firstOrFail(), $data));
    }

    public function retire(Menu $menu): Menu
    {
        $menu->is_active = false;
        $menu->save();

        return $this->fresh($menu);
    }

    /** One photo per menu, on the public disk (its clients see it); the old file goes. */
    public function setPhoto(Menu $menu, UploadedFile $photo): Menu
    {
        $subdomain = (string) ($this->tenant->get()?->subdomain ?? 'tenant');
        $extension = strtolower($photo->extension() ?: 'jpg');
        $path = Storage::disk('public')->putFileAs("menus/{$subdomain}", $photo, Str::uuid().'.'.$extension);

        $old = $menu->photo_path;
        $menu->photo_path = $path;
        $menu->save();

        $this->deleteFile($old);

        return $this->fresh($menu);
    }

    public function removePhoto(Menu $menu): Menu
    {
        $old = $menu->photo_path;
        $menu->photo_path = null;
        $menu->save();

        $this->deleteFile($old);

        return $this->fresh($menu);
    }

    /**
     * The order clients see: the menus named first, in that order, then the
     * rest as they were.
     *
     * @param  array<int, string>  $ids
     */
    public function reorder(array $ids): void
    {
        $ids = array_values(array_unique($ids));
        $known = Menu::query()->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (string) $id)->all();

        if (count($known) !== count($ids)) {
            throw ValidationException::withMessages(['ids' => __('menus.validation.unknown_menu')]);
        }

        DB::transaction(function () use ($ids) {
            $rest = Menu::query()->whereNotIn('id', $ids)->orderBy('position')->orderBy('name')->get();
            $position = 0;

            foreach ([...array_map(fn ($id) => Menu::findOrFail($id), $ids), ...$rest->all()] as $menu) {
                if ($menu->position !== $position) {
                    $menu->position = $position;
                    $menu->save();
                }

                $position++;
            }
        });
    }

    public function fresh(Menu $menu): Menu
    {
        return Menu::query()->with('groups.options')->findOrFail($menu->id);
    }

    /** @param array<string, mixed> $data */
    private function write(Menu $menu, array $data): Menu
    {
        $menu->fill([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price_per_person' => $data['price_per_person'] ?? null,
            'for_children' => (bool) ($data['for_children'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);
        $menu->save();

        $existing = $menu->groups()->with('options')->get()->keyBy(fn (MenuGroup $g) => (string) $g->id);
        $kept = [];

        foreach (array_values($data['groups'] ?? []) as $g => $groupData) {
            $group = $this->owned($existing, $groupData['id'] ?? null, "groups.{$g}.id") ?? new MenuGroup(['menu_id' => $menu->id]);

            $group->fill([
                'name' => $groupData['name'],
                'min_choices' => (int) ($groupData['min_choices'] ?? 0),
                'max_choices' => (int) ($groupData['max_choices'] ?? 1),
                'per_guest' => (bool) ($groupData['per_guest'] ?? false),
                'is_active' => true,
                'position' => $g,
            ]);
            $group->save();
            $kept[] = (string) $group->id;

            $this->writeOptions($group, $existing->get((string) $group->id)?->options->keyBy(fn (MenuOption $o) => (string) $o->id) ?? collect(), $groupData['options'] ?? [], "groups.{$g}");
        }

        foreach ($existing as $id => $group) {
            if (! in_array($id, $kept, true) && $group->is_active) {
                $group->is_active = false;
                $group->save();
            }
        }

        return $this->fresh($menu);
    }

    /**
     * @param  \Illuminate\Support\Collection<string, MenuOption>  $existing
     * @param  array<int, array<string, mixed>>  $options
     */
    private function writeOptions(MenuGroup $group, $existing, array $options, string $path): void
    {
        $kept = [];

        foreach (array_values($options) as $o => $optionData) {
            $option = $this->owned($existing, $optionData['id'] ?? null, "{$path}.options.{$o}.id") ?? new MenuOption(['group_id' => $group->id]);

            $option->fill([
                'name' => $optionData['name'],
                'description' => $optionData['description'] ?? null,
                'tags' => array_values(array_unique($optionData['tags'] ?? [])),
                'allergens' => array_values(array_unique($optionData['allergens'] ?? [])),
                'extra_price' => $optionData['extra_price'] ?? null,
                'is_active' => true,
                'position' => $o,
            ]);
            $option->save();
            $kept[] = (string) $option->id;
        }

        foreach ($existing as $id => $option) {
            if (! in_array($id, $kept, true) && $option->is_active) {
                $option->is_active = false;
                $option->save();
            }
        }
    }

    /**
     * The row an `id` names, which must be one of this menu's (or this
     * group's): an id from elsewhere never moves a dish between menus.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Support\Collection<string, T>  $existing
     * @return T|null
     */
    private function owned($existing, mixed $id, string $key)
    {
        if ($id === null || $id === '') {
            return null;
        }

        return $existing->get((string) $id) ?? throw ValidationException::withMessages([$key => __('menus.validation.not_part_of_menu')]);
    }

    private function deleteFile(?string $path): void
    {
        if ($path !== null && $path !== '' && ! preg_match('#^https?://#', $path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
