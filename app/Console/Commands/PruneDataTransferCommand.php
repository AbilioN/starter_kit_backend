<?php

namespace App\Console\Commands;

use App\Application\UseCases\DataTransfer\PruneDataTransferUseCase;
use App\Application\UseCases\Tenant\RunForEachTenantUseCase;
use DomainException;
use Illuminate\Console\Command;

class PruneDataTransferCommand extends Command
{
    protected $signature = 'data-transfer:prune
        {--tenant= : Only this tenant\'s subdomain (default: every tenant)}';

    protected $description = 'Delete expired export files and abandoned import files, and close import/export steps that died';

    public function handle(RunForEachTenantUseCase $runForEachTenant): int
    {
        try {
            $results = $runForEachTenant->execute(
                callback: fn () => app(PruneDataTransferUseCase::class)->execute(),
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
                    '[%s] exports expired: %d · imports expired: %d · stuck steps failed: %d',
                    $result['subdomain'], $r['exports_expired'], $r['imports_expired'], $r['stuck_failed'],
                ));
            } else {
                $failed++;
                $this->error("[{$result['subdomain']}] FAILED: {$result['error']}");
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
