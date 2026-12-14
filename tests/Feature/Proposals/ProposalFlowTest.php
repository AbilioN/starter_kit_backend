<?php

namespace Tests\Feature\Proposals;

use App\Models\EventMenu;
use App\Models\File;
use App\Models\PaymentCharge;
use App\Models\Proposal;
use App\Models\ProposalAcceptance;
use App\Models\ResourceBooking;
use App\Notifications\ProposalAnsweredNotification;
use App\Notifications\RenderedEmailNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/**
 * Sending, accepting, declining (root docs/32 §4) and the portal for
 * prospects (§5.1, §5.2).
 */
class ProposalFlowTest extends ProposalsTestCase
{
    public function test_sending_holds_the_date_stores_the_snapshot_and_e_mails_a_person_with_an_account(): void
    {
        Notification::fake();
        $this->seller();
        [$contact, $deal] = $this->prospect();
        [$space] = $this->hall();

        $sent = $this->sent($deal, $space, '2027-06-12');

        $this->assertSame('sent', $sent['state']);
        $this->assertSame('en', $sent['locale']);
        $proposal = Proposal::find($sent['id']);

        // The date is held until the end of the validity.
        $booking = ResourceBooking::find($proposal->booking_id);
        $this->assertSame(ResourceBooking::HELD, $booking->state);
        $this->assertSame((string) $deal->id, (string) $booking->deal_id);
        $this->assertSame('2027-06-12', $booking->starts_at->toDateString());
        $this->assertSame($proposal->valid_until->toDateString(), $booking->hold_expires_at->toDateString());
        $this->assertSame('23:59', $booking->hold_expires_at->format('H:i'));
        $this->assertNotNull($booking->plan, 'the space gets its event plan from the first layout');

        // The snapshot is stored once, through the files table, with its hash.
        $file = File::find($proposal->pdf_file_id);
        $this->assertSame([Proposal::class, (string) $proposal->id], [$file->uploadable_type, (string) $file->uploadable_id]);
        $bytes = Storage::disk('local')->get($file->path);
        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertSame(hash('sha256', $bytes), $proposal->pdf_sha256);
        $this->assertSame($proposal->pdf_sha256, $file->meta['sha256']);
        $this->assertSame($proposal->pdf_sha256, $sent['files']['pdf']['sha256']);
        $this->assertSame($bytes, $this->get("/api/admin/proposals/{$proposal->id}/pdf")->assertOk()->getContent());

        // An account: an e-mail with the portal link, no invitation.
        Notification::assertSentOnDemand(RenderedEmailNotification::class, function ($n, $channels, AnonymousNotifiable $to) use ($contact) {
            return $to->routes['mail'] === $contact->email;
        });
        $this->assertSame([], $this->outbox('invitation.requested'));
    }

    public function test_the_e_mail_is_rendered_from_the_template_in_the_persons_language_with_the_portal_link(): void
    {
        \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => \Database\Seeders\SystemTemplateSeeder::class, '--force' => true]);
        config(['platform.portal_web_url' => 'https://portal.test']);
        Notification::fake();
        $this->seller();
        [$contact, $deal] = $this->prospect('<Bruno>', null, ['locale' => 'pt']);

        $sent = $this->sent($deal);

        Notification::assertSentOnDemand(RenderedEmailNotification::class, function (RenderedEmailNotification $n) use ($sent) {
            $mail = $n->toMail(new AnonymousNotifiable);
            $html = view($mail->view, $mail->viewData)->render();

            return str_contains($mail->subject, 'Wedding reception')
                && str_contains($html, 'https://portal.test/b/crm/proposals/'.$sent['id'])
                && str_contains($html, '&lt;Bruno&gt;')
                && ! str_contains($html, '<Bruno>')
                && str_contains($html, 'proposta');
        });
    }

    public function test_without_an_account_the_person_is_invited_and_without_an_e_mail_nothing_is_sent(): void
    {
        Notification::fake();
        $this->seller();
        $contact = $this->contact('Dora Reis', null, ['email' => 'dora@example.com']);
        $deal = $this->deal('Dora party', $contact, null);

        $sent = $this->sent($deal);

        $invitation = $this->outbox('invitation.requested');
        $this->assertCount(1, $invitation);
        $this->assertSame('proposal', $invitation[0]->payload['reason']);
        $this->assertSame('Wedding reception', $invitation[0]->payload['proposal_title']);
        $this->assertSame('dora@example.com', $invitation[0]->payload['email']);
        Notification::assertNothingSent();
        $this->assertSame('sent', $sent['state']);

        // Neither an account nor an e-mail: 422 on contact, still a draft.
        $nobody = $this->deal('Eva party', $this->contact('Eva', null), null);
        $draft = $this->draft($nobody);
        $this->send($draft['id'])->assertUnprocessable()->assertJsonValidationErrors(['contact']);
        $this->assertSame(Proposal::DRAFT, Proposal::find($draft['id'])->state);
    }

    public function test_sending_needs_lines_a_positive_total_and_a_valid_date(): void
    {
        $this->seller();
        [, $deal] = $this->prospect();

        $empty = $this->postJson("/api/admin/deals/{$deal->id}/proposals")->assertCreated()->json('data');
        $this->send($empty['id'])->assertUnprocessable()->assertJsonValidationErrors(['lines']);

        $free = $this->draft($deal, lines: [['kind' => 'custom', 'description' => 'Free', 'unit_price' => '0']]);
        $this->send($free['id'])->assertUnprocessable()->assertJsonValidationErrors(['total']);

        $old = $this->draft($deal, header: ['valid_until' => Proposal::today()->subDay()->toDateString()]);
        $this->send($old['id'])->assertUnprocessable()->assertJsonValidationErrors(['valid_until']);
    }

    public function test_a_taken_date_is_409_and_nothing_is_sent_and_an_existing_booking_is_reused(): void
    {
        $this->seller();
        [, $deal] = $this->prospect();
        [$space, $layout] = $this->hall();
        [, $rival] = $this->prospect('Carla Dias');
        $this->book($space, $rival, '2027-06-12', $layout);

        $draft = $this->draft($deal, $space, '2027-06-12');
        $this->send($draft['id'])->assertStatus(409)->assertJsonPath('code', 'date_taken');
        $proposal = Proposal::find($draft['id']);
        $this->assertSame([Proposal::DRAFT, null, null], [$proposal->state, $proposal->booking_id, $proposal->pdf_file_id]);
        $this->assertSame(0, File::query()->where('uploadable_type', Proposal::class)->count());
        $this->assertSame([], Storage::disk('local')->allFiles('proposals'));

        // The deal already booked those days: the booking is reused.
        $own = $this->book($space, $deal, '2027-07-03', $layout, ResourceBooking::CONFIRMED);
        $other = $this->draft($deal, $space, '2027-07-03');
        $this->send($other['id'])->assertOk()->assertJsonPath('data.booking.id', (string) $own->id)->assertJsonPath('data.booking.state', 'confirmed');
        $this->assertSame(2, ResourceBooking::query()->where('resource_id', $space->id)->count());
    }

    public function test_a_prospect_reaches_their_proposals_and_nothing_else(): void
    {
        $this->seller();
        [, $deal, $account] = $this->prospect();
        [, $none, $emptyAccount] = $this->prospect('Carla Dias');
        $draft = $this->draft($deal);

        // Before anything is sent: an empty home, an empty list.
        $this->portal('GET', '/me', $account)->assertOk()->assertJsonPath('relationship', 'prospect')->assertJsonPath('name', 'Bruno Costa');
        $this->portal('GET', '/home', $account)->assertOk()->assertExactJson(['sections' => []]);
        $this->portal('GET', '/proposals', $account)->assertOk()->assertExactJson([]);
        $this->portal('GET', "/proposals/{$draft['id']}", $account)->assertNotFound();

        $this->send($draft['id'])->assertOk();

        $this->portal('GET', '/home', $account)->assertOk()->assertExactJson(['sections' => [['type' => 'proposals', 'title' => 'Proposals', 'count' => 1]]]);
        $this->portal('GET', '/proposals', $account)->assertOk()->assertJsonCount(1)->assertJsonPath('0.state', 'sent');
        $detail = $this->portal('GET', "/proposals/{$draft['id']}", $account)->assertOk();
        $detail->assertJsonPath('can', ['accept' => true, 'decline' => true])->assertJsonPath('total', '11931.00');
        $this->assertStringContainsString('/api/portal/v1/proposals/'.$draft['id'].'/pdf', $detail->json('pdf_url'));
        $this->assertNull($detail->json('signed_pdf_url'));
        $pdf = $this->portal('GET', "/proposals/{$draft['id']}/pdf", $account)->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));

        // Everything a client reaches is refused.
        foreach (['/events', '/element-types'] as $path) {
            $this->portal('GET', $path, $account)->assertForbidden()->assertJsonPath('code', 'not_a_client');
        }

        // Another person's proposal is a 404, as one that does not exist.
        $this->portal('GET', "/proposals/{$draft['id']}", $emptyAccount)->assertNotFound();
        $this->portal('GET', "/proposals/{$draft['id']}/pdf", $emptyAccount)->assertNotFound();
        $this->accept($emptyAccount, $draft['id'])->assertNotFound();
        $this->portal('GET', '/home', $emptyAccount)->assertOk()->assertExactJson(['sections' => []]);

        // Withdrawn: gone from the portal.
        $this->postJson("/api/admin/proposals/{$draft['id']}/withdraw")->assertOk();
        $this->portal('GET', "/proposals/{$draft['id']}", $account)->assertNotFound();
        $this->portal('GET', '/proposals', $account)->assertOk()->assertExactJson([]);
    }

    public function test_accepting_signs_confirms_the_date_moves_the_deal_and_makes_a_client(): void
    {
        Notification::fake();
        $owner = $this->seller();
        [$contact, $deal, $account] = $this->prospect('Bruno Costa', $owner);
        $deal->update(['assigned_admin_id' => $owner->id]);
        [$space] = $this->hall();
        [$classic] = $this->catalogue();
        Sanctum::actingAs($owner);
        $sent = $this->sent($deal, $space, '2027-06-12', $classic);

        // The document must be the one stored, and the box ticked.
        $this->accept($account, $sent['id'], str_repeat('0', 64))->assertStatus(409)->assertJsonPath('code', 'proposal_changed');
        $this->accept($account, $sent['id'], null, ['agree' => false])->assertUnprocessable()->assertJsonValidationErrors(['agree']);
        $this->accept($account, $sent['id'], null, ['signer_name' => ''])->assertUnprocessable()->assertJsonValidationErrors(['signer_name']);

        $response = $this->withHeaders(['User-Agent' => 'ProposalTest/1.0'])->accept($account, $sent['id'])->assertOk();
        $response->assertJsonPath('state', 'accepted')->assertJsonPath('relationship', 'client')
            ->assertJsonPath('acceptance.signer_name', 'Bruno Costa')->assertJsonPath('acceptance.via', 'portal');
        $this->assertNotNull($response->json('signed_pdf_url'));

        $proposal = Proposal::find($sent['id']);
        $acceptance = ProposalAcceptance::query()->where('proposal_id', $proposal->id)->sole();
        $this->assertSame([$account, 'ProposalTest/1.0', $proposal->pdf_sha256], [$acceptance->platform_account_id, $acceptance->user_agent, $acceptance->document_sha256]);
        $this->assertNotNull($acceptance->ip);
        $this->assertNull($acceptance->admin_id);

        // The date confirmed, the deal valued and moved: the match.
        $this->assertSame(ResourceBooking::CONFIRMED, ResourceBooking::find($proposal->booking_id)->state);
        $deal->refresh();
        $this->assertSame([$sent['total'], 'EUR', (string) $this->grantingStage()->id], [(string) $deal->value, $deal->currency, (string) $deal->stage_id]);
        $this->assertNotNull($contact->refresh()->user_id);

        // The menu offered, the payment plan from the terms.
        $this->assertSame([$classic['id']], EventMenu::query()->where('booking_id', $proposal->booking_id)->sole()->offered_menu_ids);
        $charges = PaymentCharge::query()->where('booking_id', $proposal->booking_id)->orderBy('position')->get();
        $this->assertCount(2, $charges);
        $this->assertSame('4132.80', (string) $charges[0]->amount);
        $this->assertSame(Proposal::today()->addDays(7)->toDateString(), $charges[0]->due_on->toDateString());
        $this->assertSame('9643.20', (string) $charges[1]->amount);
        $this->assertSame('2027-05-13', $charges[1]->due_on->toDateString());

        // The signed copy: the snapshot plus one page.
        $snapshot = Storage::disk('local')->get(File::find($proposal->pdf_file_id)->path);
        $signed = $this->portal('GET', "/proposals/{$proposal->id}/signed-pdf", $account)->assertOk()->getContent();
        $this->assertSame($this->pages($snapshot) + 1, $this->pages($signed));
        $this->assertNotNull($proposal->refresh()->signed_pdf_file_id);

        // A client now: events open, and the proposal stays readable.
        $this->portal('GET', '/me', $account)->assertOk()->assertJsonPath('relationship', 'client');
        $this->portal('GET', '/events', $account)->assertOk()->assertJsonCount(1);
        $this->portal('GET', '/home', $account)->assertOk()->assertJsonPath('sections.1.type', 'proposals');

        // Once: a second click is closed.
        $this->accept($account, $sent['id'])->assertStatus(409)->assertJsonPath('code', 'proposal_closed');

        // The owner is told; the person gets their confirmation.
        Notification::assertSentToTimes($owner, ProposalAnsweredNotification::class, 1);
        Notification::assertSentOnDemandTimes(RenderedEmailNotification::class, 2);
    }

    public function test_an_expired_proposal_cannot_be_accepted_or_declined(): void
    {
        $this->seller();
        [, $deal, $account] = $this->prospect();
        $sent = $this->sent($deal);
        Proposal::whereKey($sent['id'])->update(['valid_until' => Proposal::today()->subDay()->toDateString()]);

        $this->portal('GET', '/proposals', $account)->assertOk()->assertJsonPath('0.state', 'expired');
        $this->portal('GET', "/proposals/{$sent['id']}", $account)->assertOk()->assertJsonPath('can', ['accept' => false, 'decline' => false]);
        $this->accept($account, $sent['id'])->assertStatus(409)->assertJsonPath('code', 'proposal_expired');
        $this->portal('POST', "/proposals/{$sent['id']}/decline", $account)->assertStatus(409)->assertJsonPath('code', 'proposal_expired');

        // An expired one gets a new version.
        $this->postJson("/api/admin/proposals/{$sent['id']}/new-version")->assertCreated()->assertJsonPath('data.version', 2);
    }

    public function test_a_lapsed_hold_is_booked_again_while_the_date_is_free_and_refused_once_taken(): void
    {
        $owner = $this->seller();
        [, $deal, $account] = $this->prospect('Bruno Costa', $owner);
        [$space, $layout] = $this->hall();

        // Lapsed and free: booked again, confirmed.
        $first = $this->sent($deal, $space, '2027-06-12');
        ResourceBooking::whereKey($first['booking']['id'])->update(['hold_expires_at' => now()->subHour()]);
        $this->accept($account, $first['id'])->assertOk();
        $booking = ResourceBooking::find(Proposal::find($first['id'])->booking_id);
        $this->assertSame([ResourceBooking::CONFIRMED, '2027-06-12'], [$booking->effectiveState(), $booking->starts_at->toDateString()]);

        // Lapsed and taken meanwhile: 409, nothing changes, the owner is told.
        [, $deal2, $account2] = $this->prospect('Carla Dias', $owner);
        $second = $this->sent($deal2, $space, '2027-09-04');
        ResourceBooking::whereKey($second['booking']['id'])->update(['hold_expires_at' => now()->subHour()]);
        [, $rival] = $this->prospect('Rui Santos');
        $this->book($space, $rival, '2027-09-04', $layout);

        $this->accept($account2, $second['id'])->assertStatus(409)->assertJsonPath('code', 'date_taken');
        $this->assertSame(Proposal::SENT, Proposal::find($second['id'])->state);
        $this->assertSame(0, ProposalAcceptance::query()->where('proposal_id', $second['id'])->count());
        $this->assertNull($deal2->refresh()->value);
        $this->assertSame(1, $owner->notifications()->where('type', ProposalAnsweredNotification::class)->where('data', 'like', '%date is taken%')->count());
    }

    public function test_declining_keeps_the_reason_and_tells_the_owner(): void
    {
        $owner = $this->seller();
        [, $deal, $account] = $this->prospect('Bruno Costa', $owner);
        [$space] = $this->hall();
        $sent = $this->sent($deal, $space);

        $this->portal('POST', "/proposals/{$sent['id']}/decline", $account, ['reason' => str_repeat('x', 501)])->assertUnprocessable();
        $this->portal('POST', "/proposals/{$sent['id']}/decline", $account, ['reason' => 'Too expensive'])->assertOk()
            ->assertJsonPath('state', 'declined')->assertJsonPath('decline_reason', 'Too expensive')
            ->assertJsonPath('can', ['accept' => false, 'decline' => false]);

        $this->accept($account, $sent['id'])->assertStatus(409)->assertJsonPath('code', 'proposal_closed');
        $this->portal('POST', "/proposals/{$sent['id']}/decline", $account)->assertStatus(409)->assertJsonPath('code', 'proposal_closed');
        $this->assertSame(1, $owner->notifications()->where('type', ProposalAnsweredNotification::class)->count());

        // The hold is left to lapse.
        $this->assertSame(ResourceBooking::HELD, ResourceBooking::find($sent['booking']['id'])->state);
    }

    public function test_staff_record_an_acceptance_with_the_same_effects(): void
    {
        $owner = $this->seller();
        [$contact, $deal] = $this->prospect('Bruno Costa', $owner);
        [$space] = $this->hall();
        $sent = $this->sent($deal, $space);

        $this->postJson("/api/admin/proposals/{$sent['id']}/record-acceptance", [])->assertUnprocessable()->assertJsonValidationErrors(['signer_name']);
        $data = $this->postJson("/api/admin/proposals/{$sent['id']}/record-acceptance", ['signer_name' => 'Bruno Costa', 'note' => 'Signed on paper at the visit.'])
            ->assertOk()->json('data');

        $this->assertSame('accepted', $data['state']);
        $this->assertSame(['staff', 'Signed on paper at the visit.', null, null], [$data['acceptance']['via'], $data['acceptance']['note'], $data['acceptance']['ip'], $data['acceptance']['account_email']]);
        $this->assertSame((string) $owner->id, $data['acceptance']['recorded_by']['id']);
        $this->assertNotNull($data['files']['signed_pdf']);
        $this->assertSame(['edit' => false, 'send' => false, 'withdraw' => false, 'record_acceptance' => false, 'new_version' => true], $data['can']);
        $this->assertSame(ResourceBooking::CONFIRMED, ResourceBooking::find($sent['booking']['id'])->state);
        $this->assertNotNull($contact->refresh()->user_id);

        $signed = $this->get("/api/admin/proposals/{$sent['id']}/signed-pdf")->assertOk();
        $this->assertSame('application/pdf', $signed->headers->get('Content-Type'));

        // Whoever recorded it is not notified of their own act.
        $this->assertSame(0, $owner->notifications()->where('type', ProposalAnsweredNotification::class)->count());
    }

    public function test_an_amendment_updates_the_value_and_never_rebuilds_the_payment_plan(): void
    {
        $this->seller();
        [, $deal, $account] = $this->prospect();
        [$space] = $this->hall();
        $v1 = $this->sent($deal, $space, '2027-06-12');
        $this->accept($account, $v1['id'])->assertOk();
        $charges = PaymentCharge::query()->where('booking_id', $v1['booking']['id'])->pluck('amount', 'id')->all();
        $this->assertNotEmpty($charges);

        $v2 = $this->postJson("/api/admin/proposals/{$v1['id']}/new-version")->assertCreated()->json('data');
        $this->patchJson("/api/admin/proposals/{$v2['id']}", ['guests_estimate' => 150])->assertOk();
        $this->send($v2['id'])->assertOk()->assertJsonPath('data.booking.id', $v1['booking']['id']);
        $this->accept($account, $v2['id'])->assertOk()->assertJsonPath('relationship', 'client');

        $this->assertSame($charges, PaymentCharge::query()->where('booking_id', $v1['booking']['id'])->pluck('amount', 'id')->all());
        $this->assertSame(Proposal::find($v2['id'])->total, $deal->refresh()->value);
        $this->assertSame(Proposal::ACCEPTED, Proposal::find($v1['id'])->state);
        $this->assertSame(2, ProposalAcceptance::query()->count());
    }
}
