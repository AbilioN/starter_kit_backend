<?php

namespace Tests\Feature\Menus;

use App\Application\UseCases\Events\SeatGuestsUseCase;
use App\Application\UseCases\Events\SellSeatsUseCase;
use App\Models\EventGuestChoice;

/**
 * Each guest's dish and the totals (root docs/30 §4.5), and the kitchen and
 * service sheet (§4.9).
 */
class DishesAndSheetTest extends MenusTestCase
{
    public function test_dishes_are_suggested_from_tags_set_by_a_person_and_counted(): void
    {
        [$classic, $kids] = $this->catalogue();
        [, , $account, $event] = $this->clientEvent();
        $ana = $this->guest($event, 'Ana');
        $vera = $this->guest($event, 'Vera', ['tags' => ['vegan']]);
        $vitor = $this->guest($event, 'Vitor', ['tags' => ['vegetarian']]);
        $kid = $this->guest($event, 'Kiko', ['tags' => ['child']]);
        $this->guest($event, 'Nuno', ['rsvp' => 'no']);
        $this->guest($event, 'Paula', ['rsvp' => 'pending']);
        $mains = $this->groupId($classic, 'Main course');
        $veal = $this->optionId($classic, 'Main course', 'Veal');
        $risotto = $this->optionId($classic, 'Main course', 'Mushroom risotto');
        $tofu = $this->optionId($classic, 'Main course', 'Tofu curry');

        // The adult menu only: the child eats it too.
        $view = $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 0] + $this->fullSelection($classic))->assertOk()->json();

        $this->assertSame(['Ana', 'Kiko', 'Paula', 'Vera', 'Vitor'], array_column($view['guests'], 'name'), 'RSVP "no" is not counted');
        $this->assertSame(['option_id' => $veal, 'suggested' => true], $this->dish($view, $ana, $mains));
        $this->assertSame(['option_id' => $tofu, 'suggested' => true], $this->dish($view, $vera, $mains));
        $this->assertSame(['option_id' => $risotto, 'suggested' => true], $this->dish($view, $vitor, $mains));
        $this->assertSame(['option_id' => $veal, 'suggested' => true], $this->dish($view, $kid, $mains));
        $this->assertSame((string) $classic['id'], collect($view['guests'])->firstWhere('name', 'Kiko')['menu_id']);
        $this->assertSame([$mains], array_keys(collect($view['guests'])->firstWhere('name', 'Ana')['dishes']), 'a dish only for per_guest groups');
        $this->assertSame(['adults' => 4, 'children' => 1], array_intersect_key($view['summary'], array_flip(['adults', 'children'])));

        // The children's menu chosen: the child eats it.
        $view = $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 1] + $this->fullSelection($classic, $kids))->assertOk()->json();
        $kidsMain = $this->groupId($kids, 'Main course');
        $this->assertSame((string) $kids['id'], collect($view['guests'])->firstWhere('name', 'Kiko')['menu_id']);
        $this->assertSame(['option_id' => $this->optionId($kids, 'Main course', 'Chicken nuggets'), 'suggested' => true], $this->dish($view, $kid, $kidsMain));

        // A person sets Ana's dish; null goes back to the suggestion.
        $view = $this->portal('PUT', "/events/{$event->id}/guests/{$ana->id}/dishes", $account, [$mains => $risotto])->assertOk()->json();
        $this->assertSame(['option_id' => $risotto, 'suggested' => false], $this->dish($view, $ana, $mains));
        $this->assertSame(2, $view['version'], 'a dish is not the menu row');

        // Ana and Vitor the risotto, Paula the veal, Vera the tofu, Kiko nuggets.
        // Totals: 4 adults × (85 + 5 cake), Vera's tofu +2.50, Kiko 30.
        $this->assertSame([2, 1, 1, 4, 1], [
            $this->plate($view, $risotto), $this->plate($view, $veal), $this->plate($view, $tofu),
            $this->plate($view, $this->optionId($classic, 'Starters', 'Pumpkin soup')),
            $this->plate($view, $this->optionId($kids, 'Main course', 'Chicken nuggets')),
        ]);
        $this->assertSame(4, $this->plate($view, $this->optionId($classic, 'Dessert', 'Wedding cake')));
        $this->assertSame('392.50', $view['summary']['estimated_total']);
        $this->assertSame(['menu_id', 'group_id', 'option_id', 'name', 'count'], array_keys($view['summary']['plates'][0]));
        $this->assertNull($this->plate($view, $this->optionId($classic, 'Main course', 'Sea bass')), 'only picked options have plates');

        // What cannot be set: a group served to everyone, a dish not picked, another menu's course.
        $starters = $this->groupId($classic, 'Starters');
        $this->portal('PUT', "/events/{$event->id}/guests/{$ana->id}/dishes", $account, [$starters => $this->optionId($classic, 'Starters', 'Green salad')])
            ->assertStatus(422)->assertJsonValidationErrors($starters);
        $this->portal('PUT', "/events/{$event->id}/guests/{$ana->id}/dishes", $account, [$mains => $this->optionId($classic, 'Main course', 'Sea bass')])
            ->assertStatus(422)->assertJsonValidationErrors($mains);
        $this->portal('PUT', "/events/{$event->id}/guests/{$ana->id}/dishes", $account, [$kidsMain => $this->optionId($kids, 'Main course', 'Chicken nuggets')])
            ->assertStatus(422)->assertJsonValidationErrors($kidsMain);
        $this->portal('PUT', "/events/{$event->id}/guests/{$ana->id}/dishes", $account, [])->assertStatus(422);

        $view = $this->portal('PUT', "/events/{$event->id}/guests/{$ana->id}/dishes", $account, [$mains => null])->assertOk()->json();
        $this->assertSame(['option_id' => $veal, 'suggested' => true], $this->dish($view, $ana, $mains));
    }

    public function test_a_stored_dish_no_longer_picked_is_ignored_then_dropped_by_the_next_save(): void
    {
        [$classic] = $this->catalogue();
        [, , $account, $event] = $this->clientEvent();
        $ana = $this->guest($event, 'Ana');
        $mains = $this->groupId($classic, 'Main course');
        $risotto = $this->optionId($classic, 'Main course', 'Mushroom risotto');
        $veal = $this->optionId($classic, 'Main course', 'Veal');

        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 0] + $this->fullSelection($classic))->assertOk();
        $this->portal('PUT', "/events/{$event->id}/guests/{$ana->id}/dishes", $account, [$mains => $risotto])->assertOk();

        // The risotto is taken off the menu: the suggestion applies, the row goes.
        $selection = $this->fullSelection($classic);
        $selection['options'][$mains] = [$veal, $this->optionId($classic, 'Main course', 'Tofu curry')];
        $view = $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 1] + $selection)->assertOk()->json();

        $this->assertSame(['option_id' => $veal, 'suggested' => true], $this->dish($view, $ana, $mains));
        $this->assertSame(0, EventGuestChoice::count());

        // A guest deleted takes their dishes along.
        $this->portal('PUT', "/events/{$event->id}/guests/{$ana->id}/dishes", $account, [$mains => $veal])->assertOk();
        $this->assertSame(1, EventGuestChoice::count());
        $this->portal('DELETE', "/guests/{$ana->id}", $account)->assertNoContent();
        $this->assertSame(0, EventGuestChoice::count());
    }

    public function test_nothing_priced_has_no_estimate(): void
    {
        $menu = $this->createMenu(['name' => 'Buffet', 'groups' => [
            ['name' => 'Food', 'min_choices' => 1, 'max_choices' => 1, 'options' => [['name' => 'Everything']]],
        ]]);
        [, , $account, $event] = $this->clientEvent();
        $this->guest($event, 'Ana');

        $view = $this->portal('PUT', "/events/{$event->id}/menu", $account, [
            'base_version' => 0, 'menu_id' => $menu['id'], 'options' => [$menu['groups'][0]['id'] => [$menu['groups'][0]['options'][0]['id']]],
        ])->assertOk()->json();

        $this->assertNull($view['summary']['estimated_total']);
        $this->assertNull($view['menus'][0]['price_per_person']);
        $this->assertSame(1, $view['summary']['plates'][0]['count']);
    }

    public function test_the_sheet_counts_per_table_and_names_allergies_only_to_staff(): void
    {
        [$classic, $kids] = $this->catalogue();
        [, , $account, $event] = $this->clientEvent();
        $mains = $this->groupId($classic, 'Main course');
        $seats = app(SeatGuestsUseCase::class);

        $ana = $this->guest($event, 'Ana', ['allergy_note' => 'Shellfish']);
        $vitor = $this->guest($event, 'Vitor', ['tags' => ['vegetarian']]);
        $kiko = $this->guest($event, 'Kiko', ['tags' => ['child', 'high_chair']]);
        $rui = $this->guest($event, 'Rui');
        $sara = $this->guest($event, 'Sara', ['tags' => ['vegan']]);
        $seats->seat($event->plan, 't1.s1', $ana);
        $seats->seat($event->plan, 't1.s2', $vitor);
        $seats->seat($event->plan, 't1.s3', $kiko);
        $seats->seat($event->plan, 't2.s1', $rui);

        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 0] + $this->fullSelection($classic, $kids))->assertOk();
        $portalView = $this->portal('GET', "/events/{$event->id}/menu", $account)->getContent();
        $this->assertStringNotContainsString('Shellfish', $portalView);

        $this->staff();
        $sheet = $this->getJson("/api/admin/events/{$event->id}/menu/sheet")->assertOk()->json('data');

        $this->assertSame(['event', 'menus', 'plates', 'tables', 'unseated'], array_keys($sheet));
        $this->assertSame(['title' => 'Wedding Ana Lima', 'starts_at' => $event->starts_at->toIso8601String(), 'resource' => $event->resource->name], $sheet['event']);
        $this->assertSame([['Classic', false], ['Little ones', true]], array_map(fn ($m) => [$m['name'], $m['for_children']], $sheet['menus']));
        $this->assertSame(['7', '8'], array_column($sheet['tables'], 'label'));

        [$seven, $eight] = $sheet['tables'];
        $this->assertSame([3, 1, 1, 0], [$seven['guests'], $seven['children'], $eight['guests'], $eight['children']]);
        $count = fn (array $group, string $option) => collect($group['plates'])->firstWhere('option_id', $option)['count'] ?? 0;
        $this->assertSame(1, $count($seven, $this->optionId($classic, 'Main course', 'Veal')));
        $this->assertSame(1, $count($seven, $this->optionId($classic, 'Main course', 'Mushroom risotto')));
        $this->assertSame(1, $count($seven, $this->optionId($kids, 'Main course', 'Chicken nuggets')));
        $this->assertSame(2, $count($seven, $this->optionId($classic, 'Starters', 'Pumpkin soup')));
        $this->assertSame(['option_id', 'name', 'count'], array_keys($seven['plates'][0]));
        $this->assertSame([
            ['guest_name' => 'Ana', 'allergy_note' => 'Shellfish', 'tags' => []],
            ['guest_name' => 'Vitor', 'allergy_note' => null, 'tags' => ['vegetarian']],
        ], $seven['notes']);
        $this->assertSame([], $eight['notes']);

        $this->assertSame(1, $sheet['unseated']['guests']);
        $this->assertSame(1, $count($sheet['unseated'], $this->optionId($classic, 'Main course', 'Tofu curry')));
        $this->assertSame('Sara', $sheet['unseated']['notes'][0]['guest_name']);
        $this->assertSame($sheet['plates'], $this->getJson("/api/admin/events/{$event->id}/menu")->json('data.summary.plates'));
    }

    public function test_box_office_holders_are_neither_counted_nor_shown(): void
    {
        [$classic] = $this->catalogue();
        [, $deal, $account] = $this->client('Ana');
        $this->menuOn($deal);
        [$space, $layout] = $this->labelledVenue();
        $event = $this->book($space, $deal, '2027-06-12', $layout, sellsSeats: true);
        $plan = $event->plan;

        app(SellSeatsUseCase::class)->setPrices($plan, [['section' => '', 'price' => 10]]);
        app(SellSeatsUseCase::class)->sell($plan, $this->contact('Buyer', null), ['t2.s1'], 'paid', null, null);
        [$holder] = app(SeatGuestsUseCase::class)->add($plan, [['name' => 'Holder Name', 'rsvp' => 'yes']]);
        app(SeatGuestsUseCase::class)->seat($plan, 't2.s1', $holder);
        $this->guest($event, 'Ana');

        $view = $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 0] + $this->fullSelection($classic))->assertOk();
        $this->assertStringNotContainsString('Holder Name', $view->getContent());
        $this->assertSame(1, $view->json('summary.adults'));

        $this->portal('PUT', "/events/{$event->id}/guests/{$holder->id}/dishes", $account, [$this->groupId($classic, 'Main course') => null])->assertNotFound();

        $this->staff();
        $sheet = $this->getJson("/api/admin/events/{$event->id}/menu/sheet")->assertOk()->json('data');
        $this->assertSame([], $sheet['tables'], 'the holder on table 8 is the box office\'s');
        $this->assertSame(1, $sheet['unseated']['guests']);
        $this->assertStringNotContainsString('Holder Name', json_encode($sheet));
    }
}
