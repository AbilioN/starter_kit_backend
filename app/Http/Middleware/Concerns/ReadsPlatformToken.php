<?php

namespace App\Http\Middleware\Concerns;

use App\Domain\Platform\PlatformToken;
use App\Domain\Platform\PlatformTokenException;
use App\Domain\Services\PlatformTokenVerifierInterface;
use Illuminate\Http\Request;

/**
 * What the platform's server calls and the portal clients' calls share
 * (root docs/29 §3.1): the bearer token, verified, and issued for the tenant
 * this request resolved to.
 */
trait ReadsPlatformToken
{
    private function verifiedToken(Request $request, PlatformTokenVerifierInterface $verifier, string $type): PlatformToken
    {
        // An installation that has not opted in looks like one where this was
        // never built.
        if (! config('platform.enabled')) {
            abort(404);
        }

        $bearer = $request->bearerToken();

        if ($bearer === null || $bearer === '') {
            throw new PlatformTokenException('missing_token');
        }

        $token = $verifier->verify($bearer, $type);

        $tenant = app()->bound('currentTenant') ? (string) app('currentTenant')->subdomain : null;

        if ($tenant === null || $token->tenant !== $tenant) {
            throw new PlatformTokenException('wrong_tenant');
        }

        return $token;
    }
}
