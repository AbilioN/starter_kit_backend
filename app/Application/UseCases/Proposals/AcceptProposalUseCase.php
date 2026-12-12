<?php

namespace App\Application\UseCases\Proposals;

use App\Application\Proposals\ProposalDocument;
use App\Application\Proposals\ProposalNotifier;
use App\Application\Proposals\ProposalSchedule;
use App\Application\Proposals\ProposalStages;
use App\Application\UseCases\Crm\MoveDealToStageUseCase;
use App\Application\UseCases\Events\ChangeBookingStateUseCase;
use App\Application\UseCases\Menus\ChangeEventMenuUseCase;
use App\Application\UseCases\Payments\ManageChargesUseCase;
use App\Application\UseCases\Platform\GrantPortalAccessUseCase;
use App\Domain\Exceptions\EventConflictException;
use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\EventMenu;
use App\Models\Menu;
use App\Models\PaymentCharge;
use App\Models\Proposal;
use App\Models\ProposalAcceptance;
use App\Models\ProposalLine;
use App\Models\ResourceBooking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Accepting a proposal is signing it (root docs/32 §4.2) — by the person in
 * the portal, or recorded by staff for an acceptance on paper or by phone.
 * One transaction:
 *
 * 1. It must be `sent` and not expired (409 `proposal_closed` /
 *    `proposal_expired`); through the portal, the document the person was
 *    shown must be the one stored (409 `proposal_changed`).
 * 2. **The date** is confirmed; a lapsed hold is booked again while the date
 *    is free, and a taken date is 409 `date_taken` with nothing changed —
 *    and the deal's owner is told.
 * 3. The evidence row is written, the proposal is `accepted`, the deal's
 *    other sent proposals are withdrawn.
 * 4. **The deal** takes the total as its value and moves to the pipeline's
 *    accepted stage — the match, when that stage grants the portal.
 * 5. **The event's menus** become those the proposal offers.
 * 6. **The payment plan** is created from the terms, once: an event that
 *    already has charges (an amendment) keeps them.
 *
 * Then, outside it: the signed PDF, the owner's notice and the person's
 * confirmation e-mail.
 */
class AcceptProposalUseCase
{
    public function __construct(
        private ProposalBookings $bookings,
        private ChangeBookingStateUseCase $bookingStates,
        private ProposalStages $stages,
        private MoveDealToStageUseCase $move,
        private GrantPortalAccessUseCase $grant,
        private ChangeEventMenuUseCase $eventMenus,
        private ManageChargesUseCase $charges,
        private ProposalSchedule $schedule,
        private ProposalDocument $document,
        private ProposalNotifier $notifier,
    ) {}

    /**
     * @param  array{via: string, signer_name: string, document_sha256?: ?string, platform_account_id?: ?string, admin?: ?Admin, note?: ?string, ip?: ?string, user_agent?: ?string}  $evidence
     */
    public function execute(Proposal $proposal, array $evidence): Proposal
    {
        $admin = $evidence['admin'] ?? null;

        try {
            $accepted = DB::transaction(fn () => $this->accept($proposal, $evidence, $admin));
        } catch (EventConflictException $e) {
            if ($e->reason === 'date_taken') {
                $this->notifier->dateTaken($proposal->loadMissing('deal.contact'));
            }

            throw $e;
        }

        $accepted->load(['deal.contact', 'lines']);

        try {
            $this->document->signed($accepted);
        } catch (\Throwable $e) {
            // Made again on demand when someone opens it.
            Log::warning('Signed proposal PDF failed', ['proposal_id' => (string) $accepted->id, 'error' => $e->getMessage()]);
        }

        $this->notifier->accepted($accepted, $admin === null ? null : (string) $admin->id);

        return $accepted->fresh(['deal.contact', 'lines', 'acceptance']);
    }

    /** @param array<string, mixed> $evidence */
    private function accept(Proposal $proposal, array $evidence, ?Admin $admin): Proposal
    {
        /** @var Proposal $locked */
        $locked = Proposal::query()->with('deal.contact')->whereKey($proposal->id)->lockForUpdate()->firstOrFail();

        if ($locked->state !== Proposal::SENT) {
            throw new EventConflictException(__('proposals.errors.closed'), 'proposal_closed', ['state' => $locked->effectiveState()]);
        }

        if ($locked->isPastValidity()) {
            throw new EventConflictException(__('proposals.errors.expired'), 'proposal_expired', ['valid_until' => $locked->valid_until->toDateString()]);
        }

        if ($evidence['via'] === ProposalAcceptance::VIA_PORTAL && ! hash_equals((string) $locked->pdf_sha256, (string) ($evidence['document_sha256'] ?? ''))) {
            throw new EventConflictException(__('proposals.errors.changed'), 'proposal_changed', ['pdf_sha256' => $locked->pdf_sha256]);
        }

        $booking = $this->confirmDate($locked, $admin);

        ProposalAcceptance::create([
            'proposal_id' => $locked->id,
            'signer_name' => mb_substr(trim((string) $evidence['signer_name']), 0, 160),
            'via' => $evidence['via'],
            'platform_account_id' => $evidence['platform_account_id'] ?? null,
            'admin_id' => $admin?->id,
            'note' => isset($evidence['note']) ? mb_substr((string) $evidence['note'], 0, 500) : null,
            'ip' => $evidence['ip'] ?? null,
            'user_agent' => isset($evidence['user_agent']) ? mb_substr((string) $evidence['user_agent'], 0, 500) : null,
            'document_sha256' => (string) $locked->pdf_sha256,
        ]);

        $locked->state = Proposal::ACCEPTED;
        $locked->accepted_at = now();
        $locked->booking_id = $booking?->id;
        $locked->save();

        Proposal::query()
            ->where('deal_id', $locked->deal_id)
            ->where('state', Proposal::SENT)
            ->whereKeyNot($locked->id)
            ->get()
            ->each(fn (Proposal $other) => $other->update(['state' => Proposal::WITHDRAWN, 'withdrawn_at' => now()]));

        $this->moveDeal($locked);

        if ($booking !== null) {
            $this->offerMenus($locked, $booking);
            $this->planPayments($locked, $booking, $admin);
        }

        return $locked;
    }

    /** Step 2: the proposal's days confirmed, or booked again while free. */
    private function confirmDate(Proposal $proposal, ?Admin $admin): ?ResourceBooking
    {
        if (! $this->bookings->names($proposal)) {
            return null;
        }

        $booking = $proposal->booking_id === null ? null : ResourceBooking::query()->find($proposal->booking_id);

        if ($booking !== null && $booking->effectiveState() === ResourceBooking::CONFIRMED) {
            return $booking;
        }

        if ($booking !== null && $booking->effectiveState() === ResourceBooking::HELD) {
            return $this->bookingStates->confirm($booking);
        }

        // The hold lapsed (or was released): another live booking of the
        // deal for those days, else the days again while they are free.
        $again = $this->bookings->existing($proposal);

        if ($again !== null) {
            return $again->effectiveState() === ResourceBooking::HELD ? $this->bookingStates->confirm($again) : $again;
        }

        return $this->bookings->book($proposal, ResourceBooking::CONFIRMED, null, $admin);
    }

    /** Step 4: the deal's value, and the stage the pipeline names — the match. */
    private function moveDeal(Proposal $proposal): void
    {
        /** @var Deal $deal */
        $deal = Deal::query()->with('pipeline')->findOrFail($proposal->deal_id);
        $deal->value = $proposal->total;
        $deal->currency = $proposal->currency;
        $deal->save();

        $stage = $this->stages->acceptedStage($deal->pipeline);

        if ($stage === null) {
            return;
        }

        if ((string) $deal->stage_id === (string) $stage->id) {
            // Already there: the match by the same rule, for a contact the
            // stage has not made a client yet.
            $this->grant->dealEnteredStage($deal);

            return;
        }

        $this->move->execute($deal, $stage);
    }

    /** Step 5: the menus the proposal names become the event's choice — plus any already chosen. */
    private function offerMenus(Proposal $proposal, ResourceBooking $booking): void
    {
        if ($booking->plan()->doesntExist()) {
            return;
        }

        $named = $proposal->lines()
            ->where('kind', ProposalLine::MENU)
            ->whereNotNull('ref')
            ->pluck('ref')
            ->map(fn ($id) => (string) $id)
            ->all();

        $ids = Menu::query()->whereIn('id', $named)->pluck('id')->map(fn ($id) => (string) $id)->all();

        if ($ids === []) {
            return;
        }

        $current = EventMenu::query()->where('booking_id', $booking->id)->first();
        $chosen = array_map('strval', array_filter([$current?->menu_id, $current?->child_menu_id]));

        $this->eventMenus->settings($booking, ['offered_menu_ids' => array_values(array_unique([...$ids, ...$chosen]))]);
    }

    /** Step 6: the charges from the terms, unless the event has some already. */
    private function planPayments(Proposal $proposal, ResourceBooking $booking, ?Admin $admin): void
    {
        $exists = PaymentCharge::query()
            ->where('booking_id', $booking->id)
            ->where('state', '!=', PaymentCharge::CANCELLED)
            ->exists();

        if ($exists || (float) $proposal->total <= 0) {
            return;
        }

        $input = $this->schedule->input(
            $proposal,
            Proposal::today(),
            CarbonImmutable::parse($booking->starts_at->toDateString()),
        );

        $this->charges->plan($booking, $input, $admin);
    }

    /** "client" when the contact may use the portal now, "prospect" otherwise. */
    public static function relationship(Contact $contact): string
    {
        return $contact->refresh()->hasPortalAccess() ? 'client' : 'prospect';
    }
}
