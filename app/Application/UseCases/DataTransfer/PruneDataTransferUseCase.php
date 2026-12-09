<?php

namespace App\Application\UseCases\DataTransfer;

use App\Infrastructure\DataTransfer\DataTransferStorage;
use App\Models\DataExport;
use App\Models\DataImport;

/**
 * Housekeeping for one tenant: expired files out, dead steps closed.
 *
 *  - An export past its expiry loses its file. The row stays: the history
 *    and the audit log still say it existed, which is the point.
 *  - An import nobody ran within a week loses its working copy.
 *  - A step whose row has not moved in half an hour is marked failed. Every
 *    chunk touches the row, so that silence means the chain died — and a
 *    failure must never be recorded as work in progress.
 *
 * @return array{exports_expired: int, imports_expired: int, stuck_failed: int}
 */
class PruneDataTransferUseCase
{
    public function __construct(private DataTransferStorage $storage) {}

    public function execute(): array
    {
        $result = ['exports_expired' => 0, 'imports_expired' => 0, 'stuck_failed' => 0];

        foreach (DataExport::query()->where('state', DataExport::READY)->where('expires_at', '<', now())->get() as $export) {
            $this->storage->delete($export->file_path);
            $export->forceFill(['state' => DataExport::EXPIRED, 'file_path' => null])->save();
            $result['exports_expired']++;
        }

        $abandoned = now()->subDays((int) config('data_transfer.import.abandoned_after_days', 7));

        foreach (DataImport::query()
            ->whereIn('state', [DataImport::MAPPING, DataImport::VALIDATED, DataImport::FAILED])
            ->where('updated_at', '<', $abandoned)
            ->where(fn ($q) => $q->whereNotNull('working_path')->orWhereNotNull('source_path'))
            ->get() as $import) {
            $this->storage->delete($import->working_path);
            $this->storage->delete($import->source_path);

            $import->forceFill([
                // A failed import keeps its state: if it failed half-way
                // through a real run, undo is still offered.
                'state' => $import->state === DataImport::FAILED ? DataImport::FAILED : DataImport::EXPIRED,
                'working_path' => null,
                'source_path' => null,
            ])->save();

            $result['imports_expired']++;
        }

        $stuck = now()->subMinutes((int) config('data_transfer.stuck_after_minutes', 30));

        $result['stuck_failed'] += DataImport::query()
            ->whereIn('state', DataImport::WORKING)
            ->where('updated_at', '<', $stuck)
            ->update(['state' => DataImport::FAILED, 'error_message' => __('data-transfer.errors.interrupted'), 'updated_at' => now()]);

        foreach (DataExport::query()->whereIn('state', [DataExport::QUEUED, DataExport::BUILDING])->where('updated_at', '<', $stuck)->get() as $export) {
            $this->storage->delete($export->working_path);
            $this->storage->delete($export->cursor['ids'] ?? null);
            $export->forceFill([
                'state' => DataExport::FAILED,
                'working_path' => null,
                'cursor' => null,
                'error_message' => __('data-transfer.errors.interrupted'),
            ])->save();
            $result['stuck_failed']++;
        }

        return $result;
    }
}
