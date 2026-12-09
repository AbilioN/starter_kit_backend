<?php

namespace App\Jobs\DataTransfer;

use App\Application\UseCases\DataTransfer\BuildExportChunkUseCase;
use App\Application\UseCases\DataTransfer\ExportFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One chunk of an export; the last one writes and encrypts the file.
 *
 * ShouldBeEncrypted, because the archive's password rides in this payload
 * and Redis is not a place a password may sit in the clear. It is never
 * written anywhere else: not on the export row, not in a log.
 */
class BuildExportChunkJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsDataTransferStep;

    public function __construct(
        public ?string $tenantId,
        public string $exportId,
        #[\SensitiveParameter] public string $password,
        public ?string $impersonatedBy = null,
    ) {
        $this->useDataTransferQueue();
    }

    public function handle(BuildExportChunkUseCase $build): void
    {
        if ($build->execute($this->exportId, $this->password, $this->impersonatedBy)) {
            self::dispatch($this->tenantId, $this->exportId, $this->password, $this->impersonatedBy);
        }
    }

    public function failed(?Throwable $e): void
    {
        ExportFailures::markFailed($this->tenantId, $this->exportId, $e);
    }
}
