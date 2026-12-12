<?php

namespace App\Application\Menus;

use App\Application\Services\TranslatedText;
use App\Models\EventGuest;
use App\Models\EventGuestChoice;
use App\Models\EventPlan;
use App\Models\Menu;
use App\Models\MenuGroup;
use App\Models\MenuOption;
use Illuminate\Support\Collection;

/**
 * Who eats what at an event (root docs/30 §4.5).
 *
 * - **Who is counted**: the guests whose RSVP is not "no", the box office's
 *   sold-seat holders excluded (they are not the client's guests).
 * - **A child** (tagged `child`) eats the children's menu when one is
 *   chosen, otherwise the adult one.
 * - **In a group without `per_guest`** everyone eating that menu is served
 *   every picked option. **In a `per_guest` group** each guest is served one:
 *   the dish a person set, while it is still picked; otherwise a suggestion
 *   from the guest's tags (vegan → a vegan dish; vegetarian → a vegetarian
 *   or vegan one; anyone else, or no match → the first dish tagged neither,
 *   else the first dish). Picked options are taken in the menu's order.
 * - **The estimate** sums, per eater, their menu's price per person and the
 *   supplement of each option they are served, in cents so no float ever
 *   rounds a total. Nothing priced at all → null.
 *
 * Retired groups serve nothing; a retired option still picked is served
 * until the selection is saved again (submit and approve refuse it).
 */
class MenuServing
{
    public function __construct(private TranslatedText $text) {}

    /**
     * The guests counted, with their stored dishes keyed by group.
     *
     * @return Collection<int, array{guest: EventGuest, choices: array<string, string>}>
     */
    public function guests(?EventPlan $plan): Collection
    {
        if ($plan === null) {
            return collect();
        }

        $guests = $plan->guests()->with('assignment')->orderBy('name')->get()
            ->reject(fn (EventGuest $g) => $g->rsvp === 'no' || $g->assignment?->sale_id !== null)
            ->values();

        $stored = EventGuestChoice::query()
            ->whereIn('guest_id', $guests->modelKeys())
            ->get()
            ->groupBy('guest_id');

        return $guests->map(fn (EventGuest $g) => [
            'guest' => $g,
            'choices' => ($stored->get((string) $g->id) ?? collect())
                ->mapWithKeys(fn (EventGuestChoice $c) => [(string) $c->group_id => (string) $c->option_id])
                ->all(),
        ]);
    }

    /**
     * @param  array{menu_id: ?string, child_menu_id: ?string, options: array<string, array<int, string>>}  $selection
     * @param  Collection<int, Menu>  $menus  at least the chosen menus, groups and options loaded
     * @param  Collection<int, array{guest: EventGuest, choices: array<string, string>}>  $guests
     * @return array{eaters: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function serve(array $selection, Collection $menus, Collection $guests): array
    {
        $byId = $menus->keyBy(fn (Menu $m) => (string) $m->id);
        $adult = $selection['menu_id'] === null ? null : $byId->get($selection['menu_id']);
        $child = $selection['child_menu_id'] === null ? null : $byId->get($selection['child_menu_id']);
        $picked = $this->picked($selection, array_filter([$adult, $child]));

        $eaters = [];

        foreach ($guests as $row) {
            $guest = $row['guest'];
            $isChild = in_array('child', $guest->tags ?? [], true);
            $menu = $isChild && $child !== null ? $child : $adult;
            $dishes = [];
            $served = [];

            foreach ($menu === null ? [] : $this->servingGroups($menu, $picked) as $group) {
                $options = $picked[(string) $group->id];

                if (! $group->per_guest) {
                    array_push($served, ...$options);

                    continue;
                }

                $stored = $row['choices'][(string) $group->id] ?? null;
                $chosen = $stored !== null && in_array($stored, array_map(fn (MenuOption $o) => (string) $o->id, $options), true)
                    ? collect($options)->first(fn (MenuOption $o) => (string) $o->id === $stored)
                    : null;
                $dish = $chosen ?? $this->suggest($guest->tags ?? [], $options);

                $dishes[(string) $group->id] = ['option_id' => (string) $dish->id, 'suggested' => $chosen === null];
                $served[] = $dish;
            }

            $eaters[] = [
                'guest' => $guest,
                'child' => $isChild,
                'menu' => $menu,
                'dishes' => $dishes,
                'served' => $served,
            ];
        }

        return ['eaters' => $eaters, 'summary' => $this->summary($eaters, array_filter([$adult, $child]), $picked)];
    }

    /**
     * Plate counts per option for some eaters, in the menus' order.
     *
     * @param  array<int, array<string, mixed>>  $eaters
     * @param  array<int, Menu>  $menus
     * @param  array<string, array<int, MenuOption>>  $picked
     * @return array<int, array<string, mixed>>
     */
    public function plates(array $eaters, array $menus, array $picked): array
    {
        $plates = [];

        foreach ($menus as $menu) {
            $eatingIt = array_filter($eaters, fn (array $e) => $e['menu'] !== null && (string) $e['menu']->id === (string) $menu->id);

            foreach ($this->servingGroups($menu, $picked) as $group) {
                foreach ($picked[(string) $group->id] as $option) {
                    $count = count(array_filter($eatingIt, fn (array $e) => in_array($option, $e['served'], true)));

                    $plates[] = [
                        'menu_id' => (string) $menu->id,
                        'group_id' => (string) $group->id,
                        'option_id' => (string) $option->id,
                        'name' => $this->text->resolve($option->names),
                        'count' => $count,
                    ];
                }
            }
        }

        return $plates;
    }

    /**
     * Per active group of the chosen menus, the picked options as models, in
     * the menu's order.
     *
     * @param  array{options: array<string, array<int, string>>}  $selection
     * @param  array<int, Menu>  $menus
     * @return array<string, array<int, MenuOption>>
     */
    public function picked(array $selection, array $menus): array
    {
        $picked = [];

        foreach ($menus as $menu) {
            foreach ($menu->groups as $group) {
                $ids = $selection['options'][(string) $group->id] ?? [];

                if ($ids === []) {
                    continue;
                }

                $picked[(string) $group->id] = $group->options
                    ->filter(fn (MenuOption $o) => in_array((string) $o->id, $ids, true))
                    ->values()
                    ->all();
            }
        }

        return $picked;
    }

    /**
     * The dish a guest is served when nobody chose one.
     *
     * @param  array<int, string>  $tags
     * @param  array<int, MenuOption>  $options  non-empty, in the menu's order
     */
    public function suggest(array $tags, array $options): MenuOption
    {
        $has = fn (MenuOption $o, string $tag) => in_array($tag, $o->tags ?? [], true);
        $match = null;

        if (in_array('vegan', $tags, true)) {
            $match = collect($options)->first(fn (MenuOption $o) => $has($o, 'vegan'));
        } elseif (in_array('vegetarian', $tags, true)) {
            $match = collect($options)->first(fn (MenuOption $o) => $has($o, 'vegetarian') || $has($o, 'vegan'));
        }

        return $match
            ?? collect($options)->first(fn (MenuOption $o) => ! $has($o, 'vegetarian') && ! $has($o, 'vegan'))
            ?? $options[0];
    }

    /**
     * The groups of a menu that serve something: active, with a pick.
     *
     * @param  array<string, array<int, MenuOption>>  $picked
     * @return array<int, MenuGroup>
     */
    private function servingGroups(Menu $menu, array $picked): array
    {
        return $menu->groups
            ->filter(fn (MenuGroup $g) => $g->is_active && ($picked[(string) $g->id] ?? []) !== [])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $eaters
     * @param  array<int, Menu>  $menus
     * @param  array<string, array<int, MenuOption>>  $picked
     * @return array<string, mixed>
     */
    private function summary(array $eaters, array $menus, array $picked): array
    {
        $priced = false;
        $cents = 0;

        foreach ($menus as $menu) {
            $priced = $priced || $menu->price_per_person !== null;

            foreach ($this->servingGroups($menu, $picked) as $group) {
                foreach ($picked[(string) $group->id] as $option) {
                    $priced = $priced || $option->extra_price !== null;
                }
            }
        }

        foreach ($eaters as $eater) {
            if ($eater['menu'] === null) {
                continue;
            }

            $cents += $this->cents($eater['menu']->price_per_person);

            foreach ($eater['served'] as $option) {
                $cents += $this->cents($option->extra_price);
            }
        }

        $children = count(array_filter($eaters, fn (array $e) => $e['child']));

        return [
            'adults' => count($eaters) - $children,
            'children' => $children,
            'plates' => $this->plates($eaters, $menus, $picked),
            'estimated_total' => $priced ? number_format($cents / 100, 2, '.', '') : null,
        ];
    }

    private function cents(mixed $price): int
    {
        if ($price === null || $price === '') {
            return 0;
        }

        [$units, $fraction] = array_pad(explode('.', (string) $price, 2), 2, '0');

        return (int) $units * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
