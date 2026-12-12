<?php

namespace App\Infrastructure\Services\Platform;

use App\Domain\Platform\PlatformToken;
use App\Domain\Platform\PlatformTokenException;
use App\Domain\Services\PlatformTokenVerifierInterface;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Verifies a token the platform signed, offline, against its JWKS
 * (root docs/29 §3).
 *
 * - **RS256 only.** The header's `alg` is checked before anything else, and
 *   every key is built as an RS256 key whatever its JWK says, so neither
 *   `none` nor an HMAC confusion can get through.
 * - **The JWKS is cached 10 minutes, and refetched once on an unknown
 *   `kid`** — which is what a key rotation looks like from here. The forced
 *   refetch is limited to one every 10 seconds, so a stream of made-up kids
 *   cannot turn every request into a call to the platform.
 * - **A last good copy is kept** beside the cache. When the platform is down
 *   at the moment the cache expires, tokens it signed before going down
 *   still verify; only with no copy at all is the answer 503, never a 401
 *   that would make a client throw its session away.
 */
final class JwksPlatformTokenVerifier implements PlatformTokenVerifierInterface
{
    private const CACHE_KEY = 'platform:jwks';

    private const STALE_KEY = 'platform:jwks:last-good';

    private const REFETCH_LOCK = 'platform:jwks:refetch';

    public function verify(string $jwt, string $expectedType): PlatformToken
    {
        $header = $this->header($jwt);

        if (($header['alg'] ?? null) !== 'RS256') {
            throw new PlatformTokenException('invalid_token');
        }

        $kid = $header['kid'] ?? null;

        if (! is_string($kid) || $kid === '') {
            throw new PlatformTokenException('invalid_token');
        }

        $keys = $this->keys(refresh: false);

        if (! isset($keys[$kid])) {
            $keys = $this->keys(refresh: true);
        }

        if (! isset($keys[$kid])) {
            throw new PlatformTokenException('invalid_token');
        }

        $claims = $this->decode($jwt, $kid, $keys[$kid]);

        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];

        if (($claims['iss'] ?? null) !== (string) config('platform.platform_issuer', 'platform')
            || ! in_array((string) config('platform.crm_issuer', 'crm'), $audiences, true)
            || ($claims['typ'] ?? null) !== $expectedType
            || ! is_numeric($claims['exp'] ?? null)) {
            throw new PlatformTokenException('invalid_token');
        }

        return new PlatformToken(
            type: $expectedType,
            subject: $this->stringClaim($claims, 'sub'),
            tenant: $this->stringClaim($claims, 'tenant'),
            jti: $this->stringClaim($claims, 'jti'),
            expiresAt: (int) $claims['exp'],
            bodySha256: $this->stringClaim($claims, 'body_sha256'),
            claims: $claims,
        );
    }

    /** @return array<string, mixed> */
    private function header(string $jwt): array
    {
        $segments = explode('.', $jwt);

        if (count($segments) !== 3) {
            throw new PlatformTokenException('invalid_token');
        }

        try {
            $header = JWT::jsonDecode(JWT::urlsafeB64Decode($segments[0]));
        } catch (Throwable) {
            throw new PlatformTokenException('invalid_token');
        }

        return is_object($header) ? (array) $header : throw new PlatformTokenException('invalid_token');
    }

    /** @return array<string, mixed> */
    private function decode(string $jwt, string $kid, Key $key): array
    {
        $leeway = JWT::$leeway;
        $timestamp = JWT::$timestamp;

        // `now()` rather than time(), so the clock tests travel with is the
        // one the expiry is checked against.
        JWT::$leeway = (int) config('platform.leeway_seconds', 30);
        JWT::$timestamp = now()->getTimestamp();

        try {
            $payload = JWT::decode($jwt, [$kid => $key]);
        } catch (ExpiredException) {
            throw new PlatformTokenException('token_expired');
        } catch (Throwable) {
            throw new PlatformTokenException('invalid_token');
        } finally {
            JWT::$leeway = $leeway;
            JWT::$timestamp = $timestamp;
        }

        return json_decode((string) json_encode($payload), true) ?: [];
    }

    /** @return array<string, Key> */
    private function keys(bool $refresh): array
    {
        if (! $refresh) {
            $cached = Cache::get(self::CACHE_KEY);

            if (is_array($cached)) {
                return $this->parse($cached);
            }
        } elseif (! Cache::add(self::REFETCH_LOCK, 1, 10)) {
            return $this->parse((array) (Cache::get(self::CACHE_KEY) ?? Cache::get(self::STALE_KEY) ?? []));
        }

        $jwks = $this->fetch();

        if ($jwks === null) {
            $stale = Cache::get(self::STALE_KEY);

            if (is_array($stale)) {
                return $this->parse($stale);
            }

            throw new PlatformTokenException('jwks_unavailable', 503);
        }

        Cache::put(self::CACHE_KEY, $jwks, (int) config('platform.jwks_cache_seconds', 600));
        Cache::forever(self::STALE_KEY, $jwks);

        return $this->parse($jwks);
    }

    /** @return array<string, mixed>|null */
    private function fetch(): ?array
    {
        $url = (string) config('platform.platform_jwks_url');

        try {
            $response = Http::acceptJson()->timeout(5)->get($url);
        } catch (Throwable $e) {
            Log::warning('Platform JWKS could not be fetched', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        }

        $jwks = $response->successful() ? $response->json() : null;

        if (! is_array($jwks) || ! is_array($jwks['keys'] ?? null)) {
            Log::warning('Platform JWKS answered without keys', ['url' => $url, 'status' => $response->status()]);

            return null;
        }

        return $jwks;
    }

    /**
     * @param  array<string, mixed>  $jwks
     * @return array<string, Key>
     */
    private function parse(array $jwks): array
    {
        $keys = [];

        foreach ($jwks['keys'] ?? [] as $jwk) {
            if (! is_array($jwk) || ($jwk['kty'] ?? null) !== 'RSA' || ! is_string($jwk['kid'] ?? null)) {
                continue;
            }

            if (isset($jwk['use']) && $jwk['use'] !== 'sig') {
                continue;
            }

            try {
                $parsed = JWK::parseKey(['alg' => 'RS256'] + $jwk, 'RS256');
            } catch (Throwable) {
                continue;
            }

            if ($parsed === null || $parsed->getAlgorithm() !== 'RS256') {
                continue;
            }

            $keys[$jwk['kid']] = $parsed;
        }

        return $keys;
    }

    /** @param array<string, mixed> $claims */
    private function stringClaim(array $claims, string $name): ?string
    {
        $value = $claims[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
