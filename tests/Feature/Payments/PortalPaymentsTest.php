<?php

namespace Tests\Feature\Payments;

use App\Application\UseCases\Events\ChangeBookingStateUseCase;
use App\Models\PaymentAttempt;
use App\Models\PaymentCharge;
use Illuminate\Support\Facades\DB;

/**
 * A client paying in the portal (root docs/31 §4.3, §4.4) — simulated: the
 * client picks the outcome and no money moves.
 */
class PortalPaymentsTest extends PaymentsTestCase
{
    public function test_the_payments_module_is_off_by_default_and_comes_after_the_menu(): void
    {
        [, $deal, $account, $event] = $this->clientEvent();
        $charge = $this->addCharge($event, '100.00');

        $this->assertNotContains('payments', array_column($this->portal('GET', "/events/{$event->id}", $account)->json('modules'), 'type'));
        $this->portal('GET', "/events/{$event->id}/charges", $account)->assertForbidden()->assertJsonPath('code', 'module_off');
        $this->portal('POST', "/events/{$event->id}/charges/{$charge['id']}/pay", $account, ['simulate' => 'succeed'])->assertForbidden()->assertJsonPath('code', 'module_off');

        // On for the pipeline.
        $this->paymentsOn($deal);
        $modules = $this->portal('GET', "/events/{$event->id}", $account)->json('modules');
        $this->assertSame(['plan', 'guests', 'seating', 'menu', 'payments'], array_column($modules, 'type'));
        $this->assertSame(['type' => 'payments', 'editable' => true], $modules[4]);

        // Off for this event alone, through the panel.
        $this->cashier();
        $this->patchJson("/api/admin/events/{$event->id}/portal-modules", ['payments' => false])->assertOk()
            ->assertJsonPath('data.portal_modules.effective.payments', false)
            ->assertJsonPath('data.portal_modules.pipeline.payments', true);
        $this->portal('GET', "/events/{$event->id}/charges", $account)->assertForbidden()->assertJsonPath('code', 'module_off');
        $this->staff();
        $this->patchJson("/api/admin/pipelines/{$deal->pipeline_id}", ['portal_modules' => ['payments' => false]])->assertOk()
            ->assertJsonPath('data.portal_modules.payments', false);
    }

    public function test_a_declined_then_a_successful_simulated_payment(): void
    {
        [, $deal, $account, $event] = $this->payingClient();
        $owner = $this->salesperson();
        $owner->update(['locale' => 'pt']);
        $deal->update(['assigned_admin_id' => $owner->id]);
        $deposit = $this->addCharge($event, '300.00', now()->subDays(3)->toDateString(), 'Deposit');
        $balance = $this->addCharge($event, '700.00', '2027-06-01', 'Balance');
        $gone = $this->addCharge($event, '50.00', null, 'Extra');
        $this->cashier();
        $this->postJson("/api/admin/charges/{$gone['id']}/cancel")->assertOk();

        // What the client sees: no cancelled charge, amounts as strings.
        $list = $this->portal('GET', "/events/{$event->id}/charges", $account)->assertOk()->json();
        $this->assertSame(['simulated', 'currency', 'charges', 'totals'], array_keys($list));
        $this->assertTrue($list['simulated']);
        $this->assertSame([$deposit['id'], $balance['id']], array_column($list['charges'], 'id'));
        $this->assertSame(['id', 'description', 'amount', 'currency', 'due_on', 'state', 'overdue', 'paid_at', 'paid_via', 'reference'], array_keys($list['charges'][0]));
        $this->assertTrue($list['charges'][0]['overdue']);
        $this->assertSame(['total' => '1000.00', 'paid' => '0.00', 'outstanding' => '1000.00', 'overdue' => '300.00'], $list['totals']);

        $pay = fn (string $chargeId, mixed $simulate) => $this->portal('POST', "/events/{$event->id}/charges/{$chargeId}/pay", $account, ['simulate' => $simulate]);

        $pay($deposit['id'], 'card')->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        // Declined: an answer, not an error; the charge stays pending.
        $declined = $pay($deposit['id'], 'decline')->assertOk()->json();
        $this->assertSame(['declined', 'Simulated decline', 'pending'], [$declined['outcome'], $declined['reason'], $declined['charge']['state']]);
        $this->assertSame('0.00', $declined['totals']['paid']);

        // Succeeded: paid through the portal, with a simulated reference.
        $paid = $pay($deposit['id'], 'succeed')->assertOk()->json();
        $this->assertSame('succeeded', $paid['outcome']);
        $this->assertArrayNotHasKey('reason', $paid);
        $this->assertSame(['paid', 'portal', false], [$paid['charge']['state'], $paid['charge']['paid_via'], $paid['charge']['overdue']]);
        $this->assertMatchesRegularExpression('/^SIM-[A-Z0-9]{12}$/', $paid['charge']['reference']);
        $this->assertSame(['total' => '1000.00', 'paid' => '300.00', 'outstanding' => '700.00', 'overdue' => '0.00'], $paid['totals']);

        // Both attempts are the trail.
        $attempts = PaymentAttempt::query()->where('charge_id', $deposit['id'])->orderBy('created_at')->get();
        $this->assertSame([['simulated', 'declined', 'client'], ['simulated', 'succeeded', 'client']], $attempts->map(fn ($a) => [$a->provider, $a->outcome, $a->by])->all());
        $this->assertNull($attempts[0]->reference);
        $this->cashier();
        $history = collect($this->getJson("/api/admin/events/{$event->id}/charges")->json('data.charges'))->firstWhere('id', $deposit['id'])['attempts'];
        $this->assertSame(['Ana Lima', 'Ana Lima'], array_column($history, 'actor_name'));

        // The deal's owner is told, in their language, that it was simulated.
        $notification = json_decode(DB::table('notifications')->where('notifiable_id', $owner->id)->sole()->data, true);
        $this->assertSame('Pagamento recebido (simulado): Wedding Ana Lima', $notification['title']);
        $this->assertStringContainsString('300.00 EUR', $notification['message']);
        $this->assertStringContainsString($paid['charge']['reference'], $notification['message']);
        $this->assertSame('/events/'.$event->id, $notification['action_url']);

        // Paid or cancelled: closed.
        $pay($deposit['id'], 'succeed')->assertStatus(409)->assertJsonPath('code', 'charge_closed');
        $pay($gone['id'], 'succeed')->assertStatus(409)->assertJsonPath('code', 'charge_closed');
        $this->assertSame(2, PaymentAttempt::query()->where('charge_id', $deposit['id'])->count());
    }

    public function test_another_clients_charge_a_released_event_and_the_production_guard(): void
    {
        [, , $account, $event] = $this->payingClient();
        [, , $otherAccount, $otherEvent] = $this->payingClient('Bruno Reis', '2027-07-03');
        $mine = $this->addCharge($event, '100.00');
        $theirs = $this->addCharge($otherEvent, '200.00');

        // Not theirs: 404, whichever way it is asked.
        $this->portal('POST', "/events/{$event->id}/charges/{$theirs['id']}/pay", $account, ['simulate' => 'succeed'])->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->portal('POST', "/events/{$otherEvent->id}/charges/{$theirs['id']}/pay", $account, ['simulate' => 'succeed'])->assertNotFound();
        $this->portal('GET', "/events/{$otherEvent->id}/charges", $account)->assertNotFound();
        $this->assertSame('pending', PaymentCharge::findOrFail($theirs['id'])->state);

        // The production guard: no simulated payment unless asked for.
        $this->app['env'] = 'production';
        $this->portal('POST', "/events/{$event->id}/charges/{$mine['id']}/pay", $account, ['simulate' => 'succeed'])
            ->assertStatus(409)->assertJsonPath('code', 'payments_unavailable');
        $this->assertSame(0, PaymentAttempt::count());
        config(['payments.simulated_in_production' => true]);
        $this->portal('POST', "/events/{$event->id}/charges/{$mine['id']}/pay", $account, ['simulate' => 'decline'])->assertOk()->assertJsonPath('outcome', 'declined');
        $this->app['env'] = 'testing';

        // A released event: reads, never pays — before anything else.
        app(ChangeBookingStateUseCase::class)->release($otherEvent->refresh());
        $this->portal('GET', "/events/{$otherEvent->id}/charges", $otherAccount)->assertOk();
        $this->portal('POST', "/events/{$otherEvent->id}/charges/{$theirs['id']}/pay", $otherAccount, ['simulate' => 'succeed'])
            ->assertStatus(409)->assertJsonPath('code', 'released');
        $this->cashier();
        $this->postJson("/api/admin/charges/{$theirs['id']}/mark-paid")->assertOk();
        $this->portal('POST', "/events/{$otherEvent->id}/charges/{$theirs['id']}/pay", $otherAccount, ['simulate' => 'succeed'])
            ->assertStatus(409)->assertJsonPath('code', 'released');
        $this->assertSame(['type' => 'payments', 'editable' => false], collect($this->portal('GET', "/events/{$otherEvent->id}", $otherAccount)->json('modules'))->firstWhere('type', 'payments'));
    }
}
