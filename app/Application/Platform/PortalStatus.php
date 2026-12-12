<?php

namespace App\Application\Platform;

use App\Application\UseCases\Platform\GrantPortalAccessUseCase;
use App\Models\Contact;

/**
 * A contact's place in the customer portal, as the panel shows it
 * (root docs/29 §5.4): `{ status, invited_at, linked, client, ended_at }`.
 *
 * `pending_match` is an addition for the panel's sake: a deal of theirs
 * stands at a stage that grants the portal and they have no access yet —
 * waiting for the person to accept an invitation, or for an e-mail to send
 * one to.
 */
class PortalStatus
{
    public function __construct(private GrantPortalAccessUseCase $grant) {}

    /** @return array<string, mixed> */
    public function of(Contact $contact): array
    {
        return [
            'status' => $contact->portalStatus(),
            'invited_at' => $contact->portal_invited_at?->toIso8601String(),
            'linked' => $contact->platform_account_id !== null,
            'client' => $contact->hasPortalAccess(),
            'ended_at' => $contact->portal_ended_at?->toIso8601String(),
            'pending_match' => ! $contact->hasPortalAccess() && $this->grant->standsAtGrantingStage($contact),
        ];
    }
}
