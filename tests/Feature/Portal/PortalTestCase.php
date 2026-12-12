<?php

namespace Tests\Feature\Portal;

use App\Application\UseCases\Events\BookResourceUseCase;
use App\Application\UseCases\Plans\SavePlanDocumentUseCase;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\PlatformOutboxEvent;
use App\Models\Resource;
use App\Models\ResourceBooking;
use App\Models\SpaceLayout;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Plans\PlansTestCase;

/**
 * The customer platform as the CRM sees it (root docs/29): a fake platform
 * with its own RSA key pair, whose JWKS and webhook receiver are faked with
 * Http::fake, and helpers to sign the tokens it would send.
 *
 * Tenant `crm` (CrmTestCase), platform switched ON for these tests only.
 */
abstract class PortalTestCase extends PlansTestCase
{
    protected const JWKS_URL = 'http://platform.test/.well-known/jwks.json';

    protected const WEBHOOK_URL = 'http://platform.test/v1/crm/webhooks';

    /** @var array{private: string, jwk: array<string, string>, kid: string}|null */
    private static ?array $platformKey = null;

    /** @var array{private: string, jwk: array<string, string>, kid: string}|null */
    private static ?array $otherKey = null;

    /** What the fake platform's JWKS currently publishes. */
    protected array $publishedKeys = [];

    /** How the fake webhook receiver answers: a status, or a callable. */
    protected mixed $webhookAnswer = 200;

    protected int $jwksFetches = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $crmKey = storage_path('framework/testing/platform/crm-platform.pem');

        config([
            'platform.enabled' => true,
            'platform.platform_jwks_url' => self::JWKS_URL,
            'platform.webhook_url' => self::WEBHOOK_URL,
            'platform.key_path' => $crmKey,
            'platform.public_base_url' => 'https://{tenant}.crm.test',
        ]);

        if (! is_file($crmKey)) {
            File::ensureDirectoryExists(dirname($crmKey));
            app(\App\Domain\Services\PlatformSignerInterface::class)->ensureKey();
        }

        $this->publishedKeys = [self::platformKey()['jwk']];

        Http::fake(function (HttpRequest $request) {
            if ($request->url() === self::JWKS_URL) {
                $this->jwksFetches++;

                return Http::response(['keys' => $this->publishedKeys]);
            }

            if ($request->url() === self::WEBHOOK_URL) {
                $answer = $this->webhookAnswer;

                return is_callable($answer) ? $answer($request) : Http::response(['ok' => true], (int) $answer);
            }

            return Http::response('unexpected', 500);
        });
    }

    /** @return array{private: string, jwk: array<string, string>, kid: string} */
    protected static function platformKey(): array
    {
        return self::$platformKey ??= self::makeKey();
    }

    /** A second key, for rotations and for forgeries. */
    protected static function otherKey(): array
    {
        return self::$otherKey ??= self::makeKey();
    }

    /** @return array{private: string, jwk: array<string, string>, kid: string} */
    private static function makeKey(): array
    {
        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($resource, $private);
        $details = openssl_pkey_get_details($resource);
        $der = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', $details['key']));
        $kid = substr(hash('sha256', $der), 0, 16);

        return [
            'private' => $private,
            'kid' => $kid,
            'jwk' => [
                'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid,
                'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
                'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
            ],
        ];
    }

    /** @param array<string, mixed> $claims */
    protected function sign(array $claims, ?array $key = null): string
    {
        $key ??= self::platformKey();

        return JWT::encode($claims, $key['private'], 'RS256', $key['kid']);
    }

    /** A portal token for this account, as the platform issues it. */
    protected function portalToken(string $accountId, array $overrides = [], ?array $key = null): string
    {
        $now = now()->getTimestamp();

        return $this->sign(array_filter([
            'iss' => 'platform', 'aud' => 'crm', 'typ' => 'portal', 'sub' => $accountId,
            'tenant' => 'crm', 'jti' => (string) Str::uuid(), 'iat' => $now, 'exp' => $now + 900,
            ...$overrides,
        ], fn ($v) => $v !== null), $key);
    }

    /** A server token covering this exact body. */
    protected function serverToken(string $body, array $overrides = [], ?array $key = null): string
    {
        $now = now()->getTimestamp();

        return $this->sign(array_filter([
            'iss' => 'platform', 'aud' => 'crm', 'typ' => 'server', 'tenant' => 'crm',
            'jti' => (string) Str::uuid(), 'iat' => $now, 'exp' => $now + 300,
            'body_sha256' => $body === '' ? null : hash('sha256', $body),
            ...$overrides,
        ], fn ($v) => $v !== null), $key);
    }

    /**
     * A call from the platform's server: the body is sent byte for byte as
     * it was signed.
     *
     * @param  array<string, mixed>|null  $data
     * @param  array<string, string>  $headers
     */
    protected function platformCall(string $method, string $uri, ?array $data = null, array $tokenOverrides = [], array $headers = [], ?string $token = null): TestResponse
    {
        $body = $data === null ? '' : json_encode($data);
        $token ??= $this->serverToken($body, $tokenOverrides);

        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            ...$headers,
        ]), $body);
    }

    /** @param array<string, mixed> $data */
    protected function inquire(string $accountId, array $data = [], ?string $key = null): TestResponse
    {
        return $this->platformCall('POST', '/api/platform/v1/inquiries', [
            'name' => 'Ana Lima', 'email' => 'ana@example.com', 'message' => 'Do you have 12 June free?',
            ...$data,
        ], ['sub' => $accountId], ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    /**
     * A request from a portal client, with the platform's portal token.
     *
     * Sends an empty Accept-Language unless told otherwise: on the portal
     * the header is the language the person chose in the app and comes first
     * (root docs/31 §2.3), and Symfony's test requests otherwise carry
     * `en-us` on every call.
     */
    protected function portal(string $method, string $uri, string $accountId, array $data = [], array $tokenOverrides = [], ?string $language = null): TestResponse
    {
        return $this->json($method, '/api/portal/v1'.$uri, $data, [
            'Authorization' => 'Bearer '.$this->portalToken($accountId, $tokenOverrides),
            'Accept-Language' => $language ?? '',
        ]);
    }

    /**
     * A contact who is already a client: an account, a deal moved to a stage
     * that grants the portal, the match done.
     *
     * @return array{0: Contact, 1: Deal, 2: string}
     */
    protected function client(string $name = 'Ana Lima', ?string $locale = null): array
    {
        $account = 'acc_'.Str::random(24);
        $contact = $this->contact($name, null, ['email' => Str::slug($name).'@example.com', 'locale' => $locale]);
        $contact->platform_account_id = $account;
        $contact->save();

        $deal = $this->deal("Wedding {$name}", $contact, null, ['stage' => $this->grantingStage()]);

        return [$contact->refresh(), $deal, $account];
    }

    protected function grantingStage(): PipelineStage
    {
        $stage = $this->stage('Won');

        if (! $stage->grants_portal) {
            $stage->update(['grants_portal' => true]);
        }

        return $stage->refresh();
    }

    /** A space with a 2-table layout, the furniture the plan tests use. */
    protected function venue(bool $adaptable = false): array
    {
        $space = $this->space('Hall');
        $space->update(['customer_can_rearrange' => $adaptable]);
        $layout = $this->layoutOf($space, 'Banquet');
        app(SavePlanDocumentUseCase::class)->saveLayout($layout, 0, $this->doc([
            $this->table('t1', 500, 500, seats: 4),
            $this->table('t2', 900, 500, seats: 4),
        ]), null, null);

        return [$space->refresh(), $layout->refresh()];
    }

    protected function book(Resource $space, ?Deal $deal, string $date, ?SpaceLayout $layout = null, string $state = ResourceBooking::CONFIRMED, bool $sellsSeats = false): ResourceBooking
    {
        $start = Carbon::parse($date)->startOfDay();

        return app(BookResourceUseCase::class)->execute($space, $deal, $start, $start->copy()->addDay(), [
            'state' => $state,
            'layout' => $layout,
            'sells_seats' => $sellsSeats,
            'title' => $deal === null ? 'Gala' : null,
        ], null)->fresh(['resource', 'plan']);
    }

    /** @return array<int, PlatformOutboxEvent> */
    protected function outbox(string $type): array
    {
        return PlatformOutboxEvent::query()->where('type', $type)->orderBy('created_at')->get()->all();
    }

    protected function userOf(Contact $contact): ?User
    {
        $contact->refresh();

        return $contact->user_id === null ? null : User::find($contact->user_id);
    }
}
