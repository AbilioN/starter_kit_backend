<?php

namespace App\Application\Proposals;

use App\Application\Events\EventOwnerNotifier;
use App\Application\Platform\ConnectedTenant;
use App\Application\Platform\PlatformUrls;
use App\Application\UseCases\Template\RenderSystemTemplateUseCase;
use App\Models\Proposal;
use App\Notifications\ProposalAnsweredNotification;
use App\Notifications\ProposalEmailNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Who hears about a proposal (root docs/32 §4), always after the commit and
 * best effort — a failed message never undoes what was done, and is logged:
 *
 * - the person, by e-mail, from the tenant's `proposal_sent` and
 *   `proposal_accepted` templates in the proposal's language, with the link
 *   to it in the web portal;
 * - the deal's owner, in the panel (EventOwnerNotifier's recipient rule).
 */
class ProposalNotifier
{
    public function __construct(
        private RenderSystemTemplateUseCase $templates,
        private EventOwnerNotifier $owners,
        private PlatformUrls $urls,
        private ConnectedTenant $tenants,
        private ProposalLanguage $language,
    ) {}

    public function sent(Proposal $proposal): void
    {
        $this->email($proposal, ProposalTemplates::SENT, []);
    }

    public function accepted(Proposal $proposal, ?string $recordedByAdminId): void
    {
        $locale = $this->language->of($proposal);
        $this->email($proposal, ProposalTemplates::ACCEPTED, [
            'accepted_at' => ProposalFormat::date($proposal->accepted_at, $locale),
        ]);
        $this->owner($proposal, ProposalAnsweredNotification::ACCEPTED, null, $recordedByAdminId);
    }

    public function declined(Proposal $proposal): void
    {
        $this->owner($proposal, ProposalAnsweredNotification::DECLINED, $proposal->decline_reason);
    }

    /** The person tried to accept, and the date had been taken meanwhile. */
    public function dateTaken(Proposal $proposal): void
    {
        $this->owner($proposal, ProposalAnsweredNotification::DATE_TAKEN, null);
    }

    /** @param array<string, string> $extra */
    private function email(Proposal $proposal, string $key, array $extra): void
    {
        try {
            $contact = $proposal->deal?->contact;

            if ($contact === null || $contact->email === null || $contact->email === '') {
                return;
            }

            $tenant = $this->tenants->get();
            $locale = $this->language->of($proposal);
            $values = [
                'name' => (string) $contact->name,
                'proposal_title' => (string) $proposal->title,
                'proposal_number' => $proposal->number.' v'.$proposal->version,
                'total' => ProposalFormat::money($proposal->total, $proposal->currency, $locale),
                'valid_until' => ProposalFormat::date($proposal->valid_until, $locale),
                'action_url' => $tenant === null ? '' : $this->urls->portalProposal($tenant->subdomain, (string) $proposal->id),
                ...$extra,
            ];

            // The subject is plain text; the body is HTML, so the values
            // someone typed (a name, a title) are escaped there.
            $rendered = $this->templates->execute($key, $values, $locale, array_map(
                fn (string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                $values,
            ));

            Notification::route('mail', $contact->email)->notify(
                new ProposalEmailNotification($rendered['subject'], $rendered['body'], $tenant?->name),
            );
        } catch (\Throwable $e) {
            Log::warning('Proposal e-mail failed', ['proposal_id' => (string) $proposal->id, 'template' => $key, 'error' => $e->getMessage()]);
        }
    }

    private function owner(Proposal $proposal, string $what, ?string $detail, ?string $exceptAdminId = null): void
    {
        $this->owners->notifyForDeal($proposal->deal, fn () => new ProposalAnsweredNotification(
            $what,
            (string) $proposal->id,
            $proposal->number.' v'.$proposal->version,
            (string) $proposal->title,
            (string) ($proposal->deal?->contact?->name ?? ''),
            $detail,
        ), 'Proposal '.$what, $exceptAdminId);
    }
}
