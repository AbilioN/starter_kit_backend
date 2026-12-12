<?php

namespace Tests\Feature\Portal;

use App\Application\Platform\PlatformOutbox;
use App\Application\UseCases\Platform\DeliverPlatformOutboxUseCase;
use App\Jobs\DeliverPlatformOutbox;
use App\Models\PlatformOutboxEvent;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Delivering the outbox to the platform (root docs/29 §5.3): signed so the
 * platform can verify the exact bytes, retried on a schedule, ended on a
 * refusal, queued on `platform` the moment the change commits.
 */
class OutboxDeliveryTest extends PortalTestCase
{
    private function record(string $type = 'relationship.became_client', array $data = ['platform_account_id' => 'acc_a', 'contact_ref' => 'c1']): PlatformOutboxEvent
    {
        Queue::fake();

        return app(PlatformOutbox::class)->record($type, $data);
    }

    private function deliver(): array
    {
        return app(DeliverPlatformOutboxUseCase::class)->execute('crm');
    }

    public function test_an_event_is_posted_with_a_server_token_covering_its_exact_body(): void
    {
        $event = $this->record();

        $this->assertSame(['sent' => 1, 'refused' => 0, 'failed' => 0], $this->deliver());

        $jwks = $this->getJson('/api/platform/jwks.json')->json();
        $sent = Http::recorded(fn (HttpRequest $r) => $r->url() === self::WEBHOOK_URL);
        $this->assertCount(1, $sent);
        [$request] = $sent[0];

        // assertEquals: MySQL's JSON column does not keep the payload's key order.
        $body = json_decode($request->body(), true);
        $this->assertEquals([
            'id' => (string) $event->id,
            'type' => 'relationship.became_client',
            'tenant' => 'crm',
            'occurred_at' => $event->created_at->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'data' => ['platform_account_id' => 'acc_a', 'contact_ref' => 'c1'],
        ], $body);

        $token = substr($request->header('Authorization')[0], strlen('Bearer '));
        $claims = (array) JWT::decode($token, JWK::parseKeySet($jwks));
        $this->assertSame(['crm', 'platform', 'server', 'crm'], [$claims['iss'], $claims['aud'], $claims['typ'], $claims['tenant']]);
        $this->assertSame(hash('sha256', $request->body()), $claims['body_sha256']);
        $this->assertNotEmpty($claims['jti']);

        $event->refresh();
        $this->assertNotNull($event->sent_at);
        $this->assertSame(1, $event->attempts);
        $this->assertNull($event->last_error);

        // Done is done.
        $this->assertSame(['sent' => 0, 'refused' => 0, 'failed' => 0], $this->deliver());
    }

    public function test_failures_are_retried_after_1_5_30_120_minutes_then_every_6_hours(): void
    {
        $this->freezeSecond();
        $event = $this->record();
        $this->webhookAnswer = 503;

        $waits = [];

        for ($i = 0; $i < 7; $i++) {
            $this->assertSame(['sent' => 0, 'refused' => 0, 'failed' => 1], $this->deliver());
            $event->refresh();
            $waits[] = (int) round(now()->diffInSeconds($event->next_attempt_at));
            $this->assertNull($event->sent_at);

            // Not due before its time.
            $this->assertSame(['sent' => 0, 'refused' => 0, 'failed' => 0], $this->deliver());
            $this->travelTo($event->next_attempt_at);
        }

        $this->assertSame([60, 300, 1800, 7200, 21600, 21600, 21600], $waits);
        $this->assertSame(7, $event->attempts);
        $this->assertStringContainsString('HTTP 503', $event->last_error);

        // 408 and 429 are "later", like a 5xx; a connection failure too.
        $this->webhookAnswer = 429;
        $this->assertSame(['sent' => 0, 'refused' => 0, 'failed' => 1], $this->deliver());
        $this->travelTo($event->refresh()->next_attempt_at);
        $this->webhookAnswer = fn () => throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
        $this->assertSame(['sent' => 0, 'refused' => 0, 'failed' => 1], $this->deliver());
        $this->assertStringContainsString('Connection refused', $event->refresh()->last_error);

        $this->travelTo($event->next_attempt_at);
        $this->webhookAnswer = 200;
        $this->assertSame(['sent' => 1, 'refused' => 0, 'failed' => 0], $this->deliver());
    }

    public function test_a_refusal_ends_the_row_and_keeps_the_reason(): void
    {
        $event = $this->record();
        $this->webhookAnswer = fn () => Http::response(['message' => 'unknown type', 'code' => 'unknown_type'], 422);

        $this->assertSame(['sent' => 0, 'refused' => 1, 'failed' => 0], $this->deliver());

        $event->refresh();
        $this->assertNotNull($event->sent_at);
        $this->assertSame(1, $event->attempts);
        $this->assertStringContainsString('HTTP 422', $event->last_error);
        $this->assertStringContainsString('unknown_type', $event->last_error);

        $this->travel(7)->hours();
        $this->assertSame(['sent' => 0, 'refused' => 0, 'failed' => 0], $this->deliver());
    }

    public function test_with_the_platform_switched_off_rows_are_written_and_never_sent(): void
    {
        config(['platform.enabled' => false]);
        Queue::fake();

        $event = app(PlatformOutbox::class)->record('relationship.ended', ['platform_account_id' => 'acc_a', 'contact_ref' => 'c1']);

        Queue::assertNothingPushed();
        $this->artisan('platform:deliver-outbox', ['--tenant' => 'crm'])->assertSuccessful();
        Http::assertNothingSent();
        $this->assertNull($event->refresh()->sent_at);
        $this->assertSame(0, $event->attempts);
    }

    public function test_a_change_queues_its_delivery_on_the_platform_queue_and_the_scheduled_sweep_sends_what_is_due(): void
    {
        Queue::fake();
        [$contact] = $this->client('Ana');

        Queue::assertPushedOn('platform', DeliverPlatformOutbox::class);
        $this->assertContains('platform', config('horizon.defaults.supervisor-1.queue'));

        $this->artisan('platform:deliver-outbox', ['--tenant' => 'crm'])
            ->expectsOutputToContain('[crm] sent: 1')
            ->assertSuccessful();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::WEBHOOK_URL
            && $r['type'] === 'relationship.became_client'
            && $r['data']['contact_ref'] === (string) $contact->id);
    }

    public function test_the_queued_job_delivers_for_its_own_tenant(): void
    {
        $event = $this->record();

        $tenantId = (string) \App\Models\Tenant::query()->where('subdomain', 'crm')->value('id');

        (new DeliverPlatformOutbox($tenantId))->handle(app(DeliverPlatformOutboxUseCase::class));

        $this->assertNotNull($event->refresh()->sent_at);
    }
}
