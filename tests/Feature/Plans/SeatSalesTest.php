<?php

namespace Tests\Feature\Plans;

use App\Models\Contact;
use App\Models\SeatAssignment;
use App\Models\SeatSale;
use Laravel\Sanctum\Sanctum;

/**
 * The box office (root docs/28 §14): specific seats sold to a buyer, never
 * twice, at the price of their section, cancelled without being deleted.
 */
class SeatSalesTest extends PlansTestCase
{
    /** A show with two rows of 10 (A: VIP, B: default) and prices set. */
    private function show(): array
    {
        $this->manager();
        $space = $this->space('Auditorium');
        $layout = $this->layoutOf($space, 'Theatre');

        $rows = $this->postJson('/api/admin/plan-generators/rows', [
            'area' => ['x' => 1000, 'y' => 600, 'w' => 500, 'h' => 180], 'seat_spacing' => 50, 'row_spacing' => 90,
        ])->json('data.elements');

        foreach ($rows[0]['seats'] as &$seat) {
            $seat['section'] = 'VIP';
        }
        unset($seat);

        $this->putJson("/api/admin/space-layouts/{$layout->id}/document", ['base_version' => 0, 'document' => $this->doc($rows)])->assertOk();

        $box = $this->adminWith(['event-read', 'event-manage', 'seat-sell', 'contact-read', 'contact-create'], 'box-office');
        Sanctum::actingAs($box);

        $event = $this->postJson('/api/admin/events', [
            'resource_id' => $space->id, 'title' => 'Fado night', 'date' => '2027-10-02', 'state' => 'confirmed',
            'layout_id' => $layout->id, 'sells_seats' => true,
        ])->assertCreated()->json('data');

        $this->putJson("/api/admin/events/{$event['id']}/prices", ['prices' => [
            ['section' => '', 'price' => 25],
            ['section' => 'VIP', 'price' => 60.5],
        ]])->assertOk()->assertJsonPath('data.prices.1.price', '60.50');

        return [$event, $rows, $box];
    }

    public function test_seats_are_sold_at_their_sections_price_and_never_twice(): void
    {
        [$event, $rows, $box] = $this->show();
        $buyer = $this->contact('Maria', $box);
        [$a1, $a2, $b1] = [$rows[0]['seats'][0]['id'], $rows[0]['seats'][1]['id'], $rows[1]['seats'][0]['id']];

        $sale = $this->postJson("/api/admin/events/{$event['id']}/sales", [
            'contact_id' => $buyer->id, 'seat_ids' => [$a1, $a2, $b1], 'payment_state' => 'paid',
        ])->assertCreated()->json('data');

        $this->assertSame('146.00', $sale['total']);
        $this->assertSame('paid', $sale['payment_state']);
        $this->assertSame(['A1', 'A2', 'B1'], array_column($sale['lines'], 'seat_label'));
        $this->assertSame(['60.50', '60.50', '25.00'], array_column($sale['lines'], 'price'));

        // Asking again for one sold seat refuses the whole request.
        $other = $this->contact('João', $box);
        $a3 = $rows[0]['seats'][2]['id'];
        $this->postJson("/api/admin/events/{$event['id']}/sales", ['contact_id' => $other->id, 'seat_ids' => [$a3, $a1]])
            ->assertStatus(409)
            ->assertJsonPath('code', 'seats_taken')
            ->assertJsonPath('data.seats', [$a1]);
        $this->assertNull(SeatAssignment::where('seat_id', $a3)->first());

        // A later price change never rewrites a sale.
        $this->putJson("/api/admin/events/{$event['id']}/prices", ['prices' => [['section' => '', 'price' => 30], ['section' => 'VIP', 'price' => 99]]])->assertOk();
        $this->assertSame('146.00', (string) SeatSale::find($sale['id'])->total);

        $seats = $this->getJson("/api/admin/events/{$event['id']}")->assertOk()
            ->assertJsonPath('data.plan.sold_count', 3)
            ->json('data.seats');
        $this->assertSame($sale['id'], $seats[$a1]['sale_id']);

        // The sale is in the buyer's history.
        $this->getJson("/api/admin/seat-sales?contact_id={$buyer->id}")->assertOk()
            ->assertJsonPath('data.0.id', $sale['id'])
            ->assertJsonPath('data.0.event.title', 'Fado night');
    }

    public function test_a_tables_seat_is_named_with_its_table_even_when_their_numbers_share_a_prefix(): void
    {
        [$event, $rows, $box] = $this->show();
        $buyer = $this->contact('Rui', $box);

        // Rows A and B stay; table 1 joins them. Its seat 10 starts with "1".
        $table = array_merge($this->table('t1', 1000, 1100, 10), ['label' => '1']);
        $this->putJson("/api/admin/events/{$event['id']}/plan", ['base_version' => 1, 'document' => $this->doc([...$rows, $table])])->assertOk();

        $sale = $this->postJson("/api/admin/events/{$event['id']}/sales", [
            'contact_id' => $buyer->id, 'seat_ids' => ['t1.s1', 't1.s10', $rows[0]['seats'][9]['id']],
        ])->assertCreated()->json('data');

        $this->assertSame(['1 · 1', '1 · 10', 'A10'], array_column($sale['lines'], 'seat_label'));
    }

    public function test_cancelling_frees_the_seats_and_keeps_the_sale(): void
    {
        [$event, $rows, $box] = $this->show();
        $buyer = $this->contact('Maria', $box);
        $b1 = $rows[1]['seats'][0]['id'];

        $sale = $this->postJson("/api/admin/events/{$event['id']}/sales", ['contact_id' => $buyer->id, 'seat_ids' => [$b1]])->json('data');

        // A seat sold is a contract: the plan cannot draw it away, nor the date be released.
        $doc = $this->getJson("/api/admin/events/{$event['id']}")->json('data.plan.document');
        $doc['elements'] = [$doc['elements'][0]];
        $this->putJson("/api/admin/events/{$event['id']}/plan", ['base_version' => 1, 'document' => $doc, 'unseat_confirmed' => true])
            ->assertStatus(409)->assertJsonPath('code', 'sold_seat');
        $this->postJson("/api/admin/events/{$event['id']}/release")->assertStatus(409)->assertJsonPath('code', 'has_sales');

        $this->patchJson("/api/admin/seat-sales/{$sale['id']}", ['payment_state' => 'paid'])->assertOk()->assertJsonPath('data.payment_state', 'paid');
        $this->postJson("/api/admin/seat-sales/{$sale['id']}/cancel")->assertOk()->assertJsonPath('data.payment_state', 'cancelled');
        $this->patchJson("/api/admin/seat-sales/{$sale['id']}", ['payment_state' => 'paid'])->assertStatus(409);

        $this->assertSame(1, SeatSale::count());
        $this->assertNull(SeatAssignment::where('seat_id', $b1)->first());

        // Free again.
        $this->postJson("/api/admin/events/{$event['id']}/sales", ['contact_id' => $buyer->id, 'seat_ids' => [$b1]])->assertCreated();
    }

    public function test_seats_are_sold_only_once_the_date_is_confirmed(): void
    {
        $this->manager();
        $space = $this->space('Club');
        $layout = $this->layoutOf($space, 'Tables');
        $this->putJson("/api/admin/space-layouts/{$layout->id}/document", ['base_version' => 0, 'document' => $this->doc([$this->table('t1', 500, 500)])])->assertOk();

        $box = $this->adminWith(['event-read', 'event-manage', 'seat-sell', 'contact-read', 'contact-create'], 'box-office');
        Sanctum::actingAs($box);
        $event = $this->postJson('/api/admin/events', [
            'resource_id' => $space->id, 'title' => 'Jazz night', 'date' => '2027-11-06', 'layout_id' => $layout->id, 'sells_seats' => true,
        ])->assertCreated()->assertJsonPath('data.state', 'held')->json('data');
        $this->putJson("/api/admin/events/{$event['id']}/prices", ['prices' => [['section' => '', 'price' => 10]]])->assertOk();

        // A hold lapses on its own; tickets sold against it would outlive it.
        $sale = ['contact_id' => $this->contact('Ivo', $box)->id, 'seat_ids' => ['t1.s1']];
        $this->postJson("/api/admin/events/{$event['id']}/sales", $sale)->assertStatus(409)->assertJsonPath('code', 'not_confirmed');

        $this->postJson("/api/admin/events/{$event['id']}/confirm")->assertOk();
        $this->postJson("/api/admin/events/{$event['id']}/sales", $sale)->assertCreated();
    }

    public function test_a_seat_without_a_price_or_an_event_not_on_sale_is_refused(): void
    {
        [$event, $rows, $box] = $this->show();
        $buyer = $this->contact('Maria', $box);

        $this->putJson("/api/admin/events/{$event['id']}/prices", ['prices' => [['section' => 'VIP', 'price' => 60]]])->assertOk();
        $this->postJson("/api/admin/events/{$event['id']}/sales", ['contact_id' => $buyer->id, 'seat_ids' => [$rows[1]['seats'][0]['id']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['seat_ids']);

        $this->patchJson("/api/admin/events/{$event['id']}", ['sells_seats' => false])->assertOk();
        $this->postJson("/api/admin/events/{$event['id']}/sales", ['contact_id' => $buyer->id, 'seat_ids' => [$rows[0]['seats'][0]['id']]])
            ->assertStatus(409)->assertJsonPath('code', 'not_on_sale');
    }

    public function test_selling_needs_seat_sell_and_a_buyer_the_seller_can_read(): void
    {
        [$event, $rows] = $this->show();
        $stranger = Contact::create(['name' => 'Someone else\'s', 'assigned_admin_id' => null, 'created_by_admin_id' => null]);

        Sanctum::actingAs($this->adminWith(['event-read', 'contact-read'], 'no-box'));
        $this->postJson("/api/admin/events/{$event['id']}/sales", ['contact_id' => $stranger->id, 'seat_ids' => [$rows[0]['seats'][0]['id']]])->assertForbidden();

        $seller = $this->adminWith(['event-read', 'seat-sell', 'contact-read'], 'seller');
        Sanctum::actingAs($seller);
        $this->postJson("/api/admin/events/{$event['id']}/sales", ['contact_id' => $stranger->id, 'seat_ids' => [$rows[0]['seats'][0]['id']]])->assertForbidden();
    }
}
