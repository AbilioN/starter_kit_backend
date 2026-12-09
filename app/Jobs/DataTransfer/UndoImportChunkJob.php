<?php

namespace App\Jobs\DataTransfer;

use App\Application\UseCases\DataTransfer\ImportFailures;
use App\Application\UseCases\DataTransfer\UndoImportChunkUseCase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Removes one chunk of what an import created, then the next. */
class UndoImportChunkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsDataTransferStep;

    public function __construct(
        public ?string $tenantId,
        public string $importId,
        public string $runToken,
        public int $afterLine,
        public ?string $impersonatedBy = null,
    ) {
        $this->useDataTransferQueue();
    }

    public function handle(UndoImportChunkUseCase $undo): void
    {
        $next = $undo->execute($this->importId, $this->runToken, $this->afterLine, $this->impersonatedBy);

        if ($next !== null) {
            self::dispatch($this->tenantId, $this->importId, $this->runToken, $next, $this->impersonatedBy);
        }
    }

    public function failed(?Throwable $e): void
    {
        ImportFailures::markFailed($this->tenantId, $this->importId, $e, $this->runToken);
    }
}
