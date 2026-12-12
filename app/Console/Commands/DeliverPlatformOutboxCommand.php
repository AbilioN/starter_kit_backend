<?php

namespace App\Console\Commands;

use App\Application\Platform\PlatformIdempotency;
use App\Application\UseCases\Platform\DeliverPlatformOutboxUseCase;
use App\Application\UseCases\Tenant\RunForEachTenantUseCase;
use DomainException;
use Illuminate\Console\Command;

/**
 * The outbox's safety net (root docs/29 §5.3): every minute, every tenant's
 * due rows are sent — whatever the queue missed, and every retry whose time
 * has come. Also forgets Idempotency-Key answers past their 24 hours.
 */
class DeliverPlatformOutboxCommand extends Command
{
    protected $signature = 'platform:deliver-outbox
        {--tenant= : Only this tenant\'s subdomain (default: every tenant)}';

    protected $description = 'Send due outbox events to the customer platform, in every tenant';

    public function handle(RunForEachTenantUseCase $runForEachTenant): int
    {
        try {
            $results = $runForEachTenant->execute(
                callback: fn ($tenant) => [
                    ...app(DeliverPlatformOutboxUseCase::class)->execute($tenant->subdomain, limit: 200, budgetSeconds: 30),
                    'pruned' => app(PlatformIdempotency::class)->prune(),
                ],
                subdomain: $this->option('tenant'),
            );
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($results as $result) {
            if ($result['status'] === 'ok') {
                $r = $result['result'];
                $this->line(sprintf(
                    '[%s] sent: %d · refused: %d · retrying: %d · idempotency keys forgotten: %d',
                    $result['subdomain'], $r['sent'], $r['refused'], $r['failed'], $r['pruned'],
                ));
            } else {
                $failed++;
                $this->error("[{$result['subdomain']}] FAILED: {$result['error']}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
