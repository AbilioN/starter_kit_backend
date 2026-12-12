<?php

namespace App\Application\Menus;

use App\Application\Events\EventSeats;
use App\Helpers\Settings;
use App\Models\EventGuest;
use App\Models\EventMenu;
use App\Models\Menu;
use App\Models\MenuGroup;
use App\Models\MenuOption;
use App\Models\ResourceBooking;

/**
 * An event's menu as the screens read it (root docs/30 §4.8), and the
 * kitchen and service sheet (§4.9). The same view serves the portal and the
 * panel; staff also get the settings and the text maps, and only the
 * sheet — staff only, for whoever may edit the event — carries allergy
 * notes. Names are in the reader's language (root docs/31 §2.2): the
 * client's in the portal, the staff member's on the sheet.
 */
class EventMenuView
{
    /** The tags that put a guest on the sheet's notes. */
    private const DIET_TAGS = ['vegetarian', 'vegan'];

    public function __construct(
        private EventMenus $menus,
        private MenuServing $serving,
        private MenuPresenter $presenter,
        private EventSeats $seats,
    ) {}

    /** @return array<string, mixed> */
    public function view(ResourceBooking $booking, bool $editable, bool $forStaff = false): array
    {
        $menu = $this->menus->read($booking);
        $menus = $this->menus->forView($menu);
        $selection = $this->menus->selection($menu);
        $served = $this->serving->serve($selection, $menus, $this->serving->guests($booking->plan));
        $closesAt = $this->menus->closesAt($booking, $menu);
        $picked = array_merge(...array_values($selection['options']) ?: [[]]);

        $view = [
            'state' => $menu->state,
            'version' => (int) $menu->version,
            'editable' => $editable,
            'closes_at' => $closesAt->toIso8601String(),
            'locked' => $this->menus->lockedForClient($booking, $menu),
            'submitted_at' => $menu->submitted_at?->toIso8601String(),
            'approved_at' => $menu->approved_at?->toIso8601String(),
            'currency' => (string) Settings::get('crm.currency', 'EUR'),
            'menus' => $menus->map(fn (Menu $m) => $this->presenter->menu(
                $m,
                fn (MenuGroup $g) => $g->is_active || isset($selection['options'][(string) $g->id]),
                fn (MenuOption $o) => $o->is_active || in_array((string) $o->id, $picked, true),
                withTranslations: $forStaff,
            ))->values()->all(),
            'selection' => [
                'menu_id' => $selection['menu_id'],
                'child_menu_id' => $selection['child_menu_id'],
                'options' => (object) $selection['options'],
            ],
            'guests' => array_map(fn (array $e) => [
                'guest_id' => (string) $e['guest']->id,
                'name' => $e['guest']->name,
                'child' => $e['child'],
                'menu_id' => $e['menu'] === null ? null : (string) $e['menu']->id,
                'dishes' => (object) $e['dishes'],
            ], $served['eaters']),
            'summary' => $served['summary'],
        ];

        if ($forStaff) {
            $view['settings'] = [
                'offered_menu_ids' => $menu->offered_menu_ids,
                'closes_at' => $menu->closes_at?->toIso8601String(),
                'closes_at_effective' => $closesAt->toIso8601String(),
            ];
        }

        return $view;
    }

    /**
     * The kitchen and service sheet: plates per table, and who at each table
     * has an allergy or a diet. A table is the plan element holding the
     * guest's seat, by its label; a seat on an unlabelled element counts
     * under its own label.
     *
     * @return array<string, mixed>
     */
    public function sheet(ResourceBooking $booking): array
    {
        $menu = $this->menus->read($booking);
        $menus = $this->menus->forView($menu);
        $selection = $this->menus->selection($menu);
        $served = $this->serving->serve($selection, $menus, $this->serving->guests($booking->plan));

        $byId = $menus->keyBy(fn (Menu $m) => (string) $m->id);
        $chosen = array_values(array_filter([
            $selection['menu_id'] === null ? null : $byId->get($selection['menu_id']),
            $selection['child_menu_id'] === null ? null : $byId->get($selection['child_menu_id']),
        ]));
        $picked = $this->serving->picked($selection, $chosen);
        $seats = $booking->plan === null ? [] : $this->seats->of($booking->plan);

        $tables = [];
        $unseated = [];

        foreach ($served['eaters'] as $eater) {
            $seat = $seats[$eater['guest']->assignment?->seat_id ?? ''] ?? null;

            if ($seat === null) {
                $unseated[] = $eater;

                continue;
            }

            $label = $seat['element'] !== null && $seat['element'] !== '' ? $seat['element'] : $seat['label'];
            $tables[$label][] = $eater;
        }

        uksort($tables, 'strnatcasecmp');

        return [
            'event' => [
                'title' => $booking->title ?? $booking->deal?->title,
                'starts_at' => $booking->starts_at->toIso8601String(),
                'resource' => $booking->resource?->name,
            ],
            'menus' => array_map(fn (Menu $m) => [
                'id' => (string) $m->id,
                'name' => $this->presenter->name($m),
                'for_children' => (bool) $m->for_children,
            ], $chosen),
            'plates' => $served['summary']['plates'],
            'tables' => array_map(
                fn (string $label, array $eaters) => ['label' => (string) $label] + $this->group($eaters, $chosen, $picked),
                array_keys($tables),
                array_values($tables),
            ),
            'unseated' => $this->group($unseated, $chosen, $picked),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $eaters
     * @param  array<int, Menu>  $menus
     * @param  array<string, array<int, MenuOption>>  $picked
     * @return array<string, mixed>
     */
    private function group(array $eaters, array $menus, array $picked): array
    {
        $plates = array_values(array_map(
            fn (array $p) => ['option_id' => $p['option_id'], 'name' => $p['name'], 'count' => $p['count']],
            array_filter($this->serving->plates($eaters, $menus, $picked), fn (array $p) => $p['count'] > 0),
        ));

        $notes = [];

        foreach ($eaters as $eater) {
            /** @var EventGuest $guest */
            $guest = $eater['guest'];
            $note = $guest->allergy_note;
            $tags = $guest->tags ?? [];

            if (($note !== null && trim($note) !== '') || array_intersect($tags, self::DIET_TAGS) !== []) {
                $notes[] = ['guest_name' => $guest->name, 'allergy_note' => $note, 'tags' => array_values($tags)];
            }
        }

        return [
            'guests' => count($eaters),
            'children' => count(array_filter($eaters, fn (array $e) => $e['child'])),
            'plates' => $plates,
            'notes' => $notes,
        ];
    }
}
