<?php

namespace App\Console\Commands;

use App\Domain\Services\PlatformSignerInterface;
use Illuminate\Console\Command;

/**
 * Creates the CRM's RSA-2048 signing key for the platform (root docs/29 §3),
 * at `platform.key_path` (storage/app/keys/crm-platform.pem, git-ignored).
 * Does nothing when one exists, unless --force: rotating the key makes the
 * platform refetch the JWKS on the first webhook with the new `kid`.
 */
class PlatformKeysCommand extends Command
{
    protected $signature = 'platform:keys
        {--force : Replace an existing key (a rotation)}';

    protected $description = 'Create the CRM key pair that signs webhooks to the customer platform';

    public function handle(PlatformSignerInterface $signer): int
    {
        $existed = $signer->hasKey();
        $kid = $signer->ensureKey((bool) $this->option('force'));

        $this->info(match (true) {
            $existed && ! $this->option('force') => "A key already exists (kid {$kid}). Use --force to replace it.",
            $existed => "Key replaced (kid {$kid}). The platform picks it up from /api/platform/jwks.json.",
            default => "Key created (kid {$kid}) at ".config('platform.key_path').'.',
        });

        return self::SUCCESS;
    }
}
