<?php

namespace App\Jobs\DataTransfer;

use App\Application\UseCases\DataTransfer\ImportFailures;
use App\Application\UseCases\DataTransfer\ProcessImportChunkUseCase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One chunk of a dry run or of an import, then the next.
 *
 * `$mode` is 'dry' or 'real'. Both run the same evaluation; only 'real'
 * writes, which is what makes the dry run's verdict the import's.
 */
class ProcessImportChunkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsDataTransferStep;

    public function __construct(
        public ?string $tenantId,
        public string $importId,
        public string $runToken,
        public string $mode,
        public int $from,
        public ?string $impersonatedBy = null,
    ) {
        $this->useDataTransferQueue();
    }

    public function handle(ProcessImportChunkUseCase $process): void
    {
        $next = $process->execute($this->importId, $this->runToken, $this->mode, $this->from, $this->impersonatedBy);

        if ($next !== null) {
            self::dispatch($this->tenantId, $this->importId, $this->runToken, $this->mode, $next, $this->impersonatedBy);
        }
    }

    public function failed(?Throwable $e): void
    {
        ImportFailures::markFailed($this->tenantId, $this->importId, $e, $this->runToken);
    }
}
