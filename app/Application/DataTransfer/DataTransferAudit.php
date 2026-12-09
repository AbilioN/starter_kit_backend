<?php

namespace App\Application\DataTransfer;

use App\Application\UseCases\Audit\LogAuditUseCase;
use App\Models\Admin;
use App\Models\DataExport;
use App\Models\DataImport;

/**
 * The audit entries an import and an export write about themselves.
 *
 * One entry per act, not per row: the rows an import creates are audited by
 * their own models where they are audited at all (users are; the agenda
 * keeps its status history). These entries say what the act WAS — which
 * file, how many records, who, and whether an operator did it.
 *
 * Every export is written down as a data-loss event, with the columns, the
 * filters, the row count and the archive's SHA-256, and every download
 * again. "Treat every export as a data-loss event and log it" is the
 * requirement; the hash is what lets someone holding a leaked file prove
 * where it came from.
 */
class DataTransferAudit
{
    public function __construct(private LogAuditUseCase $log) {}

    public function importCompleted(DataImport $import, Admin $admin, ?string $impersonatedBy): void
    {
        $this->write($admin, 'import.completed', DataImport::class, $import->id, [
            'host' => $import->host,
            'file' => $import->original_name,
            'created' => $import->created_count,
            'errors' => $import->error_count,
        ], "Imported {$import->created_count} {$import->host} from '{$import->original_name}'", ['data-transfer', 'import'], $impersonatedBy);
    }

    public function importUndone(DataImport $import, Admin $admin, ?string $impersonatedBy): void
    {
        $summary = $import->undo_summary ?? [];

        $this->write($admin, 'import.undone', DataImport::class, $import->id, [
            'host' => $import->host,
            'file' => $import->original_name,
            ...$summary,
        ], "Undid the import of '{$import->original_name}': ".($summary['removed'] ?? 0).' removed, '.($summary['kept'] ?? 0).' kept', ['data-transfer', 'import', 'security'], $impersonatedBy);
    }

    public function exportCreated(DataExport $export, Admin $admin, ?string $impersonatedBy): void
    {
        $this->write($admin, 'export.created', DataExport::class, $export->id, [
            'host' => $export->host,
            'format' => $export->format,
            'columns' => $export->columns,
            'filters' => $export->filters,
            'rows' => $export->row_count,
            'withheld' => $export->withheld_count,
            'sha256' => $export->sha256,
        ], "Exported {$export->row_count} {$export->host} to '{$export->file_name}'", ['data-transfer', 'export', 'security'], $impersonatedBy);
    }

    public function exportDownloaded(DataExport $export, Admin $admin, ?string $impersonatedBy): void
    {
        $this->write($admin, 'export.downloaded', DataExport::class, $export->id, [
            'host' => $export->host,
            'file' => $export->file_name,
            'sha256' => $export->sha256,
            'download' => $export->download_count,
        ], "Downloaded the export '{$export->file_name}'", ['data-transfer', 'export', 'security'], $impersonatedBy);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<int, string>  $tags
     */
    private function write(Admin $admin, string $action, string $modelType, string $modelId, array $values, string $description, array $tags, ?string $impersonatedBy): void
    {
        $this->log->execute(
            userId: (string) $admin->id,
            userType: 'Admin',
            action: $action,
            modelType: $modelType,
            modelId: $modelId,
            newValues: $values,
            description: $impersonatedBy !== null ? $description.' (via platform support session)' : $description,
            tags: $impersonatedBy !== null ? [...$tags, 'impersonation'] : $tags,
            metadata: $impersonatedBy !== null ? ['impersonated_by' => $impersonatedBy] : null,
        );
    }
}
