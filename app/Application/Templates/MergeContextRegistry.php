<?php

namespace App\Application\Templates;

use App\Application\Proposals\ProposalMergeContext;
use App\Domain\Services\MergeContextInterface;

/**
 * Which record a template is merged with, chosen by the template's `key`
 * (root docs/32 §3). Most templates use the one bound MergeContextInterface;
 * a system template made for one kind of record names that record's context
 * here. One resolver, several contexts — not a second resolver.
 */
class MergeContextRegistry
{
    /** @var array<string, class-string<MergeContextInterface>> */
    private const BY_KEY = [
        'proposal_document' => ProposalMergeContext::class,
    ];

    public function for(?string $templateKey): MergeContextInterface
    {
        $class = $templateKey === null ? null : (self::BY_KEY[$templateKey] ?? null);

        return app($class ?? MergeContextInterface::class);
    }
}
