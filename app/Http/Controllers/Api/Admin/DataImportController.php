<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\DataTransfer\TransferHostInterface;
use App\Application\DataTransfer\TransferHostRegistry;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\DataTransfer\DescribeImportUseCase;
use App\Application\UseCases\DataTransfer\ImportStepsUseCase;
use App\Application\UseCases\DataTransfer\StartImportUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Helpers\Settings;
use App\Http\Controllers\Controller;
use App\Models\DataImport;
use App\Models\DataImportLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The import wizard (CRM roadmap 3.1): upload → map → dry run → import →
 * undo.
 *
 * Every step after the upload is asynchronous and answers 202; the panel
 * watches the import's state. Two permissions at every step: `data-import`,
 * and the host's own — importing users needs `user-create`, undoing needs
 * `user-delete`, exactly as doing it by hand would.
 *
 * The history is shared with everyone who may import, so an import can be
 * undone by a colleague. The spreadsheet's contents — its columns, sample
 * and failing lines — are shown only to the person who uploaded it.
 */
class DataImportController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private TransferHostRegistry $hosts,
        private DescribeImportUseCase $describe,
        private ImportStepsUseCase $steps,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeSlug($request, 'data-import');

        $page = DataImport::query()
            ->with(['createdBy:id,name', 'undoneBy:id,name'])
            ->latest()
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) $request->get('per_page', 20))));

        return response()->json([
            'success' => true,
            'data' => array_map(fn (DataImport $i) => $this->describe->summary($i), $page->items()),
            'pagination' => $this->pagination($page),
        ]);
    }

    public function store(Request $request, StartImportUseCase $start): JsonResponse
    {
        $this->authorizeSlug($request, 'data-import');

        $data = $request->validate([
            'host' => ['required', 'string', Rule::in($this->hosts->keys())],
            'file' => [
                'required', 'file',
                // By extension: fileinfo reports a perfectly good XLSX as
                // `application/zip` or `octet-stream` depending on who wrote
                // it. A file that is not what it claims fails analysis with
                // a readable message instead.
                'extensions:csv,txt,xlsx',
                'max:'.(int) config('data_transfer.import.max_file_kb'),
            ],
        ]);

        $host = $this->host($request, $data['host'], 'import');

        $import = $start->execute($request->user(), $host, $request->file('file'));

        return response()->json(['success' => true, 'data' => $this->describe->summary($import->refresh())], 202);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->authorizeSlug($request, 'data-import');
        $import = $this->ownImport($request, $id);

        return response()->json(['success' => true, 'data' => $this->describe->detail($import, $request->user())]);
    }

    public function lines(Request $request, string $id): JsonResponse
    {
        $this->authorizeSlug($request, 'data-import');
        $import = $this->ownImport($request, $id);

        $filters = $request->validate([
            'run' => ['sometimes', 'in:dry,real'],
            'status' => ['sometimes', 'in:valid,error,created,removed,kept,gone'],
        ]);

        $page = DataImportLine::query()
            ->where('import_id', $import->id)
            ->where('run', $filters['run'] ?? (in_array($import->state, [DataImport::VALIDATING, DataImport::VALIDATED], true) ? 'dry' : 'real'))
            ->when($filters['status'] ?? 'error', fn ($q, $status) => $q->where('status', $status))
            ->orderBy('line')
            ->paginate(50, ['line', 'status', 'record_id', 'errors']);

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'pagination' => $this->pagination($page),
        ]);
    }

    public function dryRun(Request $request, string $id): JsonResponse
    {
        $this->authorizeSlug($request, 'data-import');
        $import = $this->ownImport($request, $id);
        $this->host($request, $import->host, 'import');

        $data = $request->validate([
            'mapping' => ['required', 'array', 'max:'.(int) config('data_transfer.import.max_columns')],
            'mapping.*' => ['nullable', 'string', 'max:64'],
            'options' => ['sometimes', 'array'],
            'options.date_order' => ['sometimes', 'in:dmy,mdy,ymd'],
            'options.decimal' => ['sometimes', 'in:comma,dot'],
            'options.defaults' => ['sometimes', 'array'],
            'options.defaults.*' => ['nullable', 'string', 'max:36'],
        ]);

        $import = $this->steps->startDryRun($import, $request->user(), $data['mapping'], $data['options'] ?? []);

        return response()->json(['success' => true, 'data' => $this->describe->detail($import, $request->user())], 202);
    }

    public function run(Request $request, string $id): JsonResponse
    {
        $this->authorizeSlug($request, 'data-import');
        $import = $this->ownImport($request, $id);
        $this->host($request, $import->host, 'import');

        $import = $this->steps->startImport($import, $request->user());

        return response()->json(['success' => true, 'data' => $this->describe->detail($import, $request->user())], 202);
    }

    public function undo(Request $request, string $id): JsonResponse
    {
        $this->authorizeSlug($request, 'data-import');
        $import = DataImport::findOrFail($id);
        $this->host($request, $import->host, 'undo');

        $import = $this->steps->startUndo($import, $request->user());

        return response()->json(['success' => true, 'data' => $this->describe->summary($import)], 202);
    }

    /** The host, after its own permission and its feature flag. */
    private function host(Request $request, string $key, string $step): TransferHostInterface
    {
        $host = $this->hosts->require($key);

        $this->authorizeSlug($request, $step === 'undo' ? $host->undoPermission() : $host->importPermission());

        if ($host->featureFlag() !== null && ! (bool) Settings::get($host->featureFlag(), true)) {
            abort(response()->json([
                'success' => false,
                'message' => __('data-transfer.errors.feature_disabled'),
                'error' => 'feature_disabled',
            ], 403));
        }

        return $host;
    }

    /**
     * The uploader's own import — or any, for a super admin.
     *
     * 403 rather than 404: the import is visible in the shared history, so
     * pretending it does not exist would contradict the screen.
     */
    private function ownImport(Request $request, string $id): DataImport
    {
        $import = DataImport::findOrFail($id);
        $admin = $request->user();

        if ((string) $import->created_by_admin_id !== (string) $admin->id && ! $admin->is_super_admin) {
            throw new AuthorizationException(__('data-transfer.errors.not_your_import'));
        }

        return $import;
    }

    private function authorizeSlug(Request $request, string $slug): void
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), $slug);
    }

    /** @return array<string, int|null> */
    private function pagination($page): array
    {
        return [
            'total' => $page->total(),
            'per_page' => $page->perPage(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
        ];
    }
}
