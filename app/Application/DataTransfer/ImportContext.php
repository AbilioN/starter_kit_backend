<?php

namespace App\Application\DataTransfer;

use App\Models\Admin;

/**
 * What a host needs to judge and create one chunk of rows.
 *
 * Built per chunk, never shared between jobs: `lookups` holds what the host
 * preloaded for these rows (statuses, admins, existing e-mails), and a
 * long-lived worker must not carry one tenant's lookups into the next.
 */
final class ImportContext
{
    /** @var array<string, mixed> */
    public array $lookups = [];

    /** @param array<string, mixed> $options the import's options (defaults, formats) */
    public function __construct(
        public readonly CellParser $parser,
        public readonly Admin $admin,
        public readonly array $options,
    ) {}
}
