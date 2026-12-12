<?php

namespace App\Jobs;

use App\Application\UseCases\Platform\DeliverPlatformOutboxUseCase;
use App\Jobs\Middleware\EstablishTenantConnection;
use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends a tenant's due outbox rows to the platform, right after the change
 * that wrote them commits (root docs/29 §5.3). Queue `platform`, which must
 * stay listed in config/horizon.php.
 *
 * One try: the outbox keeps its own retry schedule per row, and a failed job
 * would only add noise to `failed_jobs` (which alerts at zero). Whatever this
 * misses, `platform:deliver-outbox` picks up within a minute.
 */
class DeliverPlatformOutbox implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Under the redis connection's `retry_after` (90 s). */
    public int $timeout = 80;

    public function __construct(public ?string $tenantId)
    {
        $this->onQueue((string) config('platform.queue', 'platform'));
    }

    public function middleware(): array
    {
        return [new EstablishTenantConnection($this->tenantId)];
    }

    public function handle(DeliverPlatformOutboxUseCase $deliver): void
    {
        $subdomain = $this->tenantId === null
            ? null
            : Tenant::on('landlord')->whereKey($this->tenantId)->value('subdomain');

        if ($subdomain === null) {
            return;
        }

        $deliver->execute((string) $subdomain, limit: 50, budgetSeconds: 50);
    }
}
