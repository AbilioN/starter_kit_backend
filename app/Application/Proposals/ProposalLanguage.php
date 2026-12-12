<?php

namespace App\Application\Proposals;

use App\Application\Services\TenantLocales;
use App\Models\Contact;
use App\Models\Proposal;

/**
 * The language a proposal is written in (root docs/32 §3): the one stored
 * when it was sent; before that, the contact's when the product speaks it,
 * else the tenant's default.
 */
class ProposalLanguage
{
    public function __construct(private TenantLocales $locales) {}

    public function of(Proposal $proposal): string
    {
        if (is_string($proposal->locale) && $proposal->locale !== '') {
            return $proposal->locale;
        }

        return $this->forContact($proposal->deal?->contact);
    }

    public function forContact(?Contact $contact): string
    {
        $wanted = is_string($contact?->locale) ? strtolower(substr($contact->locale, 0, 2)) : null;

        return $wanted !== null && in_array($wanted, $this->locales->available(), true)
            ? $wanted
            : $this->locales->default();
    }
}
