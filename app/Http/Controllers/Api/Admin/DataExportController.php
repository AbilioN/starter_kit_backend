<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\DataTransfer\ActAsAdmin;
use App\Application\DataTransfer\DataTransferAudit;
use App\Application\DataTransfer\ExportColumns;
use App\Application\DataTransfer\TransferHostInterface;
use App\Application\DataTransfer\TransferHostRegistry;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\DataTransfer\StartExportUseCase;
use App\Domain\Exceptions\DataTransferStateException;
use App\Helpers\Settings;
use App\Http\Controllers\Controller;
use App\Infrastructure\DataTransfer\DataTransferStorage;
use App\Models\DataExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Exports (CRM roadmap 3.2): the columns a person picks, the rows they may
 * read, in a password-protected file that lives for a day.
 *
 * An export belongs to the person who asked for it and to nobody else — not
 * a colleague, not a super admin. Every other id answers 404, the same as
 * one that does not exist: there is no shared list of exports to contradict,
 * and the audit log is where oversight looks.
 */
class DataExportController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private TransferHostRegistry $hosts,
        private ExportColumns $exportColumns,
        private FieldViewerFactory $viewers,
    ) {}

    public function columns(Request $request): JsonResponse
    {
        $this->authorizeSlug($request, 'data-export');

        $data = $request->validate(['host' => ['required', 'string', Rule::in($this->hosts->keys())]]);
        $host = $this->host($request, $data['host']);

        return response()->json([
            'success' => true,
            'data' => [
                'host' => $host->key(),
                'columns' => $this->exportColumns->forViewer($host, $this->viewers->forAdmin($request->user())),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeSlug($request, 'data-export');

        $exports = DataExport::query()
            ->where('created_by_admin_id', $request->user()->id)
            ->latest()
            ->limit(50)
            ->get();

        return response()->json(['success' => true, 'data' => $exports->map(fn ($e) => $this->present($e))->all()]);
    }

    public function store(Request $request, StartExportUseCase $start): JsonResponse
    {
        $this->authorizeSlug($request, 'data-export');

        $data = $request->validate([
            'host' => ['required', 'string', Rule::in($this->hosts->keys())],
            'columns' => ['required', 'array', 'min:1', 'max:200'],
            'columns.*' => ['required', 'string', 'max:64', 'distinct'],
            'format' => ['required', 'in:xlsx,csv'],
            'filters' => ['sometimes', 'array'],
            // Never stored. It reaches the job that encrypts the archive in
            // an encrypted payload, and nowhere else.
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
        ]);

        $host = $this->host($request, $data['host']);

        $filters = $request->validate(collect($host->exportFilterRules())
            ->mapWithKeys(fn ($rules, $key) => ["filters.{$key}" => $rules])
            ->all())['filters'] ?? [];

        $export = $start->execute($request->user(), $host, $data['columns'], $filters, $data['format'], $data['password']);

        return response()->json(['success' => true, 'data' => $this->present($export->refresh())], 202);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->authorizeSlug($request, 'data-export');

        return response()->json(['success' => true, 'data' => $this->present($this->ownExport($request, $id))]);
    }

    public function download(Request $request, string $id, DataTransferStorage $storage, DataTransferAudit $audit): BinaryFileResponse
    {
        $this->authorizeSlug($request, 'data-export');
        $export = $this->ownExport($request, $id);

        if ($export->state !== DataExport::READY || $export->file_path === null || $export->expires_at?->isPast()) {
            throw new DataTransferStateException(__('data-transfer.errors.export_unavailable'));
        }

        $export->forceFill([
            'download_count' => $export->download_count + 1,
            'last_downloaded_at' => now(),
        ])->save();

        $audit->exportDownloaded($export, $request->user(), ActAsAdmin::impersonatorOf($request->user()));

        return response()->download($storage->absolute($export->file_path), $export->file_name, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function host(Request $request, string $key): TransferHostInterface
    {
        $host = $this->hosts->require($key);

        $this->authorizeSlug($request, $host->exportPermission());

        if ($host->featureFlag() !== null && ! (bool) Settings::get($host->featureFlag(), true)) {
            abort(response()->json([
                'success' => false,
                'message' => __('data-transfer.errors.feature_disabled'),
                'error' => 'feature_disabled',
            ], 403));
        }

        return $host;
    }

    private function ownExport(Request $request, string $id): DataExport
    {
        return DataExport::query()
            ->whereKey($id)
            ->where('created_by_admin_id', $request->user()->id)
            ->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(DataExport $export): array
    {
        $cursor = $export->cursor;

        return [
            'id' => $export->id,
            'host' => $export->host,
            'state' => $export->state,
            'format' => $export->format,
            'columns' => $export->columns,
            'filters' => $export->filters ?? [],
            'file_name' => $export->file_name,
            'row_count' => $export->row_count,
            'withheld_count' => $export->withheld_count,
            'progress' => $cursor ? ['done' => min((int) $cursor['offset'], (int) $cursor['total']), 'total' => (int) $cursor['total']] : null,
            'size_bytes' => $export->size_bytes,
            'sha256' => $export->sha256,
            'error_message' => $export->error_message,
            'expires_at' => $export->expires_at?->toIso8601String(),
            'download_count' => $export->download_count,
            'last_downloaded_at' => $export->last_downloaded_at?->toIso8601String(),
            'created_at' => $export->created_at?->toIso8601String(),
        ];
    }

    private function authorizeSlug(Request $request, string $slug): void
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), $slug);
    }
}
