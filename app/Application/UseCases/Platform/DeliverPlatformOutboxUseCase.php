<?php

namespace App\Application\UseCases\Platform;

use App\Domain\Services\PlatformSignerInterface;
use App\Models\PlatformOutboxEvent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Posts this tenant's due outbox rows to the platform (root docs/29 §5.3).
 *
 * - Each row goes out as `{ id, type, tenant, occurred_at, data }`, with a
 *   server token whose `body_sha256` covers those exact bytes.
 * - **2xx** ends the row (`sent_at`). **A 4xx other than 408/429** ends it
 *   too: the platform refused it and resending the same bytes cannot change
 *   that; the refusal is kept in `last_error` and logged.
 * - **Anything else** (5xx, 408, 429, no answer) is tried again after 1 min,
 *   5 min, 30 min, 2 h, then every 6 h.
 * - A row is CLAIMED before it is sent — one conditional UPDATE pushing its
 *   next attempt two minutes out — so the queued job and the scheduled sweep
 *   never send the same row at the same moment. (Were they to, the platform
 *   deduplicates by id; the claim just avoids the waste.)
 */
class DeliverPlatformOutboxUseCase
{
    /** Waits after the 1st, 2nd, … failed attempt; the last one repeats. */
    public const BACKOFF_SECONDS = [60, 300, 1800, 7200, 21600];

    private const CLAIM_SECONDS = 120;

    public function __construct(private PlatformSignerInterface $signer) {}

    /**
     * @param  int|null  $budgetSeconds  stop taking new rows after this long (a job must end inside its timeout)
     * @return array{sent: int, refused: int, failed: int}
     */
    public function execute(string $tenant, int $limit = 100, ?int $budgetSeconds = null): array
    {
        $result = ['sent' => 0, 'refused' => 0, 'failed' => 0];

        if (! config('platform.enabled')) {
            return $result;
        }

        $started = microtime(true);
        $ids = PlatformOutboxEvent::query()->due()->orderBy('created_at')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            if ($budgetSeconds !== null && microtime(true) - $started > $budgetSeconds) {
                break;
            }

            $event = $this->claim((string) $id);

            if ($event !== null) {
                $result[$this->deliver($event, $tenant)]++;
            }
        }

        return $result;
    }

    /** The exact bytes posted for a row. */
    public static function body(PlatformOutboxEvent $event, string $tenant): string
    {
        return json_encode([
            'id' => (string) $event->id,
            'type' => $event->type,
            'tenant' => $tenant,
            'occurred_at' => $event->created_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'data' => (object) ($event->payload ?? []),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function claim(string $id): ?PlatformOutboxEvent
    {
        // A single-row conditional update on an unaudited table: the
        // "never bulk-update audited models" rule does not apply here.
        $claimed = PlatformOutboxEvent::query()
            ->whereKey($id)
            ->due()
            ->update(['next_attempt_at' => now()->addSeconds(self::CLAIM_SECONDS)]);

        return $claimed === 1 ? PlatformOutboxEvent::query()->find($id) : null;
    }

    /** @return 'sent'|'refused'|'failed' */
    private function deliver(PlatformOutboxEvent $event, string $tenant): string
    {
        try {
            $body = self::body($event, $tenant);

            $response = Http::withToken($this->signer->serverToken($tenant, $body))
                ->withBody($body, 'application/json')
                ->acceptJson()
                ->timeout((int) config('platform.http_timeout_seconds', 10))
                ->post((string) config('platform.webhook_url'));
        } catch (Throwable $e) {
            return $this->retry($event, $e->getMessage());
        }

        $status = $response->status();

        if ($response->successful()) {
            $event->update([
                'sent_at' => now(),
                'attempts' => $event->attempts + 1,
                'next_attempt_at' => null,
                'last_error' => null,
            ]);

            return 'sent';
        }

        $error = "HTTP {$status}: ".mb_substr(trim($response->body()), 0, 500);

        if ($status >= 400 && $status < 500 && ! in_array($status, [408, 429], true)) {
            $event->update([
                'sent_at' => now(),
                'attempts' => $event->attempts + 1,
                'next_attempt_at' => null,
                'last_error' => $error,
            ]);

            Log::warning('The platform refused an outbox event', [
                'event_id' => (string) $event->id,
                'type' => $event->type,
                'status' => $status,
            ]);

            return 'refused';
        }

        return $this->retry($event, $error);
    }

    /** @return 'failed' */
    private function retry(PlatformOutboxEvent $event, string $error): string
    {
        $attempts = $event->attempts + 1;
        $wait = self::BACKOFF_SECONDS[min($attempts, count(self::BACKOFF_SECONDS)) - 1];

        $event->update([
            'attempts' => $attempts,
            'next_attempt_at' => now()->addSeconds($wait),
            'last_error' => mb_substr($error, 0, 1000),
        ]);

        return 'failed';
    }
}
