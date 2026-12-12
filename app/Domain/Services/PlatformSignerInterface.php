<?php

namespace App\Domain\Services;

/**
 * The CRM's own key toward the platform (root docs/29 §3): it signs the
 * webhooks and publishes its public half as a JWKS.
 */
interface PlatformSignerInterface
{
    /** Whether a private key exists (`php artisan platform:keys`). */
    public function hasKey(): bool;

    /**
     * Creates the key pair when none exists, or replaces it with `$force`.
     *
     * @return string the new key's kid, or the existing one's
     */
    public function ensureKey(bool $force = false): string;

    /** @return array{keys: array<int, array<string, string>>} */
    public function jwks(): array;

    /**
     * A server token (`typ=server`, 5 minutes, single-use `jti`) whose
     * `body_sha256` covers `$body` exactly.
     */
    public function serverToken(string $tenant, string $body, ?string $subject = null): string;
}
