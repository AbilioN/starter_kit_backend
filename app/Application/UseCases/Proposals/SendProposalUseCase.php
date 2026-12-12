<?php

namespace App\Application\UseCases\Proposals;

use App\Application\Proposals\ProposalDocument;
use App\Application\Proposals\ProposalLanguage;
use App\Application\Proposals\ProposalNotifier;
use App\Application\UseCases\Platform\InviteContactToPortalUseCase;
use App\Domain\Exceptions\EventConflictException;
use App\Helpers\Settings;
use App\Models\Admin;
use App\Models\File;
use App\Models\Proposal;
use App\Models\ResourceBooking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sends a draft (root docs/32 §4.1), all or nothing:
 *
 * 1. It needs a line, a total above zero, a validity from today on, and a
 *    way to reach the person (422 otherwise; nothing is sent).
 * 2. **The date**: a proposal that names a resource and its days holds them
 *    for the deal until the end of `valid_until` — or reuses the deal's live
 *    booking of exactly those days. A taken date is 409 `date_taken`.
 * 3. The PDF is rendered and stored once (the snapshot and its SHA-256),
 *    the proposal is `sent` in the contact's language, and the deal's other
 *    sent proposal is withdrawn.
 * 4. **The person is told**: with a platform account, an e-mail
 *    (`proposal_sent`) with the portal link, after the commit; without one
 *    but with an e-mail, a portal invitation saying a proposal is waiting
 *    (`invitation.requested` with `reason: proposal`, in the outbox).
 */
class SendProposalUseCase
{
    public function __construct(
        private ProposalDocument $document,
        private ProposalBookings $bookings,
        private ProposalLanguage $language,
        private ProposalNotifier $notifier,
        private InviteContactToPortalUseCase $invite,
    ) {}

    public function execute(Proposal $proposal, Admin $admin): Proposal
    {
        $proposal->loadMissing('deal.contact');
        $this->assertSendable($proposal);
        $contact = $proposal->deal->contact;
        $byInvitation = $contact->platform_account_id === null;

        $stored = null;

        try {
            $sent = DB::transaction(function () use ($proposal, $admin, $contact, $byInvitation, &$stored) {
                $locked = Proposal::query()->with('deal.contact')->whereKey($proposal->id)->lockForUpdate()->firstOrFail();

                if ($locked->state !== Proposal::DRAFT) {
                    throw new EventConflictException(__('proposals.errors.closed'), 'proposal_closed', ['state' => $locked->effectiveState()]);
                }

                if ($this->bookings->names($locked)) {
                    $booking = $this->bookings->existing($locked)
                        ?? $this->bookings->book($locked, ResourceBooking::HELD, $this->endOfValidity($locked), $admin);
                    $locked->booking_id = (string) $booking->id;
                }

                $locked->state = Proposal::SENT;
                $locked->sent_at = now();
                $locked->locale = $this->language->forContact($contact);
                $locked->save();

                Proposal::query()
                    ->where('deal_id', $locked->deal_id)
                    ->where('state', Proposal::SENT)
                    ->whereKeyNot($locked->id)
                    ->get()
                    ->each(fn (Proposal $other) => $other->update(['state' => Proposal::WITHDRAWN, 'withdrawn_at' => now()]));

                [$stored, $sha] = $this->document->snapshot($locked);
                $locked->pdf_file_id = (string) $stored->id;
                $locked->pdf_sha256 = $sha;
                $locked->save();

                if ($byInvitation) {
                    $this->invite->execute($contact, ['reason' => 'proposal', 'proposal_title' => (string) $locked->title]);
                } else {
                    DB::afterCommit(fn () => $this->notifier->sent($locked));
                }

                return $locked;
            });
        } catch (\Throwable $e) {
            $this->document->discard($stored instanceof File ? $stored : null);

            throw $e;
        }

        return $sent->fresh(['lines', 'deal.contact']);
    }

    private function assertSendable(Proposal $proposal): void
    {
        if ($proposal->state !== Proposal::DRAFT) {
            throw new EventConflictException(__('proposals.errors.closed'), 'proposal_closed', ['state' => $proposal->effectiveState()]);
        }

        $errors = [];

        if (! $proposal->lines()->exists()) {
            $errors['lines'] = __('proposals.validation.no_lines');
        } elseif ((float) $proposal->total <= 0) {
            $errors['total'] = __('proposals.validation.total_not_positive');
        }

        if ($proposal->valid_until === null || $proposal->valid_until->toDateString() < Proposal::today()->toDateString()) {
            $errors['valid_until'] = __('proposals.validation.valid_until_past');
        }

        $contact = $proposal->deal?->contact;

        if ($contact === null || ($contact->platform_account_id === null && ($contact->email === null || $contact->email === ''))) {
            $errors['contact'] = __('proposals.validation.contact_no_email');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** The end of `valid_until` in the tenant's time zone: when an unanswered proposal's hold lapses. */
    private function endOfValidity(Proposal $proposal): CarbonImmutable
    {
        $zone = (string) (Settings::get('app.timezone') ?: config('app.timezone', 'UTC'));

        try {
            return CarbonImmutable::parse($proposal->valid_until->toDateString(), $zone)->endOfDay()->utc();
        } catch (\Throwable) {
            return CarbonImmutable::parse($proposal->valid_until->toDateString())->endOfDay();
        }
    }
}
