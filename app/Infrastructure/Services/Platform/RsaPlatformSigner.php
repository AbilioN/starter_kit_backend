<?php

namespace App\Infrastructure\Services\Platform;

use App\Domain\Services\PlatformSignerInterface;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The CRM's RSA-2048 key toward the platform (root docs/29 §3).
 *
 * One PEM file (`platform.key_path`), private key only: the public half and
 * the `kid` are derived from it, so the JWKS can never disagree with what
 * signs. `kid` is the first 16 hex characters of the SHA-256 of the public
 * key's DER (SubjectPublicKeyInfo) — the same rule the platform applies to
 * its own key, so either side can compute the other's.
 */
final class RsaPlatformSigner implements PlatformSignerInterface
{
    /** @var array{private: string, n: string, e: string, kid: string}|null */
    private ?array $key = null;

    private ?string $loadedFrom = null;

    public function hasKey(): bool
    {
        return is_file($this->path());
    }

    public function ensureKey(bool $force = false): string
    {
        if (! $force && $this->hasKey()) {
            return $this->key()['kid'];
        }

        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($resource === false || ! openssl_pkey_export($resource, $pem)) {
            throw new RuntimeException('OpenSSL could not create an RSA key: '.(openssl_error_string() ?: 'unknown error'));
        }

        $path = $this->path();
        File::ensureDirectoryExists(dirname($path), 0700);

        // Written beside the target and renamed over it, so a reader never
        // sees half a key.
        $temporary = $path.'.'.Str::random(8).'.tmp';
        File::put($temporary, $pem);
        @chmod($temporary, 0600);
        File::move($temporary, $path);

        $this->key = null;

        return $this->key()['kid'];
    }

    public function jwks(): array
    {
        if (! $this->hasKey()) {
            return ['keys' => []];
        }

        $key = $this->key();

        return ['keys' => [[
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $key['kid'],
            'n' => $key['n'],
            'e' => $key['e'],
        ]]];
    }

    public function serverToken(string $tenant, string $body, ?string $subject = null): string
    {
        $key = $this->key();
        $now = now()->getTimestamp();

        $claims = [
            'iss' => (string) config('platform.crm_issuer', 'crm'),
            'aud' => (string) config('platform.platform_issuer', 'platform'),
            'typ' => 'server',
            'tenant' => $tenant,
            'jti' => (string) Str::uuid(),
            'iat' => $now,
            'exp' => $now + (int) config('platform.server_token_ttl_seconds', 300),
            'body_sha256' => hash('sha256', $body),
        ];

        if ($subject !== null) {
            $claims['sub'] = $subject;
        }

        return JWT::encode($claims, $key['private'], 'RS256', $key['kid']);
    }

    /** @return array{private: string, n: string, e: string, kid: string} */
    private function key(): array
    {
        $path = $this->path();

        if ($this->key !== null && $this->loadedFrom === $path) {
            return $this->key;
        }

        if (! is_file($path)) {
            throw new RuntimeException('The CRM has no platform signing key. Run `php artisan platform:keys`.');
        }

        $pem = (string) file_get_contents($path);
        $private = openssl_pkey_get_private($pem);
        $details = $private === false ? false : openssl_pkey_get_details($private);

        if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new RuntimeException("The platform signing key at {$path} is not an RSA private key.");
        }

        $der = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', (string) $details['key']), true);

        $this->loadedFrom = $path;

        return $this->key = [
            'private' => $pem,
            'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
            'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
            'kid' => substr(hash('sha256', (string) $der), 0, 16),
        ];
    }

    private function path(): string
    {
        return (string) config('platform.key_path');
    }
}
