<?php

namespace App\Application\Portal;

use App\Models\Contact;
use App\Models\User;

/**
 * Who is using the portal: the tenant user the match created, and the
 * contact that is theirs. Everything the portal reads or writes is reached
 * through this contact's deals (root docs/29 §5.7).
 */
final class PortalClient
{
    public function __construct(
        public readonly Contact $contact,
        public readonly User $user,
    ) {}
}
