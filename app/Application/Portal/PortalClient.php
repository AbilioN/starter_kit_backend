<?php

namespace App\Application\Portal;

use App\Models\Contact;
use App\Models\User;

/**
 * Who is using the portal: the contact that is theirs and, for a client, the
 * tenant user the match created. Everything the portal reads or writes is
 * reached through this contact's deals (root docs/29 §5.7).
 *
 * A **prospect** (root docs/32 §5.1) has no user yet: a contact linked to
 * the account, never matched and never ended. They reach `/me`, `/home` and
 * their proposals only; `portal.client` refuses them everything else.
 */
final class PortalClient
{
    public const CLIENT = 'client';

    public const PROSPECT = 'prospect';

    public function __construct(
        public readonly Contact $contact,
        public readonly ?User $user,
    ) {}

    public function isProspect(): bool
    {
        return $this->user === null;
    }

    public function relationship(): string
    {
        return $this->isProspect() ? self::PROSPECT : self::CLIENT;
    }
}
