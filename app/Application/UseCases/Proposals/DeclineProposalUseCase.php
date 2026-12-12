<?php

namespace App\Application\UseCases\Proposals;

use App\Application\Proposals\ProposalNotifier;
use App\Domain\Exceptions\EventConflictException;
use App\Models\Proposal;
use Illuminate\Support\Facades\DB;

/**
 * The person declines a sent proposal in the portal (root docs/32 §4.3),
 * with a reason if they give one. The deal's owner is told; the hold is
 * left to lapse, in case a new version follows.
 */
class DeclineProposalUseCase
{
    public function __construct(private ProposalNotifier $notifier) {}

    public function execute(Proposal $proposal, ?string $reason): Proposal
    {
        $declined = DB::transaction(function () use ($proposal, $reason) {
            $locked = Proposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();

            if ($locked->state !== Proposal::SENT) {
                throw new EventConflictException(__('proposals.errors.closed'), 'proposal_closed', ['state' => $locked->effectiveState()]);
            }

            if ($locked->isPastValidity()) {
                throw new EventConflictException(__('proposals.errors.expired'), 'proposal_expired', ['valid_until' => $locked->valid_until->toDateString()]);
            }

            $reason = $reason === null ? null : trim($reason);

            $locked->state = Proposal::DECLINED;
            $locked->declined_at = now();
            $locked->decline_reason = $reason === '' ? null : mb_substr($reason, 0, 500);
            $locked->save();

            return $locked;
        });

        $this->notifier->declined($declined->load('deal.contact'));

        return $declined;
    }
}
