<?php

namespace Tests\Feature\Reminders;

use App\Application\Reminders\ReminderKinds as K;
use App\Models\EventMenu;
use App\Models\ResourceBooking;
use App\Notifications\ReminderNotification;
use App\Notifications\RenderedEmailNotification;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/** Proposals, holds and the menu deadline (root docs/33 §2.1, §2.2). */
class ProposalHoldMenuRemindersTest extends RemindersTestCase
{
    public function test_a_proposal_reminds_the_person_before_it_expires_and_tells_its_seller_when_it_did(): void
    {
        $seller = $this->seller();
        [$space] = $this->hall();
        $this->at('2027-03-01 10:00');
        [$contact, $deal] = $this->prospect('Bruno Costa', $seller);
        $sent = $this->sent($deal, $space, '2027-06-12');
        $this->assertSame('2027-03-16', $sent['valid_until']);

        $this->at('2027-03-12 10:00');
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_PROPOSAL_EXPIRING], 'four days before');

        $this->at('2027-03-13 10:00');
        $run = $this->sendDue();
        $this->assertSame(1, $run['sent'][K::CUSTOMER_PROPOSAL_EXPIRING]);
        $this->assertSame(0, $run['sent'][K::STAFF_HOLD_EXPIRING], 'the hold ends on the 16th at 23:59:59');

        Notification::assertSentOnDemand(RenderedEmailNotification::class, function (RenderedEmailNotification $n, $c, AnonymousNotifiable $to) use ($contact, $sent) {
            $mail = $n->toMail($to);
            $html = view($mail->view, $mail->viewData)->render();

            return $to->routes['mail'] === $contact->email
                && str_contains($mail->subject, 'expires on March 16, 2027')
                && str_contains($html, 'https://portal.test/b/crm/proposals/'.$sent['id']);
        });

        // 48 hours before its hold ends, the seller hears in the bell.
        $this->at('2027-03-15 10:00');
        $this->assertSame(1, $this->sendDue()['sent'][K::STAFF_HOLD_EXPIRING]);

        // The day after it expired: one notice, which also says the date
        // is free; no separate "hold lapsed".
        $this->at('2027-03-17 10:00');
        $run = $this->sendDue();
        $this->assertSame(1, $run['sent'][K::STAFF_PROPOSAL_EXPIRED]);
        $this->assertSame(0, $run['sent'][K::STAFF_HOLD_LAPSED]);

        Notification::assertSentToTimes($seller, ReminderNotification::class, 2);
        Notification::assertSentTo($seller, ReminderNotification::class, function (ReminderNotification $n) use ($seller, $sent) {
            $data = $n->toDatabase($seller);

            return $data['action_url'] === '/proposals/'.$sent['id']
                && $data['kind'] === K::STAFF_PROPOSAL_EXPIRED
                && str_contains($data['message'], 'Bruno Costa did not answer')
                && str_contains($data['message'], 'The date it held is free again.');
        });

        $this->getJson("/api/admin/proposals/{$sent['id']}")
            ->assertOk()
            ->assertJsonPath('data.reminders.0.kind', K::STAFF_PROPOSAL_EXPIRED)
            ->assertJsonPath('data.reminders.1.kind', K::CUSTOMER_PROPOSAL_EXPIRING);
    }

    public function test_a_proposals_hold_reports_its_own_lapse_when_proposal_notices_are_off(): void
    {
        $seller = $this->seller();
        [$space] = $this->hall();
        $this->remind(['staff' => ['proposal_expired' => false]]);
        $this->at('2027-03-01 10:00');
        [, $deal] = $this->prospect('Bruno Costa', $seller);
        $this->sent($deal, $space, '2027-06-12');

        $this->at('2027-03-17 10:00');
        $run = $this->sendDue();
        $this->assertSame(0, $run['sent'][K::STAFF_PROPOSAL_EXPIRED]);
        $this->assertSame(1, $run['sent'][K::STAFF_HOLD_LAPSED]);
    }

    public function test_a_lapsed_hold_tells_the_owner_once_but_one_released_by_hand_does_not(): void
    {
        $owner = $this->owner();
        [$space] = $this->venue();
        $this->remind(['staff' => ['hold_expiring_hours' => 0]]);
        $this->at('2027-03-01 10:00');
        $deal = $this->deal('Wedding Carla', $this->contact('Carla Dias', null, ['email' => 'carla@example.com']), null);
        $expiry = CarbonImmutable::parse('2027-03-05 15:00', self::ZONE)->utc();

        $lapsed = $this->book($space, $deal, '2027-07-03', state: ResourceBooking::HELD);
        $lapsed->update(['hold_expires_at' => $expiry]);
        $tidied = $this->book($space, $deal, '2027-07-10', state: ResourceBooking::HELD);
        $tidied->update(['hold_expires_at' => $expiry, 'state' => ResourceBooking::RELEASED, 'released_at' => $expiry, 'release_reason' => 'expired']);
        $byHand = $this->book($space, $deal, '2027-07-17', state: ResourceBooking::HELD);
        $byHand->update(['hold_expires_at' => $expiry, 'state' => ResourceBooking::RELEASED, 'released_at' => now(), 'release_reason' => 'client said no']);

        $this->at('2027-03-05 14:00');
        $this->assertSame(0, $this->sendDue()['sent'][K::STAFF_HOLD_LAPSED], 'not yet');

        $this->at('2027-03-05 16:00');
        $this->assertSame(2, $this->sendDue()['sent'][K::STAFF_HOLD_LAPSED]);
        $this->assertSame(0, $this->sendDue()['sent'][K::STAFF_HOLD_LAPSED]);

        Notification::assertSentTo($owner, ReminderNotification::class, function (ReminderNotification $n) use ($owner, $lapsed) {
            $data = $n->toDatabase($owner);

            return $data['action_url'] === '/events/'.$lapsed->id
                && str_contains($data['message'], 'lapsed on March 5, 2027 15:00')
                && str_contains($data['message'], 'The date is free again.');
        });
        Notification::assertSentToTimes($owner, ReminderNotification::class, 2);

        // A week later the lapse is old news.
        $this->at('2027-03-12 16:00');
        $this->assertSame([], $this->sendDue(dryRun: true)['planned']);
    }

    public function test_the_menu_reminder_goes_to_a_linked_client_whose_menu_is_still_a_draft(): void
    {
        $this->at('2027-04-01 10:00');
        [$contact, , , $event] = $this->clientEvent('Ana Lima', '2027-06-12');
        [, , , $submitted] = $this->clientEvent('Rui Sousa', '2027-06-12');
        EventMenu::create(['booking_id' => $submitted->id, 'state' => EventMenu::SUBMITTED, 'version' => 1]);

        // The choice closes 30 days before the 12th of June (00:00 UTC),
        // so seven days earlier is 6 May 00:00 UTC, 5 May 21:00 here:
        // after the hours.
        $this->at('2027-05-05 21:30');
        $this->assertTrue($this->sendDue()['outside_hours']);

        $this->at('2027-05-06 09:00');
        $this->assertSame(1, $this->sendDue()['sent'][K::CUSTOMER_MENU_CLOSING]);
        $this->assertSame(0, $this->sendDue()['sent'][K::CUSTOMER_MENU_CLOSING]);

        Notification::assertSentOnDemandTimes(RenderedEmailNotification::class, 1);
        Notification::assertSentOnDemand(RenderedEmailNotification::class, function (RenderedEmailNotification $n, $c, AnonymousNotifiable $to) use ($contact, $event) {
            $mail = $n->toMail($to);
            $html = view($mail->view, $mail->viewData)->render();

            return $to->routes['mail'] === $contact->email
                && str_contains($html, 'https://portal.test/b/crm/events/'.$event->id.'?tab=menu')
                && str_contains($html, 'closes on May 12, 2027');
        });
    }
}
