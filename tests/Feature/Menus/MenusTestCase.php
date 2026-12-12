<?php

namespace Tests\Feature\Menus;

use App\Models\Admin;
use App\Models\Deal;
use App\Models\EventGuest;
use App\Models\Menu;
use App\Models\ResourceBooking;
use Illuminate\Support\Arr;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Portal\PortalTestCase;

/**
 * Portal modules and menus (root docs/30): a client with an event on a
 * two-table hall, a classic adult menu and a children's one.
 */
abstract class MenusTestCase extends PortalTestCase
{
    /** Staff who may do everything to a deal's event and to the catalogue. */
    protected function staff(string $role = 'events-staff'): Admin
    {
        $admin = $this->adminWith([
            'deal-read', 'deal-read-all', 'deal-update', 'event-read', 'event-manage',
            'menu-manage', 'pipeline-manage', 'contact-read', 'contact-read-all',
        ], $role);
        Sanctum::actingAs($admin);

        return $admin;
    }

    /**
     * A menu payload written with plain `name`/`description` turned into the
     * per-language maps the API takes (root docs/31 §2.1), in `$locale`.
     * Leaves a payload already in maps as it is.
     */
    protected function translated(array $menu, string $locale = 'en'): array
    {
        $text = function (array $item) use ($locale): array {
            foreach (['name' => 'names', 'description' => 'descriptions'] as $plain => $map) {
                if (array_key_exists($plain, $item)) {
                    $item[$map] = $item[$plain] === null ? [] : [$locale => $item[$plain]];
                    unset($item[$plain]);
                }
            }

            return $item;
        };

        $menu = $text($menu);

        foreach ($menu['groups'] ?? [] as $g => $group) {
            $group = $text($group);

            foreach ($group['options'] ?? [] as $o => $option) {
                $group['options'][$o] = $text($option);
            }

            $menu['groups'][$g] = $group;
        }

        return $menu;
    }

    /** The classic menu: starters for everyone, a main each guest is served one of, a dessert. */
    protected function classic(): array
    {
        return $this->translated([
            'name' => 'Classic', 'description' => 'Our wedding menu.', 'price_per_person' => '85.00',
            'for_children' => false, 'is_active' => true,
            'groups' => [
                ['name' => 'Starters', 'min_choices' => 1, 'max_choices' => 2, 'per_guest' => false, 'options' => [
                    ['name' => 'Pumpkin soup', 'tags' => ['vegan'], 'allergens' => []],
                    ['name' => 'Green salad', 'tags' => ['vegetarian'], 'allergens' => ['mustard']],
                    ['name' => 'Prawns', 'tags' => [], 'allergens' => ['crustaceans']],
                ]],
                ['name' => 'Main course', 'min_choices' => 1, 'max_choices' => 3, 'per_guest' => true, 'options' => [
                    ['name' => 'Veal', 'tags' => [], 'allergens' => ['milk']],
                    ['name' => 'Mushroom risotto', 'tags' => ['vegetarian'], 'allergens' => ['milk']],
                    ['name' => 'Tofu curry', 'tags' => ['vegan'], 'allergens' => ['soy'], 'extra_price' => '2.50'],
                    ['name' => 'Sea bass', 'tags' => [], 'allergens' => ['fish']],
                ]],
                ['name' => 'Dessert', 'min_choices' => 1, 'max_choices' => 1, 'per_guest' => false, 'options' => [
                    ['name' => 'Wedding cake', 'tags' => ['vegetarian'], 'allergens' => ['eggs', 'milk', 'gluten'], 'extra_price' => '5.00'],
                ]],
            ],
        ]);
    }

    protected function kids(): array
    {
        return $this->translated([
            'name' => 'Little ones', 'price_per_person' => '30.00', 'for_children' => true, 'is_active' => true,
            'groups' => [
                ['name' => 'Main course', 'min_choices' => 1, 'max_choices' => 1, 'per_guest' => true, 'options' => [
                    ['name' => 'Chicken nuggets', 'tags' => [], 'allergens' => ['gluten']],
                ]],
            ],
        ]);
    }

    /** Creates a menu through the API, as someone with menu-manage. */
    protected function createMenu(array $data): array
    {
        $before = auth()->guard('sanctum')->user();
        $this->staff('menu-author');
        $menu = $this->postJson('/api/admin/menus', $this->translated($data))->assertCreated()->json('data');

        if ($before !== null) {
            Sanctum::actingAs($before);
        }

        return $menu;
    }

    /** @return array{0: array, 1: array} the classic and the children's menu */
    protected function catalogue(): array
    {
        return [$this->createMenu($this->classic()), $this->createMenu($this->kids())];
    }

    protected function menuOn(Deal $deal, array $settings = ['menu' => true]): void
    {
        $deal->pipeline->update(['portal_modules' => [...\App\Application\Portal\PortalModules::DEFAULTS, ...$settings]]);
    }

    /**
     * A client, their event on a two-table hall (tables "7" and "8"), and the
     * menu module on.
     *
     * @return array{0: \App\Models\Contact, 1: Deal, 2: string, 3: ResourceBooking}
     */
    protected function clientEvent(string $name = 'Ana Lima', string $date = '2027-06-12'): array
    {
        [$contact, $deal, $account] = $this->client($name);
        $this->menuOn($deal);
        [$space, $layout] = $this->labelledVenue();

        return [$contact, $deal, $account, $this->book($space, $deal, $date, $layout)];
    }

    protected function labelledVenue(): array
    {
        $space = $this->space('Hall '.uniqid());
        $layout = $this->layoutOf($space, 'Banquet');
        app(\App\Application\UseCases\Plans\SavePlanDocumentUseCase::class)->saveLayout($layout, 0, $this->doc([
            ['label' => '7'] + $this->table('t1', 500, 500, seats: 4),
            ['label' => '8'] + $this->table('t2', 900, 500, seats: 4),
        ]), null, null);

        return [$space->refresh(), $layout->refresh()];
    }

    protected function guest(ResourceBooking $event, string $name, array $attributes = []): EventGuest
    {
        return EventGuest::create(['event_plan_id' => $event->plan->id, 'name' => $name, 'rsvp' => 'yes', ...$attributes]);
    }

    /** The ids of a menu's group and option, by name. */
    protected function groupId(array $menu, string $group): string
    {
        return collect($menu['groups'])->firstWhere('name', $group)['id'];
    }

    protected function optionId(array $menu, string $group, string $option): string
    {
        return collect(collect($menu['groups'])->firstWhere('name', $group)['options'])->firstWhere('name', $option)['id'];
    }

    /** A complete selection of the classic menu: two starters, three mains, the cake. */
    protected function fullSelection(array $classic, ?array $kids = null): array
    {
        return array_filter([
            'menu_id' => $classic['id'],
            'child_menu_id' => $kids['id'] ?? null,
            'options' => array_filter([
                $this->groupId($classic, 'Starters') => [$this->optionId($classic, 'Starters', 'Pumpkin soup'), $this->optionId($classic, 'Starters', 'Green salad')],
                $this->groupId($classic, 'Main course') => [
                    $this->optionId($classic, 'Main course', 'Veal'),
                    $this->optionId($classic, 'Main course', 'Mushroom risotto'),
                    $this->optionId($classic, 'Main course', 'Tofu curry'),
                ],
                $this->groupId($classic, 'Dessert') => [$this->optionId($classic, 'Dessert', 'Wedding cake')],
                ...($kids === null ? [] : [$this->groupId($kids, 'Main course') => [$this->optionId($kids, 'Main course', 'Chicken nuggets')]]),
            ]),
        ], fn ($v) => $v !== null);
    }

    protected function dish(array $view, EventGuest $guest, string $groupId): ?array
    {
        $row = collect($view['guests'])->firstWhere('guest_id', (string) $guest->id);

        return $row === null ? null : Arr::get($row, "dishes.{$groupId}");
    }

    protected function plate(array $view, string $optionId): ?int
    {
        return collect($view['summary']['plates'])->firstWhere('option_id', $optionId)['count'] ?? null;
    }

    protected function menuModel(array $menu): Menu
    {
        return Menu::findOrFail($menu['id']);
    }
}
