<?php

namespace Tests\Feature\Payments;

use App\Application\UseCases\Events\ChangeBookingStateUseCase;
use App\Models\AuditLog;
use App\Models\PaymentAttempt;
use App\Models\PaymentCharge;
use App\Models\Permission;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

/**
 * An event's charges as staff work them (root docs/31 §4.5): adding,
 * editing, cancelling, marking paid and unpaid, the payment plan, and who
 * may.
 */
class StaffChargesTest extends PaymentsTestCase
{
    public function test_the_plan_builder_splits_the_total_rounds_into_the_balance_and_spreads_the_dates(): void
    {
        [, , , $event] = $this->payingClient();
        $this->cashier();
        $plan = fn (array $body) => $this->postJson("/api/admin/events/{$event->id}/charges/plan", $body);
        $body = ['total' => '200.00', 'deposit_percent' => 30, 'deposit_due_on' => '2027-01-01', 'instalments' => 2, 'balance_due_on' => '2027-04-01'];

        // The preview writes nothing.
        $lines = $plan($body + ['preview' => true])->assertOk()->json('data.lines');
        $this->assertSame([
            ['description' => 'Deposit', 'amount' => '60.00', 'due_on' => '2027-01-01'],
            ['description' => 'Instalment 1 of 2', 'amount' => '46.67', 'due_on' => '2027-01-31'],
            ['description' => 'Instalment 2 of 2', 'amount' => '46.67', 'due_on' => '2027-03-02'],
            ['description' => 'Balance', 'amount' => '46.66', 'due_on' => '2027-04-01'],
        ], $lines);
        $this->assertSame(0, PaymentCharge::count());

        // Created: the same lines, in order, with the whole list back.
        $list = $plan($body)->assertCreated()->json('data');
        $this->assertSame($lines, array_map(fn ($c) => array_intersect_key($c, array_flip(['description', 'amount', 'due_on'])), $list['charges']));
        $this->assertSame([0, 1, 2, 3], array_column($list['charges'], 'position'));
        $this->assertSame(['total' => '200.00', 'paid' => '0.00', 'outstanding' => '200.00', 'overdue' => '0.00'], $list['totals']);
        $this->assertSame('EUR', $list['currency']);

        // One plan per event, until its charges are cancelled.
        $plan($body)->assertStatus(409)->assertJsonPath('code', 'plan_exists');
        foreach ($list['charges'] as $charge) {
            $this->postJson("/api/admin/charges/{$charge['id']}/cancel")->assertOk();
        }
        $plan(['total' => '100.00', 'deposit_percent' => 0, 'instalments' => 0, 'balance_due_on' => '2027-05-01', 'preview' => true])->assertOk()
            ->assertJsonPath('data.lines', [['description' => 'Balance', 'amount' => '100.00', 'due_on' => '2027-05-01']]);

        // Half up: a third of 100.00 is 33.33, and 66.67 left in three.
        $this->assertSame(['33.33', '22.22', '22.22', '22.23'], array_column(
            $plan(['total' => '100.00', 'deposit_percent' => 33.33, 'deposit_due_on' => '2027-01-01', 'instalments' => 2, 'balance_due_on' => '2027-01-31', 'preview' => true])->json('data.lines'),
            'amount',
        ));

        // What cannot be built.
        $plan(['total' => '0.05', 'deposit_percent' => 0, 'instalments' => 12, 'balance_due_on' => '2027-05-01'])->assertStatus(422)->assertJsonValidationErrors('instalments');
        $plan(['total' => '100.00', 'deposit_percent' => 100, 'deposit_due_on' => '2027-01-01', 'instalments' => 2, 'balance_due_on' => '2027-05-01'])->assertStatus(422)->assertJsonValidationErrors('instalments');
        $plan(['total' => '100.00', 'deposit_percent' => 20, 'instalments' => 0, 'balance_due_on' => '2027-05-01'])->assertStatus(422)->assertJsonValidationErrors('deposit_due_on');
        $plan(['total' => '100.00', 'deposit_percent' => 20, 'deposit_due_on' => '2027-06-01', 'instalments' => 0, 'balance_due_on' => '2027-05-01'])->assertStatus(422)->assertJsonValidationErrors('balance_due_on');
        $plan(['total' => '100.00', 'deposit_percent' => 120, 'instalments' => 13, 'balance_due_on' => '2027-05-01'])->assertStatus(422)->assertJsonValidationErrors(['deposit_percent', 'instalments']);

        // The descriptions are in the tenant's default language.
        Setting::query()->where('key', 'locales.default')->delete();
        Setting::create(['key' => 'locales.default', 'value' => 'pt', 'type' => 'string', 'group' => 'general', 'label' => 'Default Language', 'is_public' => true]);
        Cache::flush();
        $this->assertSame(['Sinal', 'Prestação 1 de 1', 'Saldo final'], array_column(
            $plan(['total' => '300.00', 'deposit_percent' => 10, 'deposit_due_on' => '2027-01-01', 'instalments' => 1, 'balance_due_on' => '2027-03-01', 'preview' => true])->json('data.lines'),
            'description',
        ));
    }

    public function test_add_edit_cancel_mark_paid_and_unpaid_and_every_conflict(): void
    {
        [, , , $event] = $this->payingClient();
        $cashier = $this->cashier();

        // A past due date is accepted: it reads overdue.
        $yesterday = now()->subDay()->toDateString();
        $charge = $this->postJson("/api/admin/events/{$event->id}/charges", ['description' => 'Deposit', 'amount' => '500', 'due_on' => $yesterday])
            ->assertCreated()->json('data');
        $this->assertSame(
            ['id', 'description', 'amount', 'currency', 'due_on', 'state', 'overdue', 'paid_at', 'paid_via', 'reference', 'position', 'cancelled_at', 'created_by', 'attempts', 'reminders'],
            array_keys($charge),
        );
        $this->assertSame(['500.00', 'EUR', $yesterday, 'pending', true], [$charge['amount'], $charge['currency'], $charge['due_on'], $charge['state'], $charge['overdue']]);
        $this->assertSame(['id' => (string) $cashier->id, 'name' => $cashier->name], $charge['created_by']);

        foreach ([['amount' => '0'], ['amount' => '-5'], ['amount' => '1.234'], ['description' => ''], ['due_on' => '12/06/2027']] as $bad) {
            $this->postJson("/api/admin/events/{$event->id}/charges", [...['description' => 'X', 'amount' => '10'], ...$bad])->assertStatus(422);
        }

        // Edit a pending one.
        $this->patchJson("/api/admin/charges/{$charge['id']}", ['amount' => '450.50', 'due_on' => null])->assertOk()
            ->assertJsonPath('data.amount', '450.50')->assertJsonPath('data.overdue', false);

        // Marked paid by hand: a `manual` attempt, by this admin.
        $paid = $this->postJson("/api/admin/charges/{$charge['id']}/mark-paid", ['reference' => 'TRF-0042', 'paid_at' => '2026-12-01'])->assertOk()->json('data');
        $this->assertSame(['paid', 'manual', 'TRF-0042'], [$paid['state'], $paid['paid_via'], $paid['reference']]);
        $this->assertStringStartsWith('2026-12-01T00:00:00', $paid['paid_at']);
        $this->assertSame([['outcome' => 'succeeded', 'reference' => 'TRF-0042', 'by' => 'admin', 'actor_name' => $cashier->name, 'provider' => 'manual', 'amount' => '450.50']],
            array_map(fn ($a) => array_diff_key($a, ['created_at' => 1]), $paid['attempts']));
        $this->postJson("/api/admin/charges/{$charge['id']}/mark-paid", ['paid_at' => now()->addDays(2)->toIso8601String()])->assertStatus(422);

        // A paid charge is closed to everything but mark-unpaid.
        $this->patchJson("/api/admin/charges/{$charge['id']}", ['amount' => '1'])->assertStatus(409)->assertJsonPath('code', 'charge_closed');
        $this->postJson("/api/admin/charges/{$charge['id']}/cancel")->assertStatus(409)->assertJsonPath('code', 'charge_closed');
        $this->postJson("/api/admin/charges/{$charge['id']}/mark-paid")->assertStatus(409)->assertJsonPath('code', 'charge_closed');

        // Unpaid again: how and when forgotten, the attempt kept.
        $unpaid = $this->postJson("/api/admin/charges/{$charge['id']}/mark-unpaid")->assertOk()->json('data');
        $this->assertSame(['pending', null, null, null], [$unpaid['state'], $unpaid['paid_at'], $unpaid['paid_via'], $unpaid['reference']]);
        $this->assertCount(1, $unpaid['attempts']);
        $this->postJson("/api/admin/charges/{$charge['id']}/mark-unpaid")->assertStatus(409)->assertJsonPath('code', 'charge_not_paid');

        // Cancelled: kept, listed for staff, out of the totals.
        $second = $this->postJson("/api/admin/events/{$event->id}/charges", ['description' => 'Balance', 'amount' => '1000.00', 'due_on' => '2027-06-01'])->json('data');
        $this->postJson("/api/admin/charges/{$charge['id']}/cancel")->assertOk()->assertJsonPath('data.state', 'cancelled');
        $this->postJson("/api/admin/charges/{$charge['id']}/cancel")->assertStatus(409)->assertJsonPath('code', 'charge_closed');
        $this->postJson("/api/admin/charges/{$charge['id']}/mark-paid")->assertStatus(409)->assertJsonPath('code', 'charge_closed');
        $this->postJson("/api/admin/charges/{$charge['id']}/mark-unpaid")->assertStatus(409)->assertJsonPath('code', 'charge_not_paid');
        $list = $this->getJson("/api/admin/events/{$event->id}/charges")->assertOk()->json('data');
        $this->assertSame(['cancelled', 'pending'], array_column($list['charges'], 'state'));
        $this->assertNotNull($list['charges'][0]['cancelled_at']);
        $this->assertSame(['total' => '1000.00', 'paid' => '0.00', 'outstanding' => '1000.00', 'overdue' => '0.00'], $list['totals']);
        $this->assertTrue($list['simulated']);
        $this->assertSame(['create' => true, 'edit' => true, 'settle' => true], $list['can']);
        $this->assertSame(['menu_estimate', 'extras_total', 'sum'], array_keys($list['suggested_total']));

        // Reorder.
        $this->patchJson("/api/admin/events/{$event->id}/charges/order", ['ids' => [$second['id']]])->assertOk()
            ->assertJsonPath('data.charges.0.id', $second['id']);
        $this->patchJson("/api/admin/events/{$event->id}/charges/order", ['ids' => ['nope']])->assertStatus(422)->assertJsonValidationErrors('ids');

        // A released event: no new charges, plans or edits; marking still works.
        app(ChangeBookingStateUseCase::class)->release($event->refresh());
        $this->postJson("/api/admin/events/{$event->id}/charges", ['description' => 'X', 'amount' => '10'])->assertStatus(409)->assertJsonPath('code', 'released');
        $this->postJson("/api/admin/events/{$event->id}/charges/plan", ['total' => '10', 'deposit_percent' => 0, 'instalments' => 0, 'balance_due_on' => '2027-01-01'])
            ->assertStatus(409)->assertJsonPath('code', 'released');
        $this->patchJson("/api/admin/charges/{$second['id']}", ['amount' => '900'])->assertStatus(409)->assertJsonPath('code', 'released');
        $this->postJson("/api/admin/charges/{$second['id']}/mark-paid")->assertOk()->assertJsonPath('data.state', 'paid');
        $this->postJson("/api/admin/charges/{$second['id']}/mark-unpaid")->assertOk();
        $this->postJson("/api/admin/charges/{$second['id']}/cancel")->assertOk();
        $this->assertSame(['create' => false, 'edit' => false, 'settle' => true], $this->getJson("/api/admin/events/{$event->id}/charges")->json('data.can'));
    }

    public function test_payment_manage_and_the_event_rights_decide_who_may(): void
    {
        $this->assertTrue(Permission::query()->where('slug', 'payment-manage')->where('resource', 'payment')->where('action', 'manage')->exists());

        [, , , $event] = $this->payingClient();
        $charge = $this->addCharge($event, '100.00');

        // Sees the event, may change it, but no payment-manage: reads only.
        Sanctum::actingAs($this->adminWith(['deal-read', 'deal-read-all', 'deal-update'], 'seller'));
        $this->getJson("/api/admin/events/{$event->id}/charges")->assertOk()->assertJsonPath('data.can', ['create' => false, 'edit' => false, 'settle' => false]);
        $this->postJson("/api/admin/events/{$event->id}/charges", ['description' => 'X', 'amount' => '10'])->assertForbidden();
        $this->postJson("/api/admin/charges/{$charge['id']}/mark-paid")->assertForbidden();
        $this->postJson("/api/admin/events/{$event->id}/charges/plan", ['total' => '10', 'deposit_percent' => 0, 'instalments' => 0, 'balance_due_on' => '2027-01-01'])->assertForbidden();

        // payment-manage without edit rights on the event: still no.
        Sanctum::actingAs($this->adminWith(['deal-read', 'deal-read-all', 'payment-manage'], 'bookkeeper'));
        $this->getJson("/api/admin/events/{$event->id}/charges")->assertOk();
        $this->postJson("/api/admin/charges/{$charge['id']}/cancel")->assertForbidden();

        // Not even view rights: nothing.
        Sanctum::actingAs($this->adminWith(['payment-manage'], 'outsider'));
        $this->getJson("/api/admin/events/{$event->id}/charges")->assertForbidden();

        $this->assertSame('pending', PaymentCharge::findOrFail($charge['id'])->state);
    }

    public function test_charges_are_audited_and_attempts_are_append_only(): void
    {
        [, , , $event] = $this->payingClient();
        $charge = $this->addCharge($event, '100.00');
        $this->cashier();
        $this->postJson("/api/admin/charges/{$charge['id']}/mark-paid", ['reference' => 'CASH'])->assertOk();

        $actions = AuditLog::query()->where('model_type', PaymentCharge::class)->where('model_id', $charge['id'])->pluck('action')->all();
        $this->assertSame(['created', 'updated'], $actions);
        $this->assertSame(0, AuditLog::query()->where('model_type', PaymentAttempt::class)->count(), 'the attempts are the trail themselves');

        $attempt = PaymentAttempt::sole();
        $this->expectException(\LogicException::class);
        $attempt->update(['outcome' => 'declined']);
    }

    public function test_an_attempt_is_never_deleted(): void
    {
        [, , , $event] = $this->payingClient();
        $charge = $this->addCharge($event, '100.00');
        $this->cashier();
        $this->postJson("/api/admin/charges/{$charge['id']}/mark-paid")->assertOk();

        $this->expectException(\LogicException::class);
        PaymentAttempt::sole()->delete();
    }
}
