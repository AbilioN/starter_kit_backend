<?php

namespace App\Application\UseCases\DataTransfer;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\DataTransfer\ActAsAdmin;
use App\Application\DataTransfer\CellParser;
use App\Application\DataTransfer\ImportTargets;
use App\Application\DataTransfer\TransferHostRegistry;
use App\Domain\Exceptions\DataTransferStateException;
use App\Jobs\DataTransfer\ProcessImportChunkJob;
use App\Jobs\DataTransfer\UndoImportChunkJob;
use App\Models\Admin;
use App\Models\DataImport;
use App\Models\DataImportLine;
use Illuminate\Support\Str;

/**
 * The three things a person can start on an import: a dry run, the import,
 * and undoing it.
 *
 * Each moves the row from one state to the next with a CONDITIONAL update —
 * `WHERE state = <expected>` — so two clicks, or two tabs, start one run and
 * get one 409. Each also issues a new run token, and every chunk of the
 * previous run stops when it sees the token has changed.
 */
class ImportStepsUseCase
{
    public function __construct(
        private TransferHostRegistry $hosts,
        private ImportTargets $targets,
        private FieldViewerFactory $viewers,
    ) {}

    /**
     * @param  array<string, string>  $mapping  column index => target key
     * @param  array<string, mixed>  $options
     */
    public function startDryRun(DataImport $import, Admin $admin, array $mapping, array $options): DataImport
    {
        $host = $this->hosts->require($import->host);
        $targets = $this->targets->forViewer($host, $this->viewers->forAdmin($admin));

        $mapping = array_filter($mapping, fn ($target) => $target !== null && $target !== '');
        $options = $this->normaliseOptions($options);

        $this->targets->assertValid($host, $mapping, $options, $targets, count($import->columns ?? []));

        $token = (string) Str::uuid();

        $this->transition($import, [DataImport::MAPPING, DataImport::VALIDATED], [
            'state' => DataImport::VALIDATING,
            'mapping' => $mapping,
            'options' => $options,
            'run_token' => $token,
            'processed_rows' => 0,
            'valid_count' => null,
            'error_count' => null,
            'warnings' => null,
            'validated_at' => null,
        ]);

        // The previous dry run's verdicts, if any, describe another mapping.
        DataImportLine::query()->where('import_id', $import->id)->where('run', 'dry')->delete();

        $this->dispatchChunk($import, $token, 'dry', ActAsAdmin::impersonatorOf($admin));

        return $import->refresh();
    }

    public function startImport(DataImport $import, Admin $admin): DataImport
    {
        if ($import->state !== DataImport::VALIDATED) {
            throw new DataTransferStateException(__('data-transfer.errors.not_validated'));
        }

        if (($import->valid_count ?? 0) === 0) {
            throw new DataTransferStateException(__('data-transfer.errors.nothing_to_import'));
        }

        // Checked again, not trusted from the dry run: the person's roles or
        // the tenant's fields may have changed in between, and a field that
        // is no longer theirs to write must not be written by an import
        // that was validated before the change.
        $host = $this->hosts->require($import->host);
        $targets = $this->targets->forViewer($host, $this->viewers->forAdmin($admin));
        $this->targets->assertValid($host, $import->mapping ?? [], $import->options ?? [], $targets, count($import->columns ?? []));

        $token = (string) Str::uuid();

        $this->transition($import, [DataImport::VALIDATED], [
            'state' => DataImport::IMPORTING,
            'run_token' => $token,
            'processed_rows' => 0,
            'started_at' => now(),
        ]);

        $this->dispatchChunk($import, $token, 'real', ActAsAdmin::impersonatorOf($admin));

        return $import->refresh();
    }

    public function startUndo(DataImport $import, Admin $admin): DataImport
    {
        $hasCreated = DataImportLine::query()
            ->where('import_id', $import->id)->where('run', 'real')->where('status', 'created')
            ->exists();

        if (! $hasCreated) {
            throw new DataTransferStateException(__('data-transfer.errors.nothing_to_undo'));
        }

        $token = (string) Str::uuid();

        $this->transition($import, [DataImport::COMPLETED, DataImport::FAILED], [
            'state' => DataImport::UNDOING,
            'run_token' => $token,
            'undone_by_admin_id' => $admin->id,
            'undo_summary' => null,
        ]);

        UndoImportChunkJob::dispatch($this->tenantId(), $import->id, $token, 0, ActAsAdmin::impersonatorOf($admin))->afterCommit();

        return $import->refresh();
    }

    /**
     * @param  array<int, string>  $from
     * @param  array<string, mixed>  $changes
     */
    private function transition(DataImport $import, array $from, array $changes): void
    {
        $changes = array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v, $changes);

        $moved = DataImport::query()
            ->whereKey($import->id)
            ->whereIn('state', $from)
            ->update([...$changes, 'error_message' => null, 'updated_at' => now()]);

        if ($moved === 0) {
            throw new DataTransferStateException(__('data-transfer.errors.wrong_state', [
                'state' => __('data-transfer.states.'.$import->fresh()?->state),
            ]));
        }
    }

    private function dispatchChunk(DataImport $import, string $token, string $mode, ?string $impersonatedBy): void
    {
        ProcessImportChunkJob::dispatch($this->tenantId(), $import->id, $token, $mode, 0, $impersonatedBy)->afterCommit();
    }

    /** @return array<string, mixed> */
    private function normaliseOptions(array $options): array
    {
        $dateOrder = in_array($options['date_order'] ?? null, [CellParser::DMY, CellParser::MDY, CellParser::YMD], true)
            ? $options['date_order']
            : CellParser::forLocale(app()->getLocale())->dateOrder;

        $decimal = in_array($options['decimal'] ?? null, [CellParser::COMMA, CellParser::DOT], true)
            ? $options['decimal']
            : CellParser::forLocale(app()->getLocale())->decimal;

        return [
            'date_order' => $dateOrder,
            'decimal' => $decimal,
            'defaults' => array_filter(
                array_map(fn ($v) => is_string($v) && $v !== '' ? $v : null, (array) ($options['defaults'] ?? [])),
                fn ($v) => $v !== null,
            ),
        ];
    }

    private function tenantId(): ?string
    {
        return app()->bound('currentTenant') ? app('currentTenant')->id : null;
    }
}
