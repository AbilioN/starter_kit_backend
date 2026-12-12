<?php

namespace App\Domain\Platform;

/**
 * A verified token from the platform (root docs/29 §3.1): its signature, issuer,
 * audience, type and lifetime have been checked. What it may be used for —
 * the tenant, a replay, the body — is checked by whoever receives it.
 */
final class PlatformToken
{
    public const TYPE_PORTAL = 'portal';

    public const TYPE_SERVER = 'server';

    /** @param array<string, mixed> $claims */
    public function __construct(
        public readonly string $type,
        public readonly ?string $subject,
        public readonly ?string $tenant,
        public readonly ?string $jti,
        public readonly int $expiresAt,
        public readonly ?string $bodySha256,
        public readonly array $claims,
    ) {}
}
