<?php

namespace App\Application\Menus;

use App\Models\Menu;
use App\Models\MenuGroup;
use App\Models\MenuOption;
use Illuminate\Support\Collection;

/**
 * When a menu selection is valid, and when it is complete (root docs/30
 * §4.3).
 *
 * - **Invalid** — never saved: a menu not offered (or of the wrong kind), a
 *   group outside the chosen menus, an option outside its group or retired,
 *   more options than `max_choices`.
 * - **Incomplete** — saved as a draft, refused on submit and approve: no
 *   menu, or a group of a chosen menu with fewer than `min_choices`.
 *
 * Errors are keyed as the request is: `menu_id`, `child_menu_id`,
 * `options.<group_id>`.
 */
class MenuSelectionRules
{
    /**
     * @param  array{menu_id: ?string, child_menu_id: ?string, options: array<string, array<int, string>>}  $selection
     * @param  Collection<int, Menu>  $offered  the menus on offer, groups and options loaded
     * @return array<string, string> the errors of an invalid selection
     */
    public function invalid(array $selection, Collection $offered): array
    {
        $errors = [];
        $byId = $offered->keyBy(fn (Menu $m) => (string) $m->id);

        $adult = $selection['menu_id'] === null ? null : $byId->get($selection['menu_id']);
        $child = $selection['child_menu_id'] === null ? null : $byId->get($selection['child_menu_id']);

        if ($selection['menu_id'] !== null && $adult === null) {
            $errors['menu_id'] = __('menus.validation.not_offered');
        } elseif ($adult !== null && $adult->for_children) {
            $errors['menu_id'] = __('menus.validation.not_adult');
        }

        if ($selection['child_menu_id'] !== null && $child === null) {
            $errors['child_menu_id'] = __('menus.validation.not_offered');
        } elseif ($child !== null && ! $child->for_children) {
            $errors['child_menu_id'] = __('menus.validation.not_children');
        }

        $groups = $this->activeGroups(array_filter([$adult, $child]));

        foreach ($selection['options'] as $groupId => $optionIds) {
            $group = $groups->get((string) $groupId);
            $key = "options.{$groupId}";

            if ($group === null) {
                $errors[$key] = __('menus.validation.group_not_chosen');

                continue;
            }

            $active = $group->options->where('is_active', true)->map(fn (MenuOption $o) => (string) $o->id)->all();

            if (array_diff($optionIds, $active) !== []) {
                $errors[$key] = __('menus.validation.option_not_in_group');
            } elseif (count($optionIds) > $group->max_choices) {
                $errors[$key] = trans_choice('menus.validation.too_many', $group->max_choices, ['max' => $group->max_choices]);
            }
        }

        return $errors;
    }

    /**
     * What a valid selection still lacks before it can be submitted or
     * approved; a selection that is no longer valid (a menu retired since,
     * a dish taken off) lacks that too.
     *
     * @param  array{menu_id: ?string, child_menu_id: ?string, options: array<string, array<int, string>>}  $selection
     * @param  Collection<int, Menu>  $offered
     * @return array<string, string>
     */
    public function missing(array $selection, Collection $offered): array
    {
        $errors = $this->invalid($selection, $offered);

        if ($selection['menu_id'] === null) {
            $errors['menu_id'] ??= __('menus.validation.menu_required');
        }

        $byId = $offered->keyBy(fn (Menu $m) => (string) $m->id);
        $chosen = array_filter([
            $selection['menu_id'] === null ? null : $byId->get($selection['menu_id']),
            $selection['child_menu_id'] === null ? null : $byId->get($selection['child_menu_id']),
        ]);

        foreach ($this->activeGroups($chosen) as $groupId => $group) {
            $count = count($selection['options'][$groupId] ?? []);

            if ($count < $group->min_choices) {
                $errors["options.{$groupId}"] ??= trans_choice('menus.validation.too_few', $group->min_choices, ['min' => $group->min_choices]);
            }
        }

        return $errors;
    }

    /**
     * @param  array<int, Menu>  $menus
     * @return Collection<string, MenuGroup>
     */
    private function activeGroups(array $menus): Collection
    {
        return collect($menus)
            ->flatMap(fn (Menu $m) => $m->groups->where('is_active', true)->all())
            ->keyBy(fn (MenuGroup $g) => (string) $g->id);
    }
}
