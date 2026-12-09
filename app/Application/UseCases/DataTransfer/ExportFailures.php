<?php

namespace App\Application\UseCases\DataTransfer;

use App\Infrastructure\DataTransfer\DataTransferStorage;
use App\Jobs\Middleware\EstablishTenantConnection;
use App\Models\DataExport;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Records that an export died, and removes whatever half-file it left. */
final class ExportFailures
{
    public static function markFailed(?string $tenantId, string $exportId, ?Throwable $e): void
    {
        (new EstablishTenantConnection($tenantId))->handle(null, function () use ($exportId, $e) {
            Log::error('Data export failed', ['export_id' => $exportId, 'exception' => $e]);

            $export = DataExport::query()->whereKey($exportId)
                ->whereIn('state', [DataExport::QUEUED, DataExport::BUILDING])
                ->first();

            if ($export === null) {
                return;
            }

            $storage = app(DataTransferStorage::class);
            $storage->delete($export->working_path);
            $storage->delete($export->file_path);

            $export->forceFill([
                'state' => DataExport::FAILED,
                'working_path' => null,
                'file_path' => null,
                'error_message' => __('data-transfer.errors.step_failed'),
            ])->save();
        });
    }
}
