<?php

namespace App\Application\UseCases\DataTransfer;

use App\Application\DataTransfer\ActAsAdmin;
use App\Application\DataTransfer\DataTransferAudit;
use App\Application\DataTransfer\TransferHostRegistry;
use App\Models\Admin;
use App\Models\DataImport;
use App\Models\DataImportLine;

/**
 * Removes one chunk of what an import created.
 *
 * Driven by the lines table, which knows exactly which record came from
 * which line — undo never searches for "records that look imported". Each
 * line ends `removed`, `kept` (somebody worked on the record since the
 * import, so it stays) or `gone` (already deleted by someone else), and the
 * summary is counted from those, so a retried chunk changes nothing.
 */
class UndoImportChunkUseCase
{
    public function __construct(
        private TransferHostRegistry $hosts,
        private DataTransferAudit $audit,
    ) {}

    /** @return int|null the last line handled, or null when the undo is done */
    public function execute(string $importId, string $token, int $afterLine, ?string $impersonatedBy = null): ?int
    {
        $import = DataImport::find($importId);

        if ($import === null || $import->state !== DataImport::UNDOING || $import->run_token !== $token) {
            return null;
        }

        $admin = Admin::query()->whereKey($import->undone_by_admin_id)->where('is_active', true)->first();

        if ($admin === null) {
            $import->forceFill(['state' => DataImport::FAILED, 'error_message' => __('data-transfer.errors.importer_gone')])->save();

            return null;
        }

        $lines = DataImportLine::query()
            ->where('import_id', $import->id)->where('run', 'real')->where('status', 'created')
            ->where('line', '>', $afterLine)
            ->orderBy('line')
            ->limit(max(1, (int) config('data_transfer.chunk_rows', 500)))
            ->get(['id', 'line', 'record_id']);

        if ($lines->isEmpty()) {
            $this->finish($import, $admin, $token, $impersonatedBy);

            return null;
        }

        $host = $this->hosts->require($import->host);

        // Touched AFTER this moment means somebody's work, and is kept.
        $importedAt = $import->finished_at ?? $import->started_at ?? $import->created_at;

        $outcome = ActAsAdmin::run($admin, $impersonatedBy, fn () => $host->undo(
            $lines->pluck('record_id')->map(fn ($id) => (string) $id)->all(),
            $importedAt,
        ));

        foreach (['removed', 'kept', 'gone'] as $status) {
            $ids = $lines->filter(fn ($l) => ($outcome[(string) $l->record_id] ?? 'gone') === $status)->pluck('id');

            if ($ids->isNotEmpty()) {
                DataImportLine::query()->whereIn('id', $ids)->update(['status' => $status]);
            }
        }

        $import->touch();

        return (int) $lines->last()->line;
    }

    private function finish(DataImport $import, Admin $admin, string $token, ?string $impersonatedBy): void
    {
        $counts = DataImportLine::query()
            ->where('import_id', $import->id)->where('run', 'real')
            ->whereIn('status', ['removed', 'kept', 'gone'])
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')
            ->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();

        $summary = [
            'removed' => $counts['removed'] ?? 0,
            'kept' => $counts['kept'] ?? 0,
            'gone' => $counts['gone'] ?? 0,
        ];

        $moved = DataImport::query()->whereKey($import->id)->where('run_token', $token)->update([
            'state' => DataImport::UNDONE,
            'undo_summary' => json_encode($summary),
            'undone_at' => now(),
            'updated_at' => now(),
        ]);

        if ($moved > 0) {
            $this->audit->importUndone($import->refresh(), $admin, $impersonatedBy);
        }
    }
}
