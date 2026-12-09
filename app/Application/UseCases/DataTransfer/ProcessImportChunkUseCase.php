<?php

namespace App\Application\UseCases\DataTransfer;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\DataTransfer\ActAsAdmin;
use App\Application\DataTransfer\CellParser;
use App\Application\DataTransfer\DataTransferAudit;
use App\Application\DataTransfer\ImportContext;
use App\Application\DataTransfer\ImportRowEvaluator;
use App\Application\DataTransfer\ImportTargets;
use App\Application\DataTransfer\TransferHostInterface;
use App\Application\DataTransfer\TransferHostRegistry;
use App\Domain\Exceptions\PlanLimitExceededException;
use App\Infrastructure\DataTransfer\DataTransferStorage;
use App\Infrastructure\DataTransfer\JsonLinesFile;
use App\Models\Admin;
use App\Models\DataImport;
use App\Models\DataImportLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One chunk of a dry run ('dry') or an import ('real').
 *
 * ## The dry run IS the import, minus the write
 *
 * Both modes read the same lines, preload the same lookups and run the same
 * evaluation. Only then do they part: 'dry' records a verdict per line,
 * 'real' writes the valid ones. A dry run that passed a line the import then
 * refused would be worse than none, so there is nothing for them to
 * disagree with.
 *
 * ## Idempotent per line
 *
 * In 'real', each record and its `data_import_lines` row are written in one
 * transaction, and the line is skipped if a row for it already exists. A
 * chunk killed half-way and retried — the queue does exactly that — creates
 * nothing twice. In 'dry', verdicts are inserted with insertOrIgnore and
 * every count is taken from the lines table at the end, never accumulated.
 *
 * ## One person, all the way down
 *
 * Every line is judged as the person who started the import — their
 * writable fields, their requiredness, their plan cap — and written as
 * them, through ActAsAdmin, so the audit log and the status history name
 * them rather than nobody.
 */
class ProcessImportChunkUseCase
{
    public function __construct(
        private TransferHostRegistry $hosts,
        private ImportTargets $targets,
        private ImportRowEvaluator $evaluator,
        private FieldViewerFactory $viewers,
        private DataTransferStorage $storage,
        private DataTransferAudit $audit,
    ) {}

    /** @return int|null the next chunk's start, or null when this run is done */
    public function execute(string $importId, string $token, string $mode, int $from, ?string $impersonatedBy = null): ?int
    {
        $import = DataImport::find($importId);
        $expected = $mode === 'dry' ? DataImport::VALIDATING : DataImport::IMPORTING;

        // A newer run (or a cancelled one) owns this import now.
        if ($import === null || $import->state !== $expected || $import->run_token !== $token) {
            return null;
        }

        $admin = Admin::query()->whereKey($import->created_by_admin_id)->where('is_active', true)->first();

        if ($admin === null || $import->working_path === null) {
            $import->forceFill([
                'state' => DataImport::FAILED,
                'error_message' => __('data-transfer.errors.importer_gone'),
            ])->save();

            return null;
        }

        $chunk = max(1, (int) config('data_transfer.chunk_rows', 500));
        $rows = JsonLinesFile::slice($this->storage->absolute($import->working_path), $from, $chunk);

        ActAsAdmin::run($admin, $impersonatedBy, fn () => $this->processRows($import, $admin, $mode, $rows));

        $next = $from + $chunk;

        // `processed_rows` is SET, not incremented: a retried chunk must not
        // count its rows twice.
        DataImport::query()->whereKey($import->id)->where('run_token', $token)->update([
            'processed_rows' => min($next, (int) $import->total_rows),
            'updated_at' => now(),
        ]);

        if ($next < (int) $import->total_rows) {
            return $next;
        }

        $this->finish($import->refresh(), $admin, $mode, $token, $impersonatedBy);

        return null;
    }

    /** @param array<int, array{0: int, 1: array<int, mixed>}> $rows */
    private function processRows(DataImport $import, Admin $admin, string $mode, array $rows): void
    {
        $host = $this->hosts->require($import->host);
        $viewer = $this->viewers->forAdmin($admin);
        $customFields = $this->targets->customFields($host, $viewer);
        $mapping = $import->mapping ?? [];
        $options = $import->options ?? [];

        $context = new ImportContext(
            new CellParser($options['date_order'] ?? CellParser::DMY, $options['decimal'] ?? CellParser::COMMA),
            $admin,
            $options,
        );

        $prepared = [];

        foreach ($rows as [$line, $cells]) {
            $prepared[$line] = $this->evaluator->split($cells, $mapping, $customFields);
        }

        $host->prepare(array_column($prepared, 'native'), $context);

        $done = $mode === 'real'
            ? array_flip(DataImportLine::query()
                ->where('import_id', $import->id)->where('run', 'real')
                ->whereIn('line', array_keys($prepared))
                ->pluck('line')->all())
            : [];

        $evaluated = [];

        foreach ($prepared as $line => $parts) {
            if (isset($done[$line])) {
                continue;
            }

            $evaluated[$line] = $this->evaluator->evaluate($host, $parts['native'], $parts['custom'], $customFields, $context, $viewer);
        }

        $this->flagDuplicates($import, $mode, $evaluated);

        if ($mode === 'dry') {
            $this->recordVerdicts($import, $evaluated);

            return;
        }

        foreach ($evaluated as $line => $result) {
            $this->writeLine($import, $host, $line, $result, $customFields, $context);
        }
    }

    /**
     * A file that lists the same person twice is caught by the dry run, not
     * by the unique index halfway through the import.
     *
     * Within the chunk by memory, across chunks by the dry run's own lines.
     * The import itself needs only the first: by the time a later chunk
     * runs, the earlier occurrence exists in the table, and the host's own
     * "already exists" check reports it.
     *
     * @param  array<int, array{outcome: \App\Application\DataTransfer\RowOutcome, custom: array<string, mixed>}>  $evaluated
     */
    private function flagDuplicates(DataImport $import, string $mode, array &$evaluated): void
    {
        $keys = [];

        foreach ($evaluated as $result) {
            if ($result['outcome']->matchKey !== null) {
                $keys[] = $result['outcome']->matchKey;
            }
        }

        if ($keys === []) {
            return;
        }

        $earlier = $mode === 'dry'
            ? DataImportLine::query()
                ->where('import_id', $import->id)->where('run', 'dry')
                ->whereIn('match_key', array_unique($keys))
                ->pluck('line', 'match_key')->all()
            : [];

        foreach ($evaluated as $line => $result) {
            $key = $result['outcome']->matchKey;

            if ($key === null) {
                continue;
            }

            $first = $earlier[$key] ?? null;

            if ($first !== null && $first !== $line) {
                $evaluated[$line] = $this->withError($result, __('data-transfer.errors.duplicate_in_file', ['line' => $first]));

                continue;
            }

            $earlier[$key] = $line;
        }
    }

    /** @param array<int, array{outcome: \App\Application\DataTransfer\RowOutcome, custom: array<string, mixed>}> $evaluated */
    private function recordVerdicts(DataImport $import, array $evaluated): void
    {
        $now = now();
        $rows = [];

        foreach ($evaluated as $line => $result) {
            $errors = $result['outcome']->errors;

            $rows[] = [
                'import_id' => $import->id,
                'run' => 'dry',
                'line' => $line,
                'status' => $errors === [] ? 'valid' : 'error',
                'match_key' => $result['outcome']->matchKey,
                'errors' => $errors === [] ? null : json_encode($errors, JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 250) as $batch) {
            DataImportLine::query()->insertOrIgnore($batch);
        }
    }

    /**
     * @param  array{outcome: \App\Application\DataTransfer\RowOutcome, custom: array<string, mixed>}  $result
     * @param  array<string, array<string, mixed>>  $customFields
     */
    private function writeLine(DataImport $import, TransferHostInterface $host, int $line, array $result, array $customFields, ImportContext $context): void
    {
        $outcome = $result['outcome'];

        if ($outcome->errors !== []) {
            $this->recordLine($import, $line, 'error', null, $outcome->matchKey, $outcome->errors);

            return;
        }

        try {
            DB::transaction(function () use ($import, $host, $line, $result, $customFields, $context, $outcome) {
                $record = $host->make($outcome->attributes, $context);

                if ($result['custom'] !== [] && method_exists($record, 'setTenantFieldValues')) {
                    $record->setTenantFieldValues($result['custom'], array_keys($customFields));
                }

                $record->save();

                $this->recordLine($import, $line, 'created', (string) $record->getKey(), $outcome->matchKey, null);
            });
        } catch (PlanLimitExceededException) {
            $this->recordLine($import, $line, 'error', null, $outcome->matchKey, [__('data-transfer.errors.plan_limit')]);
        } catch (Throwable $e) {
            // One bad line must not stop the other forty-nine thousand. What
            // the person sees is generic; the cause goes to the log, which
            // carries the request id that started this import.
            Log::warning('Import line failed', ['import_id' => $import->id, 'line' => $line, 'error' => $e->getMessage()]);
            $this->recordLine($import, $line, 'error', null, $outcome->matchKey, [__('data-transfer.errors.line_failed')]);
        }
    }

    /** @param array<int, string>|null $errors */
    private function recordLine(DataImport $import, int $line, string $status, ?string $recordId, ?string $matchKey, ?array $errors): void
    {
        DataImportLine::query()->insertOrIgnore([
            'import_id' => $import->id,
            'run' => 'real',
            'line' => $line,
            'status' => $status,
            'match_key' => $matchKey,
            'record_id' => $recordId,
            'errors' => $errors === null ? null : json_encode($errors, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
    }

    private function finish(DataImport $import, Admin $admin, string $mode, string $token, ?string $impersonatedBy): void
    {
        $counts = DataImportLine::query()
            ->where('import_id', $import->id)->where('run', $mode)
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')
            ->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();

        if ($mode === 'dry') {
            $valid = $counts['valid'] ?? 0;

            DataImport::query()->whereKey($import->id)->where('run_token', $token)->update([
                'state' => DataImport::VALIDATED,
                'valid_count' => $valid,
                'error_count' => $counts['error'] ?? 0,
                'warnings' => json_encode($this->warnings($import, $valid), JSON_UNESCAPED_UNICODE),
                'validated_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        $moved = DataImport::query()->whereKey($import->id)->where('run_token', $token)->update([
            'state' => DataImport::COMPLETED,
            'created_count' => $counts['created'] ?? 0,
            'error_count' => $counts['error'] ?? 0,
            'working_path' => null,
            'finished_at' => now(),
            'updated_at' => now(),
        ]);

        if ($moved === 0) {
            return;
        }

        // The working copy has done its job; undo reads the lines table.
        $this->storage->delete($import->working_path);
        DataImportLine::query()->where('import_id', $import->id)->where('run', 'dry')->delete();

        $this->audit->importCompleted($import->refresh(), $admin, $impersonatedBy);
    }

    /** @return array<int, string> */
    private function warnings(DataImport $import, int $valid): array
    {
        $capacity = $this->hosts->require($import->host)->planCapacity();

        if ($capacity !== null && $capacity['current'] + $valid > $capacity['limit']) {
            return [__('data-transfer.errors.over_plan', [
                'rows' => $valid,
                'room' => max(0, $capacity['limit'] - $capacity['current']),
                'limit' => $capacity['limit'],
            ])];
        }

        return [];
    }

    /**
     * @param  array{outcome: \App\Application\DataTransfer\RowOutcome, custom: array<string, mixed>}  $result
     * @return array{outcome: \App\Application\DataTransfer\RowOutcome, custom: array<string, mixed>}
     */
    private function withError(array $result, string $error): array
    {
        $o = $result['outcome'];

        return [
            'outcome' => new \App\Application\DataTransfer\RowOutcome($o->attributes, [...$o->errors, $error], $o->matchKey),
            'custom' => $result['custom'],
        ];
    }
}
