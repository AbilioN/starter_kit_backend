<?php

namespace Tests\Feature\Reminders;

use App\Application\Reminders\ReminderKinds as K;
use App\Models\ReminderDelivery;
use App\Models\Tenant;
use App\Notifications\ReminderNotification;
use App\Notifications\RenderedEmailNotification;
use Database\Seeders\SystemTemplateSeeder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;

/** Charges due and overdue (root docs/33 §2.1, §2.2, §3, §6). */
class ChargeRemindersTest extends RemindersTestCase
{
    public function test_a_charge_due_reminds_the_client_once_inside_its_window_in_their_language_with_the_portal_link(): void
    {
        Artisan::call('db:seed', ['--class' => SystemTemplateSeeder::class, '--force' => true]);
        $this->at('2027-05-01 10:00');
        [$contact, , , $event] = $this->payingEvent('Ana <Lima>', 'pt');
        $this->charge($event, '1500.00', '2027-05-20', 'Sinal');

        // Eight days before: not yet.
        $this->at('2027-05-12 10:00');
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE]);

        // Seven days before, but 08:30 in São Paulo: outside the hours.
        $this->at('2027-05-13 08:30');
        $this->assertTrue($this->sendDue()['outside_hours']);

        $this->at('2027-05-13 09:05');
        $this->assertSame(1, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE]);
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE]);

        Notification::assertSentOnDemandTimes(RenderedEmailNotification::class, 1);
        Notification::assertSentOnDemand(RenderedEmailNotification::class, function (RenderedEmailNotification $n, $channels, AnonymousNotifiable $to) use ($contact, $event) {
            $mail = $n->toMail($to);
            $html = view($mail->view, $mail->viewData)->render();

            return $to->routes['mail'] === $contact->email
                && str_starts_with($mail->subject, 'Pagamento a vencer')
                && str_contains($html, 'https://portal.test/b/crm/events/'.$event->id.'?tab=payments')
                && str_contains($html, "1\u{00A0}500,00")
                && str_contains($html, 'Ana &lt;Lima&gt;')
                && ! str_contains($html, '<Lima>');
        });

        // The panel shows what the client was told.
        $this->seller();
        $this->getJson("/api/admin/events/{$event->id}/charges")
            ->assertOk()
            ->assertJsonPath('data.charges.0.reminders.0.kind', K::CUSTOMER_CHARGE_DUE);
    }

    public function test_a_moved_due_date_reminds_again_and_paying_then_unpaying_does_not(): void
    {
        $this->at('2027-05-01 10:00');
        [, , , $event] = $this->payingEvent();
        $charge = $this->charge($event, '500.00', '2027-05-20');

        $this->at('2027-05-14 10:00');
        $this->assertSame(1, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE]);

        $charge->update(['state' => 'paid']);
        $charge->update(['state' => 'pending']);
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE]);

        $charge->update(['due_on' => '2027-05-18']);
        $this->assertSame(1, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE]);

        Notification::assertSentOnDemandTimes(RenderedEmailNotification::class, 2);
    }

    public function test_the_client_is_reminded_only_of_what_they_can_pay_in_the_portal(): void
    {
        $this->at('2027-05-01 10:00');
        [$contact, $deal, , $event] = $this->payingEvent();
        $this->charge($event, '500.00', '2027-05-20');
        $this->at('2027-05-14 10:00');

        $this->menuOn($deal, ['menu' => false, 'payments' => false]);
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE], 'the payments module is off');
        $this->menuOn($deal, ['menu' => false, 'payments' => true]);

        $contact->platform_account_id = null;
        $contact->save();
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE], 'the contact cannot open the portal');
        $contact->platform_account_id = 'acc_back';
        $contact->save();

        $this->app['env'] = 'production';
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE], 'payments are unavailable in production');
        $this->app['env'] = 'testing';

        $deal->delete();
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE], 'the deal is deleted');
        $deal->restore();

        $event->update(['state' => 'released', 'released_at' => now(), 'release_reason' => 'cancelled']);
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE], 'the event is released');
        $event->update(['state' => 'confirmed', 'released_at' => null, 'release_reason' => null]);

        $this->assertSame(1, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE]);
    }

    public function test_an_overdue_charge_tells_the_client_and_staff_once_and_nothing_stale_goes_out(): void
    {
        $owner = $this->owner();
        $this->at('2027-04-01 10:00');
        [$contact, , , $event] = $this->payingEvent();
        $this->charge($event, '100.00', '2027-04-10', 'Old');
        $this->at('2027-05-01 10:00');
        $this->charge($event, '500.00', '2027-05-20', 'Deposit');

        $this->at('2027-05-21 10:00');
        $run = $this->sendDue();
        $this->assertSame(1, $run['sent'][K::CUSTOMER_CHARGE_OVERDUE]);
        $this->assertSame(1, $run['sent'][K::STAFF_CHARGE_OVERDUE]);

        $again = $this->sendDue();
        $this->assertSame(0, $again['sent'][K::CUSTOMER_CHARGE_OVERDUE]);
        $this->assertSame(0, $again['sent'][K::STAFF_CHARGE_OVERDUE]);

        // Staff: the bell, in the panel, to the tenant owner (nobody assigned).
        Notification::assertSentToTimes($owner, ReminderNotification::class, 1);
        Notification::assertSentTo($owner, ReminderNotification::class, function (ReminderNotification $n) use ($owner, $event) {
            $data = $n->toDatabase($owner);

            return $data['action_url'] === '/events/'.$event->id.'?tab=payments'
                && str_starts_with($data['title'], 'Payment overdue')
                && str_contains($data['message'], 'Ana Lima has not paid Deposit');
        });

        // And by e-mail, with an absolute link into the panel.
        Notification::assertSentOnDemand(RenderedEmailNotification::class, function (RenderedEmailNotification $n, $channels, AnonymousNotifiable $to) use ($owner, $event) {
            $mail = $n->toMail($to);
            $html = view($mail->view, $mail->viewData)->render();

            return $to->routes['mail'] === $owner->email
                && str_contains($html, 'http://panel.test/events/'.$event->id.'?tab=payments&amp;tenant=crm');
        });
        Notification::assertSentOnDemand(RenderedEmailNotification::class, fn ($n, $c, AnonymousNotifiable $to) => $to->routes['mail'] === $contact->email);
        Notification::assertSentOnDemandTimes(RenderedEmailNotification::class, 2);
    }

    public function test_staff_e_mails_can_be_switched_off_and_the_bell_stays(): void
    {
        $owner = $this->owner();
        $this->remind(['staff' => ['email' => false], 'customer' => ['charge_overdue' => false]]);
        $this->at('2027-05-01 10:00');
        [, , , $event] = $this->payingEvent();
        $this->charge($event, '500.00', '2027-05-20');

        $this->at('2027-05-21 10:00');
        $run = $this->sendDue();
        $this->assertSame(0, $run['sent'][K::CUSTOMER_CHARGE_OVERDUE]);
        $this->assertSame(1, $run['sent'][K::STAFF_CHARGE_OVERDUE]);

        Notification::assertSentToTimes($owner, ReminderNotification::class, 1);
        Notification::assertSentOnDemandTimes(RenderedEmailNotification::class, 0);
    }

    public function test_nothing_goes_out_within_24_hours_of_creation_nor_when_switched_off(): void
    {
        $this->at('2027-05-14 10:00');
        [, , , $event] = $this->payingEvent();
        $this->charge($event, '500.00', '2027-05-20');

        $this->at('2027-05-14 15:00');
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE], 'created five hours ago');

        $this->at('2027-05-15 11:00');
        $this->remind(['customer' => ['charge_due_days' => 0]]);
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE], 'switched off');

        $this->remind(['customer' => ['charge_due_days' => 7]]);
        $this->assertSame(1, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE]);
    }

    public function test_a_customer_e_mail_that_cannot_be_queued_leaves_no_trace_and_goes_out_next_time(): void
    {
        $this->at('2027-05-01 10:00');
        [, , , $event] = $this->payingEvent();
        $this->charge($event, '500.00', '2027-05-20');
        $this->at('2027-05-14 10:00');

        $this->app->instance(ChannelManager::class, new class
        {
            public function send(mixed ...$arguments): void
            {
                throw new \RuntimeException('The queue is down');
            }
        });

        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE]);
        $this->assertSame(0, ReminderDelivery::query()->count());

        Notification::fake();
        $this->assertSame(1, $this->sendDue()['sent'][K::CUSTOMER_CHARGE_DUE]);
        $this->assertSame(1, ReminderDelivery::query()->count());
        Notification::assertSentOnDemandTimes(RenderedEmailNotification::class, 1);
    }

    public function test_the_command_skips_a_suspended_tenant_and_a_dry_run_writes_nothing(): void
    {
        $this->at('2027-05-01 10:00');
        [, , , $event] = $this->payingEvent();
        $charge = $this->charge($event, '500.00', '2027-05-20');
        $this->at('2027-05-14 10:00');

        $this->artisan('reminders:send', ['--tenant' => 'crm', '--dry-run' => true])
            ->expectsOutputToContain('would send customer.charge_due: 1')
            ->expectsOutputToContain((string) $charge->id)
            ->assertSuccessful();
        $this->assertSame(0, ReminderDelivery::query()->count());
        Notification::assertNothingSent();

        Tenant::query()->where('subdomain', 'crm')->update(['status' => 'suspended']);
        $this->artisan('reminders:send', ['--tenant' => 'crm'])->expectsOutputToContain('not active')->assertSuccessful();
        Notification::assertNothingSent();

        Tenant::query()->where('subdomain', 'crm')->update(['status' => 'active']);
        $this->artisan('reminders:send', ['--tenant' => 'crm'])->expectsOutputToContain('customer.charge_due: 1')->assertSuccessful();
        $this->assertSame(1, ReminderDelivery::query()->count());
    }
}
