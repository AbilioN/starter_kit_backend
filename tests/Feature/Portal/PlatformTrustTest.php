<?php

namespace Tests\Feature\Portal;

use App\Domain\Services\PlatformSignerInterface;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Str;

/**
 * Who the CRM trusts, and how (root docs/29 §3): the platform's tokens,
 * verified offline against its JWKS; the CRM's own key, published for the
 * platform to verify webhooks with.
 */
class PlatformTrustTest extends PortalTestCase
{
    public function test_the_crm_publishes_its_key_without_a_tenant_and_the_kid_is_the_der_hash(): void
    {
        $kid = app(PlatformSignerInterface::class)->ensureKey();

        // A host no tenant answers to, and no ?tenant=: like /api/health.
        $this->useTenantHost('nobody-here');
        $jwks = $this->getJson('/api/platform/jwks.json')->assertOk()->json();

        $this->assertCount(1, $jwks['keys']);
        $this->assertSame($kid, $jwks['keys'][0]['kid']);
        $this->assertSame(['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256'], array_intersect_key($jwks['keys'][0], array_flip(['kty', 'use', 'alg'])));

        // kid = first 16 hex chars of SHA-256 of the public key's DER.
        $pem = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents(config('platform.key_path'))))['key'];
        $der = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem));
        $this->assertSame(substr(hash('sha256', $der), 0, 16), $kid);

        // And it verifies what the CRM signs.
        $token = app(PlatformSignerInterface::class)->serverToken('crm', '{"a":1}');
        $claims = (array) JWT::decode($token, JWK::parseKeySet($jwks));
        $this->assertSame(['crm', 'platform', 'server', 'crm'], [$claims['iss'], $claims['aud'], $claims['typ'], $claims['tenant']]);
        $this->assertSame(hash('sha256', '{"a":1}'), $claims['body_sha256']);
        $this->assertLessThanOrEqual(300, $claims['exp'] - $claims['iat']);
    }

    public function test_a_portal_token_for_another_tenant_is_refused(): void
    {
        [, , $account] = $this->client();

        $this->portal('GET', '/me', $account)->assertOk();

        $this->portal('GET', '/me', $account, [], ['tenant' => 'someone-else'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'wrong_tenant')
            ->assertJsonStructure(['message', 'code']);
    }

    public function test_tokens_that_are_not_genuine_or_not_for_this_use_are_refused(): void
    {
        [, , $account] = $this->client();

        // Missing.
        $this->getJson('/api/portal/v1/me')->assertStatus(401)->assertJsonPath('code', 'missing_token');

        // Signed by a key the platform does not publish.
        $this->getJson('/api/portal/v1/me', ['Authorization' => 'Bearer '.$this->portalToken($account, [], self::otherKey())])
            ->assertStatus(401)->assertJsonPath('code', 'invalid_token');

        // A server token is not a portal token; a token for another audience is no token for us.
        $this->portal('GET', '/me', $account, [], ['typ' => 'server'])->assertStatus(401)->assertJsonPath('code', 'invalid_token');
        $this->portal('GET', '/me', $account, [], ['aud' => 'platform'])->assertStatus(401)->assertJsonPath('code', 'invalid_token');
        $this->portal('GET', '/me', $account, [], ['iss' => 'crm'])->assertStatus(401)->assertJsonPath('code', 'invalid_token');

        // Expired beyond the 30 s of skew; within it, still fine.
        $now = now()->getTimestamp();
        $this->portal('GET', '/me', $account, [], ['iat' => $now - 960, 'exp' => $now - 60])->assertStatus(401)->assertJsonPath('code', 'token_expired');
        $this->portal('GET', '/me', $account, [], ['iat' => $now - 920, 'exp' => $now - 20])->assertOk();

        // Only RS256: an HS256 token keyed with the public modulus gets nowhere.
        $hs = JWT::encode(['iss' => 'platform', 'aud' => 'crm', 'typ' => 'portal', 'sub' => $account, 'tenant' => 'crm', 'exp' => $now + 60], 'secret-secret-secret-secret-secret', 'HS256', self::platformKey()['kid']);
        $this->getJson('/api/portal/v1/me', ['Authorization' => 'Bearer '.$hs])->assertStatus(401)->assertJsonPath('code', 'invalid_token');

        // Garbage.
        $this->getJson('/api/portal/v1/me', ['Authorization' => 'Bearer not.a.token'])->assertStatus(401)->assertJsonPath('code', 'invalid_token');
    }

    public function test_the_jwks_is_cached_and_refetched_once_when_the_platform_rotates_its_key(): void
    {
        [, , $account] = $this->client();

        $this->portal('GET', '/me', $account)->assertOk();
        $this->portal('GET', '/me', $account)->assertOk();
        $this->assertSame(1, $this->jwksFetches, 'the JWKS is cached between requests');

        // The platform rotates: the new kid is unknown here, so the JWKS is
        // fetched again, once, and the token verifies.
        $this->publishedKeys = [self::platformKey()['jwk'], self::otherKey()['jwk']];
        $this->getJson('/api/portal/v1/me', ['Authorization' => 'Bearer '.$this->portalToken($account, [], self::otherKey())])->assertOk();
        $this->assertSame(2, $this->jwksFetches);
    }

    public function test_server_tokens_are_single_use_and_cover_the_body(): void
    {
        $body = ['platform_account_id' => 'acc_x', 'invitation_id' => 'inv'];
        $token = $this->serverToken(json_encode($body));

        // The same token a second time: replayed (whatever the first answered).
        $this->platformCall('POST', '/api/platform/v1/contacts/'.Str::uuid().'/link', $body, token: $token)->assertStatus(404);
        $this->platformCall('POST', '/api/platform/v1/contacts/'.Str::uuid().'/link', $body, token: $token)
            ->assertStatus(401)->assertJsonPath('code', 'replayed');

        // A body that is not the one signed.
        $this->platformCall('POST', '/api/platform/v1/contacts/'.Str::uuid().'/link', $body, ['body_sha256' => hash('sha256', '{"other":1}')])
            ->assertStatus(401)->assertJsonPath('code', 'body_mismatch');

        // A body with no hash at all.
        $this->platformCall('POST', '/api/platform/v1/contacts/'.Str::uuid().'/link', $body, ['body_sha256' => null])
            ->assertStatus(401)->assertJsonPath('code', 'body_mismatch');

        // A portal token on a server endpoint.
        $this->call('GET', '/api/platform/v1/profile', [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => 'Bearer '.$this->portalToken('acc_x'), 'Accept' => 'application/json',
        ]))->assertStatus(401)->assertJsonPath('code', 'invalid_token');

        // A server token for another tenant.
        $this->platformCall('GET', '/api/platform/v1/profile', null, ['tenant' => 'elsewhere'])
            ->assertStatus(401)->assertJsonPath('code', 'wrong_tenant');
    }

    public function test_with_the_platform_switched_off_its_endpoints_do_not_exist(): void
    {
        [, , $account] = $this->client();
        config(['platform.enabled' => false]);

        $this->portal('GET', '/me', $account)->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->platformCall('GET', '/api/platform/v1/profile')->assertNotFound();
    }
}
