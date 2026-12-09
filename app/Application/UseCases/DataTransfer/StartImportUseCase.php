<?php

namespace App\Application\UseCases\DataTransfer;

use App\Application\DataTransfer\ActAsAdmin;
use App\Application\DataTransfer\TransferHostInterface;
use App\Infrastructure\DataTransfer\DataTransferStorage;
use App\Jobs\DataTransfer\AnalyseImportJob;
use App\Models\Admin;
use App\Models\DataImport;
use Illuminate\Http\UploadedFile;

/**
 * Accepts a spreadsheet and queues its analysis.
 *
 * Nothing is read here. Parsing a 20 MB workbook takes longer than a
 * request should, and an upload that times out at 30 seconds may well have
 * succeeded — so the request stores the file, answers 202, and the panel
 * watches the row move to `mapping`.
 */
class StartImportUseCase
{
    public function __construct(private DataTransferStorage $storage) {}

    public function execute(Admin $admin, TransferHostInterface $host, UploadedFile $file): DataImport
    {
        $format = strtolower($file->getClientOriginalExtension()) === 'xlsx' ? 'xlsx' : 'csv';
        $path = $this->storage->newPath('imports', $format);

        $this->storage->disk()->putFileAs(dirname($path), $file, basename($path));

        $import = DataImport::create([
            'host' => $host->key(),
            'state' => DataImport::ANALYSING,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'format' => $format,
            'source_path' => $path,
            'created_by_admin_id' => $admin->id,
            'impersonated_by' => ActAsAdmin::impersonatorOf($admin),
        ]);

        AnalyseImportJob::dispatch(
            app()->bound('currentTenant') ? app('currentTenant')->id : null,
            $import->id,
        )->afterCommit();

        return $import;
    }
}
