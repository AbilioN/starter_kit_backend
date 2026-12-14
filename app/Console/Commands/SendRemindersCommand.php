<?php

namespace App\Console\Commands;

use App\Application\UseCases\Reminders\SendRemindersUseCase;
use App\Application\UseCases\Tenant\RunForEachTenantUseCase;
use App\Domain\Entities\Tenant;
use DomainException;
use Illuminate\Console\Command;

/**
 * Sends the reminders that are due, in every active tenant (root docs/33
 * §6). Scheduled hourly: a reminder that became due overnight goes out on
 * the first run inside the tenant's hours.
 *
 * A tenant that is not `active` is skipped: a suspended business sends its
 * customers nothing.
 */
class SendRemindersCommand extends Command
{
    protected $signature = 'reminders:send
        {--tenant= : Only this tenant\'s subdomain (default: every tenant)}
        {--dry-run : List what would go out, and send and write nothing}';

    protected $description = 'Send the due reminders to customers and staff in every active tenant';

    public function handle(RunForEachTenantUseCase $runForEachTenant): int
    {
        $dryRun = (bool) $this->option('dry-run');

        try {
            $results = $runForEachTenant->execute(
                callback: fn (Tenant $tenant) => $tenant->isActive()
                    ? app(SendRemindersUseCase::class)->execute($dryRun)
                    : null,
                subdomain: $this->option('tenant'),
            );
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($results as $result) {
            if ($result['status'] !== 'ok') {
                $failed++;
                $this->error("[{$result['subdomain']}] FAILED: {$result['error']}");

                continue;
            }

            $run = $result['result'];

            if ($run === null) {
                $this->line("[{$result['subdomain']}] skipped: the tenant is not active");
            } elseif ($run['outside_hours']) {
                $this->line("[{$result['subdomain']}] outside the hours: nothing sent");
            } else {
                $counts = array_filter($run['sent']);
                $summary = $counts === [] ? 'nothing due' : implode(', ', array_map(fn ($kind, $n) => "{$kind}: {$n}", array_keys($counts), $counts));
                $this->line("[{$result['subdomain']}] ".($dryRun ? 'would send ' : '').$summary);

                foreach ($run['planned'] as $item) {
                    $this->line("    {$item['kind']} {$item['subject_id']} ({$item['occurrence']})");
                }
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
