<?php

namespace App\Console\Commands;

use App\Application\UseCases\Events\ChangeBookingStateUseCase;
use App\Application\UseCases\Tenant\RunForEachTenantUseCase;
use DomainException;
use Illuminate\Console\Command;

/**
 * Marks lapsed date holds as released in every tenant (root docs/28 §3.2).
 *
 * Tidying, not the rule. A hold already stops blocking the moment it expires
 * (ResourceBooking::scopeBlocking reads `hold_expires_at` on every query), so
 * a machine that was off when a hold lapsed never keeps a date taken; this
 * only makes the stored state say what is already true.
 */
class ExpireBookingHoldsCommand extends Command
{
    protected $signature = 'bookings:expire-holds
        {--tenant= : Only this tenant\'s subdomain (default: every tenant)}';

    protected $description = 'Mark lapsed date holds as released in every tenant database';

    public function handle(RunForEachTenantUseCase $runForEachTenant): int
    {
        try {
            $results = $runForEachTenant->execute(
                callback: fn () => app(ChangeBookingStateUseCase::class)->expireLapsedHolds(),
                subdomain: $this->option('tenant'),
            );
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($results as $result) {
            if ($result['status'] === 'ok') {
                $this->line("[{$result['subdomain']}] {$result['result']} hold(s) released");
            } else {
                $failed++;
                $this->error("[{$result['subdomain']}] FAILED: {$result['error']}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
