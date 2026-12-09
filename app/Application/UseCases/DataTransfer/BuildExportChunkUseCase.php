<?php

namespace App\Application\UseCases\DataTransfer;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\DataTransfer\DataTransferAudit;
use App\Application\DataTransfer\ExportColumns;
use App\Application\DataTransfer\TransferHostInterface;
use App\Application\DataTransfer\TransferHostRegistry;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Infrastructure\DataTransfer\DataTransferStorage;
use App\Infrastructure\DataTransfer\ExportFileWriter;
use App\Infrastructure\DataTransfer\JsonLinesFile;
use App\Models\Admin;
use App\Models\DataExport;

/**
 * Builds an export in chunks; the last one writes and encrypts the file.
 *
 * ## A snapshot, taken once
 *
 * The first chunk records the ids of every row to export, in order, and the
 * rest walk that list. An export is "the list as it was when I asked": a row
 * created meanwhile is not half-included, and a row deleted meanwhile is
 * skipped rather than exported from memory. It also keeps the walk correct
 * whatever the sort column holds, nulls included, which a keyset over the
 * column itself would not.
 *
 * ## Through the projector, row by row
 *
 * The id list is taken from a query already scoped to what this person may
 * read, and each chunk re-applies the same scope and asks `values()`, which
 * itself returns nothing for an unreadable row. Three checks for one rule is
 * deliberate: an export is the one read whose result leaves the product.
 */
class BuildExportChunkUseCase
{
    public function __construct(
        private TransferHostRegistry $hosts,
        private ExportColumns $exportColumns,
        private ProjectCustomFieldsUseCase $projector,
        private FieldViewerFactory $viewers,
        private DataTransferStorage $storage,
        private ExportFileWriter $writer,
        private DataTransferAudit $audit,
    ) {}

    /** @return bool whether another chunk is needed */
    public function execute(string $exportId, #[\SensitiveParameter] string $password, ?string $impersonatedBy = null): bool
    {
        $export = DataExport::find($exportId);

        if ($export === null || ! in_array($export->state, [DataExport::QUEUED, DataExport::BUILDING], true)) {
            return false;
        }

        $admin = Admin::query()->whereKey($export->created_by_admin_id)->where('is_active', true)->first();

        if ($admin === null) {
            $export->forceFill(['state' => DataExport::FAILED, 'error_message' => __('data-transfer.errors.importer_gone')])->save();

            return false;
        }

        $host = $this->hosts->require($export->host);
        $viewer = $this->viewers->forAdmin($admin);

        if ($export->state === DataExport::QUEUED) {
            $this->snapshot($export, $host, $admin, $viewer);
        }

        $cursor = $export->cursor;
        $chunk = max(1, (int) config('data_transfer.chunk_rows', 500));
        $ids = JsonLinesFile::slice($this->storage->absolute($cursor['ids']), (int) $cursor['offset'], $chunk);

        if ($ids !== []) {
            $this->appendRows($export, $host, $admin, $viewer, $ids);
        }

        $offset = (int) $cursor['offset'] + $chunk;

        if ($offset < (int) $cursor['total']) {
            $export->forceFill(['cursor' => [...$cursor, 'offset' => $offset]])->save();

            return true;
        }

        $this->finish($export, $host, $viewer, $admin, $password, $impersonatedBy);

        return false;
    }

    private function snapshot(DataExport $export, TransferHostInterface $host, Admin $admin, $viewer): void
    {
        $query = $host->exportQuery($export->filters ?? [], $admin);
        $this->projector->scopeReadable($host->key(), $query, $viewer);

        $table = $query->getModel()->getTable();
        $ids = $query->reorder()
            ->orderBy("{$table}.{$host->exportSortColumn()}")
            ->orderBy("{$table}.id")
            ->pluck("{$table}.id");

        $idsPath = $this->storage->newPath('exports', 'ids.jsonl');
        $rowsPath = $this->storage->newPath('exports', 'rows.jsonl');

        JsonLinesFile::write($this->storage->ensureDirectoryFor($idsPath), $ids->map(fn ($id) => (string) $id));
        JsonLinesFile::append($this->storage->ensureDirectoryFor($rowsPath), []);

        $export->forceFill([
            'state' => DataExport::BUILDING,
            'working_path' => $rowsPath,
            'cursor' => ['ids' => $idsPath, 'offset' => 0, 'total' => $ids->count()],
            'row_count' => 0,
        ])->save();
    }

    /** @param array<int, string> $ids */
    private function appendRows(DataExport $export, TransferHostInterface $host, Admin $admin, $viewer, array $ids): void
    {
        $query = $host->exportQuery($export->filters ?? [], $admin);
        $this->projector->scopeReadable($host->key(), $query, $viewer);
        $table = $query->getModel()->getTable();

        $records = $query->whereIn("{$table}.id", $ids)->get()->keyBy(fn ($r) => (string) $r->getKey());

        $columns = $export->columns;
        $types = $this->customTypes($host, $viewer);
        $native = array_flip($host->exportColumns());
        $locale = app()->getLocale();
        $rows = [];

        foreach ($ids as $id) {
            $record = $records->get($id);

            // Deleted since the snapshot, or no longer readable by this
            // person: either way, not exported.
            if ($record === null || ! $this->projector->readable($host->key(), $record, $viewer)) {
                continue;
            }

            $custom = [];

            foreach ($this->projector->values($host->key(), $record, $viewer) as $value) {
                $custom[$value['key']] = in_array($types[$value['key']] ?? null, ['integer', 'decimal'], true)
                    // Numbers stay numbers, so the spreadsheet can sum them.
                    ? ($value['value'] === null ? null : $value['value'] + 0)
                    : ($value['text'] === '' ? null : $value['text']);
            }

            $row = [];

            foreach ($columns as $column) {
                // Only the host's own columns are read off the model. Anything
                // else is a tenant field and comes from the projector or not
                // at all — so a field hidden from this person AFTER they asked
                // for it exports as blank, never as the raw `cf_*` attribute.
                $row[] = isset($native[$column])
                    ? $host->exportValue($record, $column, $locale)
                    : ($custom[$column] ?? null);
            }

            $rows[] = $row;
        }

        JsonLinesFile::append($this->storage->absolute($export->working_path), $rows);

        $export->forceFill(['row_count' => (int) $export->row_count + count($rows)])->save();
    }

    private function finish(DataExport $export, TransferHostInterface $host, $viewer, Admin $admin, string $password, ?string $impersonatedBy): void
    {
        $labels = [];

        foreach ($this->exportColumns->forViewer($host, $viewer) as $column) {
            $labels[$column['key']] = $column['label'];
        }

        $header = array_map(fn ($key) => $labels[$key] ?? $key, $export->columns);

        $base = pathinfo($export->file_name, PATHINFO_FILENAME);
        $sheetPath = $this->storage->newPath('exports', $export->format);
        $zipPath = $this->storage->newPath('exports', 'zip');

        $sheetAbsolute = $this->storage->ensureDirectoryFor($sheetPath);
        $zipAbsolute = $this->storage->ensureDirectoryFor($zipPath);

        try {
            $this->writer->write($sheetAbsolute, $export->format, $header, JsonLinesFile::each($this->storage->absolute($export->working_path)));
            $this->writer->encrypt($sheetAbsolute, "{$base}.{$export->format}", $zipAbsolute, $password);
        } finally {
            // The unencrypted copies never outlive this method, success or not.
            $this->storage->delete($sheetPath);
            $this->storage->delete($export->working_path);
            $this->storage->delete($export->cursor['ids'] ?? null);
        }

        $export->forceFill([
            'state' => DataExport::READY,
            'file_path' => $zipPath,
            'working_path' => null,
            'cursor' => null,
            'size_bytes' => filesize($zipAbsolute),
            'sha256' => hash_file('sha256', $zipAbsolute),
            'expires_at' => now()->addHours((int) config('data_transfer.export.ttl_hours', 24)),
        ])->save();

        $this->audit->exportCreated($export, $admin, $impersonatedBy);
    }

    /** @return array<string, string> custom column => field type */
    private function customTypes(TransferHostInterface $host, $viewer): array
    {
        $types = [];

        foreach ($this->exportColumns->forViewer($host, $viewer) as $column) {
            if ($column['custom']) {
                $types[$column['key']] = (string) $column['type'];
            }
        }

        return $types;
    }
}
