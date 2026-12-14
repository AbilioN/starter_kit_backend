<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\Crm\CrmRows;
use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Crm\BuildDealBoardUseCase;
use App\Application\UseCases\Crm\ListDealsUseCase;
use App\Application\UseCases\Crm\MoveDealToStageUseCase;
use App\Application\UseCases\CustomField\FilterByCustomFieldsUseCase;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Application\UseCases\CustomField\ValidateCustomFieldValuesUseCase;
use App\Domain\Exceptions\CrmConflictException;
use App\Http\Controllers\Api\Admin\Concerns\HandlesCrmRecords;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\LeadSubmission;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Deals (root docs/27 §4): a list, a board per pipeline, and the record.
 *
 * Every stage change — a drag on the board, an edit, a stage being retired —
 * goes through MoveDealToStageUseCase, which keeps the outcome timestamps
 * true; the model writes the history row.
 */
class DealController extends Controller
{
    use HandlesCrmRecords;

    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private ProjectCustomFieldsUseCase $customFields,
        private FieldViewerFactory $viewers,
        private ValidateCustomFieldValuesUseCase $customFieldValidator,
        private FilterByCustomFieldsUseCase $customFieldFilter,
        private ListDealsUseCase $listDeals,
        private BuildDealBoardUseCase $board,
        private MoveDealToStageUseCase $move,
        private CrmRows $rows,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'deal-read');

        $validated = $request->validate($this->listRules(ListDealsUseCase::SORTABLE) + $this->filterRules());

        $result = $this->listDeals->execute(
            $this->viewer($request),
            $this->filters($request, $validated),
            $this->listQuery($validated),
            (int) ($validated['page'] ?? 1),
            (int) ($validated['per_page'] ?? 25),
        );

        return response()->json([
            'success' => true,
            'data' => $result['data'],
            'pagination' => $result['pagination'],
        ]);
    }

    public function board(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'deal-read');

        $validated = $request->validate($this->listRules(ListDealsUseCase::SORTABLE) + $this->filterRules());

        $pipeline = isset($validated['pipeline_id'])
            ? Pipeline::findOrFail($validated['pipeline_id'])
            : (Pipeline::query()->where('is_default', true)->first() ?? Pipeline::query()->where('is_active', true)->orderBy('position')->firstOrFail());

        return response()->json([
            'success' => true,
            'data' => $this->board->execute($pipeline, $this->viewer($request), $this->filters($request, $validated), $this->listQuery($validated)),
            'custom_fields' => $this->customFields->context('deals', $this->viewer($request), 'card.badges'),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'deal-read');

        $deal = Deal::with(['stage', 'contact', 'pipeline'])->findOrFail($id);
        $this->ensureReadable($request, 'deals', $deal, __('crm.deal_not_readable'));

        return response()->json([
            'success' => true,
            'data' => $this->rows->deal($deal, $this->viewer($request), $this->rows->assigneeNames([$deal]), null) + [
                'pipeline' => ['id' => (string) $deal->pipeline->id, 'name' => $deal->pipeline->name],
                // Which website form brought it, from where (root docs/35 §4).
                'lead' => $this->lead((string) $deal->id),
            ],
            'stage_history' => DB::table('deal_stage_history')
                ->where('deal_id', $deal->id)
                ->orderByDesc('created_at')
                ->limit(20)
                ->get(['from_label', 'to_label', 'changed_by_admin_id', 'created_at']),
            ...$this->customFieldPayload($request, 'deals', $deal),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'deal-create');

        $data = $request->validate([
            'contact_id' => ['required', 'string', Rule::exists('contacts', 'id')->whereNull('deleted_at')],
            'title' => ['required', 'string', 'max:255'],
            'pipeline_id' => ['sometimes', 'nullable', 'string', Rule::exists('pipelines', 'id')],
            'stage_id' => ['sometimes', 'nullable', 'string', Rule::exists('pipeline_stages', 'id')],
            ...$this->valueRules(),
            'custom' => ['sometimes', 'array'],
        ]);

        $this->ensureContactReadable($request, $data['contact_id']);
        $this->validateCustomFields($request, 'deals', partial: false);

        $stage = $this->startingStage($data['stage_id'] ?? null, $data['pipeline_id'] ?? null);

        $deal = Deal::create([
            ...collect($data)->except(['custom', 'pipeline_id', 'stage_id'])->all(),
            ...$this->move->initialState($stage),
            'source' => 'manual',
            'created_by_admin_id' => $request->user()->id,
        ]);

        $ignored = $this->writeCustomFields($request, 'deals', $deal);

        return $this->dealResponse($request, $deal, $ignored, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'deal-update');

        $deal = Deal::findOrFail($id);
        $this->ensureReadable($request, 'deals', $deal, __('crm.deal_not_readable'));

        $data = $request->validate([
            'contact_id' => ['sometimes', 'string', Rule::exists('contacts', 'id')->whereNull('deleted_at')],
            'title' => ['sometimes', 'string', 'max:255'],
            'stage_id' => ['sometimes', 'string', Rule::exists('pipeline_stages', 'id')],
            'lost_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            ...$this->valueRules(),
            'custom' => ['sometimes', 'array'],
        ]);

        if (isset($data['contact_id']) && $data['contact_id'] !== (string) $deal->contact_id) {
            $this->ensureContactReadable($request, $data['contact_id']);
        }

        $this->validateCustomFields($request, 'deals', partial: true);

        DB::transaction(function () use ($deal, $data) {
            $deal->update(collect($data)->except(['custom', 'stage_id', 'lost_reason'])->all());

            if (isset($data['stage_id'])) {
                $this->move->execute($deal, PipelineStage::findOrFail($data['stage_id']), $data['lost_reason'] ?? null);
            } elseif (array_key_exists('lost_reason', $data) && $deal->lost_at !== null) {
                $deal->update(['lost_reason' => $data['lost_reason']]);
            }
        });

        $ignored = $this->writeCustomFields($request, 'deals', $deal);

        return $this->dealResponse($request, $deal, $ignored);
    }

    /** The board's drag: its own route, so a move never resends the record. */
    public function moveStage(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'deal-update');

        $data = $request->validate([
            'stage_id' => ['required', 'string', Rule::exists('pipeline_stages', 'id')],
            'lost_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $deal = Deal::findOrFail($id);
        $this->ensureReadable($request, 'deals', $deal, __('crm.deal_not_readable'));

        $this->move->execute($deal, PipelineStage::findOrFail($data['stage_id']), $data['lost_reason'] ?? null);

        return $this->dealResponse($request, $deal);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'deal-delete');

        $deal = Deal::findOrFail($id);
        $this->ensureReadable($request, 'deals', $deal, __('crm.deal_not_readable'));

        $deal->delete();

        return response()->json(['success' => true, 'data' => ['message' => 'Deal deleted']]);
    }

    private function dealResponse(Request $request, Deal $deal, array $ignored = [], int $status = 200): JsonResponse
    {
        $fresh = $deal->fresh(['stage', 'contact']);

        return response()->json([
            'success' => true,
            'data' => $this->rows->deal($fresh, $this->viewer($request), $this->rows->assigneeNames([$fresh]), null),
            ...$this->customFieldPayload($request, 'deals', $fresh, $ignored),
        ], $status);
    }

    /**
     * The stage a new deal starts in: the one named, else the entry stage of
     * the pipeline named, else of the default pipeline.
     */
    private function startingStage(?string $stageId, ?string $pipelineId): PipelineStage
    {
        if ($stageId !== null) {
            $stage = PipelineStage::findOrFail($stageId);

            if ($pipelineId !== null && (string) $stage->pipeline_id !== $pipelineId) {
                throw new CrmConflictException(__('crm.move_target_invalid'));
            }

            return $stage;
        }

        $pipeline = $pipelineId !== null
            ? Pipeline::findOrFail($pipelineId)
            : Pipeline::query()->where('is_default', true)->firstOrFail();

        return $pipeline->entryStage() ?? throw new CrmConflictException(__('crm.inactive_stage'));
    }

    /**
     * A deal is attached only to a contact its author may read — otherwise
     * creating a deal would be a way to work a colleague's contact without
     * being able to see them.
     */
    private function ensureContactReadable(Request $request, string $contactId): void
    {
        $this->ensureReadable($request, 'contacts', Contact::findOrFail($contactId), __('crm.contact_not_readable'));
    }

    /** @return array<string, mixed> */
    private function valueRules(): array
    {
        return [
            'value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3', 'alpha'],
            'assigned_admin_id' => ['sometimes', 'nullable', 'string', Rule::exists('admins', 'id')],
        ];
    }

    /** @return array<string, mixed> */
    private function filterRules(): array
    {
        return [
            'pipeline_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'stage_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'contact_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'outcome' => ['sometimes', 'nullable', 'in:open,won,lost'],
        ];
    }

    /** @return array<string, mixed> */
    private function filters(Request $request, array $validated): array
    {
        return [
            'pipeline_id' => $validated['pipeline_id'] ?? null,
            'stage_id' => $validated['stage_id'] ?? null,
            'contact_id' => $validated['contact_id'] ?? null,
            'outcome' => $validated['outcome'] ?? null,
            'assigned' => $validated['assigned'] ?? null,
            'custom' => $this->customFieldFilter->parse('deals', (array) $request->input('custom', []), $this->viewer($request)),
        ];
    }

    /** @return array<string, mixed>|null */
    private function lead(string $dealId): ?array
    {
        $submission = LeadSubmission::query()->with('form')->where('deal_id', $dealId)->first();

        if ($submission === null) {
            return null;
        }

        return [
            'form_id' => (string) $submission->lead_form_id,
            'form_name' => $submission->form?->name,
            'page_url' => $submission->page_url,
            'utm' => $submission->utm ?: null,
            'consent_text' => $submission->consent_text,
            'submitted_at' => $submission->created_at?->toIso8601String(),
        ];
    }
}
