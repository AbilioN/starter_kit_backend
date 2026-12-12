<?php

namespace App\Application\Platform;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The first answer to an Idempotency-Key, replayed for 24 hours
 * (root docs/29 §5.2; docs/27 §5.1 "every write is idempotent").
 *
 * The answer is stored in the SAME transaction as the work, so a crash
 * between the two can neither keep the work and lose the answer nor the
 * reverse. A lock keyed on the request serialises two copies of it arriving
 * at once: the second waits, then reads the first one's answer.
 */
class PlatformIdempotency
{
    /**
     * @param  string  $scope  what the key is for, and for whom (an endpoint and an account)
     * @param  callable(): array{0: array<string, mixed>, 1: int}  $work
     * @return array{0: array<string, mixed>, 1: int} the body and status to answer with
     */
    public function remember(string $scope, string $key, callable $work): array
    {
        $id = hash('sha256', $scope.'|'.$key);
        $database = (string) DB::connection()->getDatabaseName();

        return Cache::lock("platform:idempotency:{$database}:{$id}", 30)->block(15, function () use ($id, $work) {
            $stored = DB::table('platform_idempotency')->where('key', $id)->first();

            if ($stored !== null && $this->fresh($stored->created_at)) {
                return [json_decode((string) $stored->response, true) ?? [], (int) $stored->status];
            }

            return DB::transaction(function () use ($id, $work, $stored) {
                [$body, $status] = $work();

                if ($stored !== null) {
                    DB::table('platform_idempotency')->where('key', $id)->delete();
                }

                DB::table('platform_idempotency')->insert([
                    'key' => $id,
                    'response' => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'status' => $status,
                    'created_at' => now(),
                ]);

                return [$body, $status];
            });
        });
    }

    /** Answers older than the window are forgotten (`platform:deliver-outbox` sweeps them). */
    public function prune(): int
    {
        return DB::table('platform_idempotency')
            ->where('created_at', '<', now()->subHours((int) config('platform.idempotency_hours', 24)))
            ->delete();
    }

    private function fresh(mixed $createdAt): bool
    {
        return $createdAt !== null
            && now()->subHours((int) config('platform.idempotency_hours', 24))->lessThan($createdAt);
    }
}
