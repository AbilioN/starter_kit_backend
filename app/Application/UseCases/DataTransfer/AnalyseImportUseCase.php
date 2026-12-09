<?php

namespace App\Application\UseCases\DataTransfer;

use App\Infrastructure\DataTransfer\DataTransferStorage;
use App\Infrastructure\DataTransfer\JsonLinesFile;
use App\Infrastructure\DataTransfer\SpreadsheetReader;
use App\Models\DataImport;
use Illuminate\Support\Facades\Log;
use OpenSpout\Common\Exception\OpenSpoutException;

/**
 * Reads the spreadsheet once: the header, a five-row sample for the mapping
 * screen, and a working copy every later chunk reads by position.
 *
 * The first non-empty row is the header. Blank header cells are named by
 * their position, so a column is never unmappable just because nobody gave
 * it a title.
 */
class AnalyseImportUseCase
{
    private const SAMPLE_ROWS = 5;

    public function __construct(
        private DataTransferStorage $storage,
        private SpreadsheetReader $reader,
    ) {}

    public function execute(string $importId): void
    {
        $import = DataImport::find($importId);

        if ($import === null || $import->state !== DataImport::ANALYSING || $import->source_path === null) {
            return;
        }

        $maxRows = (int) config('data_transfer.import.max_rows');
        $maxColumns = (int) config('data_transfer.import.max_columns');

        $workingPath = $this->storage->newPath('imports', 'jsonl');
        $absolute = $this->storage->ensureDirectoryFor($workingPath);

        $header = null;
        $sample = [];
        $width = 0;
        $tooMany = false;

        $rows = (function () use ($import, &$header, &$sample, &$width, &$tooMany, $maxRows) {
            $count = 0;

            foreach ($this->reader->rows($this->storage->absolute($import->source_path), $import->format) as [$line, $cells]) {
                if ($header === null) {
                    $header = $cells;

                    continue;
                }

                if (++$count > $maxRows) {
                    $tooMany = true;

                    return;
                }

                $width = max($width, count($cells));

                if (count($sample) < self::SAMPLE_ROWS) {
                    $sample[] = ['line' => $line, 'cells' => $cells];
                }

                yield [$line, $cells];
            }
        })();

        try {
            $total = JsonLinesFile::write($absolute, $rows);
        } catch (OpenSpoutException|\ValueError|\JsonException $e) {
            Log::warning('Import file could not be read', ['import_id' => $import->id, 'error' => $e->getMessage()]);
            $this->fail($import, $workingPath, __('data-transfer.errors.unreadable_file'));

            return;
        }

        if ($tooMany) {
            $this->fail($import, $workingPath, __('data-transfer.errors.too_many_rows', ['max' => $maxRows]));

            return;
        }

        if ($header === null || $total === 0) {
            $this->fail($import, $workingPath, __('data-transfer.errors.empty_file'));

            return;
        }

        $width = max($width, count($header));

        if ($width > $maxColumns) {
            $this->fail($import, $workingPath, __('data-transfer.errors.too_many_columns', ['max' => $maxColumns]));

            return;
        }

        $columns = [];

        for ($i = 0; $i < $width; $i++) {
            $name = isset($header[$i]) ? trim((string) $header[$i]) : '';
            $columns[] = $name !== '' ? mb_substr($name, 0, 120) : __('data-transfer.column_n', ['n' => $i + 1]);
        }

        // The upload itself is no longer needed: every later step reads the
        // working copy. One copy of a customer list on disk, not two.
        $this->storage->delete($import->source_path);

        $import->forceFill([
            'state' => DataImport::MAPPING,
            'source_path' => null,
            'working_path' => $workingPath,
            'total_rows' => $total,
            'columns' => $columns,
            'sample' => $sample,
        ])->save();
    }

    private function fail(DataImport $import, string $workingPath, string $message): void
    {
        $this->storage->delete($workingPath);
        $this->storage->delete($import->source_path);

        $import->forceFill([
            'state' => DataImport::FAILED,
            'source_path' => null,
            'error_message' => $message,
        ])->save();
    }
}
