<?php

namespace App\Application\UseCases\DataTransfer;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\DataTransfer\ActAsAdmin;
use App\Application\DataTransfer\ExportColumns;
use App\Application\DataTransfer\TransferHostInterface;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Jobs\DataTransfer\BuildExportChunkJob;
use App\Models\Admin;
use App\Models\DataExport;
use Illuminate\Validation\ValidationException;

/**
 * Checks an export request and queues the file.
 *
 * ## Only what this person may read
 *
 * The query is scoped through the projector's `scopeReadable()` — the same
 * rule the agenda masks with — and rows outside it are LEFT OUT rather than
 * exported as dots. On screen a masked row keeps pagination honest; in a
 * file it is noise that looks like missing data. How many were left out is
 * counted and shown, so nobody mistakes a partial export for a whole one.
 */
class StartExportUseCase
{
    public function __construct(
        private ExportColumns $columns,
        private ProjectCustomFieldsUseCase $projector,
        private FieldViewerFactory $viewers,
    ) {}

    /**
     * @param  array<int, string>  $columns
     * @param  array<string, mixed>  $filters  validated against the host's rules
     */
    public function execute(Admin $admin, TransferHostInterface $host, array $columns, array $filters, string $format, #[\SensitiveParameter] string $password): DataExport
    {
        $viewer = $this->viewers->forAdmin($admin);
        $allowed = array_column($this->columns->forViewer($host, $viewer), 'key');

        $unknown = array_values(array_diff($columns, $allowed));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'columns' => __('data-transfer.errors.unknown_columns', ['columns' => implode(', ', $unknown)]),
            ]);
        }

        $matching = $host->exportQuery($filters, $admin)->count();
        $readable = $host->exportQuery($filters, $admin);
        $this->projector->scopeReadable($host->key(), $readable, $viewer);
        $readableCount = $readable->count();

        $max = (int) config('data_transfer.export.max_rows');

        if ($readableCount > $max) {
            throw ValidationException::withMessages([
                'filters' => __('data-transfer.errors.too_many_to_export', ['rows' => $readableCount, 'max' => $max]),
            ]);
        }

        $stamp = now()->format('Ymd-His');

        $export = DataExport::create([
            'host' => $host->key(),
            'state' => DataExport::QUEUED,
            'format' => $format,
            'columns' => array_values(array_unique($columns)),
            'filters' => $filters,
            'file_name' => "{$host->key()}-{$stamp}.zip",
            'row_count' => 0,
            'withheld_count' => max(0, $matching - $readableCount),
            'created_by_admin_id' => $admin->id,
            'impersonated_by' => ActAsAdmin::impersonatorOf($admin),
        ]);

        BuildExportChunkJob::dispatch(
            app()->bound('currentTenant') ? app('currentTenant')->id : null,
            $export->id,
            $password,
            ActAsAdmin::impersonatorOf($admin),
        )->afterCommit();

        return $export;
    }
}
