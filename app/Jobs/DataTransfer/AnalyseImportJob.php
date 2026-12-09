<?php

namespace App\Jobs\DataTransfer;

use App\Application\UseCases\DataTransfer\AnalyseImportUseCase;
use App\Application\UseCases\DataTransfer\ImportFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Reads an uploaded spreadsheet once: its header, a sample, and a working copy. */
class AnalyseImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsDataTransferStep;

    public function __construct(public ?string $tenantId, public string $importId)
    {
        $this->useDataTransferQueue();
    }

    public function handle(AnalyseImportUseCase $analyse): void
    {
        $analyse->execute($this->importId);
    }

    public function failed(?Throwable $e): void
    {
        ImportFailures::markFailed($this->tenantId, $this->importId, $e);
    }
}
