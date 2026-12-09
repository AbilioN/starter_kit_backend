<?php

namespace App\Application\UseCases\DataTransfer;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\DataTransfer\CellParser;
use App\Application\DataTransfer\ImportTargets;
use App\Application\DataTransfer\TransferHostRegistry;
use App\Models\Admin;
use App\Models\DataImport;
use App\Models\DataImportLine;

/**
 * An import as the wizard and the history need it.
 *
 * `summary()` is what any importer may see in the history: who, what file,
 * how many, in which state. `detail()` adds the file's own contents — its
 * columns, a sample, the lines that failed — and is for the person who
 * uploaded it (and super admins); the history is shared, the spreadsheet
 * is not.
 */
class DescribeImportUseCase
{
    private const ERROR_PREVIEW = 50;

    public function __construct(
        private TransferHostRegistry $hosts,
        private ImportTargets $targets,
        private FieldViewerFactory $viewers,
    ) {}

    /** @return array<string, mixed> */
    public function summary(DataImport $import): array
    {
        return [
            'id' => $import->id,
            'host' => $import->host,
            'state' => $import->state,
            'original_name' => $import->original_name,
            'format' => $import->format,
            'total_rows' => $import->total_rows,
            'processed_rows' => $import->processed_rows,
            'valid_count' => $import->valid_count,
            'error_count' => $import->error_count,
            'created_count' => $import->created_count,
            'warnings' => $import->warnings ?? [],
            'undo_summary' => $import->undo_summary,
            'error_message' => $import->error_message,
            'created_by' => $import->createdBy ? ['id' => $import->createdBy->id, 'name' => $import->createdBy->name] : null,
            'undone_by' => $import->undoneBy ? ['id' => $import->undoneBy->id, 'name' => $import->undoneBy->name] : null,
            'via_support_session' => $import->impersonated_by !== null,
            'created_at' => $import->created_at?->toIso8601String(),
            'validated_at' => $import->validated_at?->toIso8601String(),
            'started_at' => $import->started_at?->toIso8601String(),
            'finished_at' => $import->finished_at?->toIso8601String(),
            'undone_at' => $import->undone_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(DataImport $import, Admin $viewer): array
    {
        $host = $this->hosts->require($import->host);
        $targets = $this->targets->forViewer($host, $this->viewers->forAdmin($viewer));
        $defaults = CellParser::forLocale(app()->getLocale());

        return [
            ...$this->summary($import),
            'columns' => $import->columns ?? [],
            'sample' => $import->sample ?? [],
            'targets' => $targets,
            'default_choices' => $host->defaultChoices(),
            'mapping' => $import->mapping ?? (object) $this->targets->suggest($import->columns ?? [], $targets),
            'mapping_is_suggestion' => $import->mapping === null,
            'options' => $import->options ?? [
                'date_order' => $defaults->dateOrder,
                'decimal' => $defaults->decimal,
                'defaults' => (object) [],
            ],
            'errors_preview' => $this->errors($import),
        ];
    }

    /** @return array<int, array{line: int, errors: array<int, string>}> */
    private function errors(DataImport $import): array
    {
        $run = in_array($import->state, [DataImport::VALIDATING, DataImport::VALIDATED], true) ? 'dry' : 'real';

        return DataImportLine::query()
            ->where('import_id', $import->id)->where('run', $run)->where('status', 'error')
            ->orderBy('line')->limit(self::ERROR_PREVIEW)
            ->get(['line', 'errors'])
            ->map(fn ($l) => ['line' => $l->line, 'errors' => $l->errors ?? []])
            ->all();
    }
}
