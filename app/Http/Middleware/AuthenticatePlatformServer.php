<?php

namespace App\Http\Middleware;

use App\Domain\Platform\PlatformToken;
use App\Domain\Platform\PlatformTokenException;
use App\Domain\Services\PlatformTokenVerifierInterface;
use App\Http\Middleware\Concerns\ReadsPlatformToken;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * `platform.server`: a call from the platform's server (root docs/29 §3.1,
 * §5.2), carrying a server token.
 *
 * Beyond the signature and the tenant:
 * - **`body_sha256` must match the bytes received**, so the signature covers
 *   the payload and not only the headers;
 * - **each `jti` is used once**: it is kept until the token expires, and a
 *   second use is refused — checked last, so a request refused for another
 *   reason does not burn its token.
 *
 * Implements AuthenticatesRequests (a marker) so the priority list sorts it
 * after IdentifyTenant, like auth:sanctum.
 */
class AuthenticatePlatformServer implements AuthenticatesRequests
{
    use ReadsPlatformToken;

    public function __construct(private PlatformTokenVerifierInterface $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->verifiedToken($request, $this->verifier, PlatformToken::TYPE_SERVER);

        $body = $request->getContent();

        if ($body !== '' || $token->bodySha256 !== null) {
            if ($token->bodySha256 === null || ! hash_equals(strtolower($token->bodySha256), hash('sha256', $body))) {
                throw new PlatformTokenException('body_mismatch');
            }
        }

        if ($token->jti === null) {
            throw new PlatformTokenException('invalid_token');
        }

        $ttl = max(1, $token->expiresAt - now()->getTimestamp() + (int) config('platform.leeway_seconds', 30));

        if (! Cache::add('platform:jti:'.hash('sha256', $token->jti), 1, $ttl)) {
            throw new PlatformTokenException('replayed');
        }

        $request->attributes->set('platform_token', $token);

        return $next($request);
    }
}
