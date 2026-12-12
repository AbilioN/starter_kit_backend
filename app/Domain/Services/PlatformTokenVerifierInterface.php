<?php

namespace App\Domain\Services;

use App\Domain\Platform\PlatformToken;
use App\Domain\Platform\PlatformTokenException;

/**
 * Checks a token the platform signed (root docs/29 §3.1) against the
 * platform's JWKS: RS256 only, issuer, audience, type and lifetime.
 */
interface PlatformTokenVerifierInterface
{
    /** @throws PlatformTokenException */
    public function verify(string $jwt, string $expectedType): PlatformToken;
}
