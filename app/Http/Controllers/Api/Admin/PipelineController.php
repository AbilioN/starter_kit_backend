<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\Portal\PortalModules;
use App\Application\Proposals\ProposalStages;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Admin\Authorization\CheckAdminPermissionUseCase;
use App\Application\UseCases\Crm\SavePipelineUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Helpers\Settings;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pipelines and stages — the tenant's vocabulary for selling.
 *
 * Reading needs `deal-read` or `contact-read` (the deal screens draw them);
 * writing needs `pipeline-manage`, because renaming the stages everyone works
 * in is configuration rather than selling. Retire, never delete.
 */
class PipelineController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private CheckAdminPermissionUseCase $checkPermission,
        private SavePipelineUseCase $pipelines,
    ) {}

    /**
     * Everything the CRM screens need to draw their controls: every pipeline
     * with its stages (retired ones flagged, so the settings screen can bring
     * them back), who a record can be handed to, and the tenant's currency.
     */
    public function index(Request $request): JsonResponse
    {
        $admin = AdminFactory::createFromModel($request->user());

        if (! $this->checkPermission->executeAny($admin, ['deal-read', 'contact-read', 'pipeline-manage'])) {
            throw new AuthorizationException('Unauthorized.');
        }

        $counts = Deal::query()->selectRaw('stage_id, COUNT(*) as n')->groupBy('stage_id')->pluck('n', 'stage_id');

        return response()->json([
            'success' => true,
            'data' => [
                'pipelines' => Pipeline::query()->with('stages')->orderBy('position')->get()
                    ->map(fn (Pipeline $p) => $this->pipeline($p, $counts->all()))
                    ->values()
                    ->all(),
                'assignees' => Admin::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Admin $a) => ['id' => (string) $a->id, 'name' => $a->name])
                    ->all(),
                'currency' => (string) Settings::get('crm.currency', 'EUR'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'pipeline-manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'is_default' => ['sometimes', 'boolean'],
            'stages' => ['required', 'array', 'min:1', 'max:30'],
            'stages.*.name' => ['required', 'string', 'max:120'],
            'stages.*.color' => ['sometimes', 'nullable', 'string', 'max:16'],
            'stages.*.outcome' => ['sometimes', Rule::in(PipelineStage::OUTCOMES)],
            'stages.*.grants_portal' => ['sometimes', 'boolean'],
        ]);

        $pipeline = $this->pipelines->createPipeline($data['name'], $data['stages'], (bool) ($data['is_default'] ?? false));

        return response()->json(['success' => true, 'data' => $this->pipeline($pipeline)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'pipeline-manage');

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'position' => ['sometimes', 'integer', 'min:0'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'accepted'],
            // Which portal functions its clients get (root docs/30 §3.2).
            'portal_modules' => ['sometimes', 'nullable', 'array'],
            ...PortalModules::rules('portal_modules.'),
            // Where a deal goes when its proposal is accepted (root docs/32
            // §4.4); null for the automatic choice. One of this pipeline's.
            'proposal_accepted_stage_id' => ['sometimes', 'nullable', 'string', Rule::exists('pipeline_stages', 'id')->where('pipeline_id', $id)],
        ]);

        $pipeline = Pipeline::findOrFail($id);

        if (isset($data['is_active'])) {
            $this->pipelines->reactivatePipeline($pipeline);
        }

        $pipeline = $this->pipelines->updatePipeline($pipeline, $data);

        return response()->json(['success' => true, 'data' => $this->pipeline($pipeline)]);
    }

    public function retire(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'pipeline-manage');

        $pipeline = $this->pipelines->retirePipeline(Pipeline::findOrFail($id));

        return response()->json(['success' => true, 'data' => $this->pipeline($pipeline->fresh('stages'))]);
    }

    public function storeStage(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'pipeline-manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'color' => ['sometimes', 'nullable', 'string', 'max:16'],
            'outcome' => ['sometimes', Rule::in(PipelineStage::OUTCOMES)],
            'grants_portal' => ['sometimes', 'boolean'],
        ]);

        $stage = $this->pipelines->createStage(Pipeline::findOrFail($id), $data);

        return response()->json(['success' => true, 'data' => $this->stage($stage)], 201);
    }

    public function updateStage(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'pipeline-manage');

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'color' => ['sometimes', 'nullable', 'string', 'max:16'],
            'outcome' => ['sometimes', Rule::in(PipelineStage::OUTCOMES)],
            'grants_portal' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'accepted'],
        ]);

        $stage = PipelineStage::findOrFail($id);

        if (isset($data['is_active'])) {
            $this->pipelines->reactivateStage($stage);
        }

        return response()->json(['success' => true, 'data' => $this->stage($this->pipelines->updateStage($stage, $data))]);
    }

    public function retireStage(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'pipeline-manage');

        $data = $request->validate([
            'move_to' => ['sometimes', 'nullable', 'string', Rule::exists('pipeline_stages', 'id')],
        ]);

        $stage = PipelineStage::findOrFail($id);
        $moved = $this->pipelines->retireStage($stage, isset($data['move_to']) ? PipelineStage::findOrFail($data['move_to']) : null);

        return response()->json(['success' => true, 'data' => $this->stage($stage->fresh()) + ['moved_deals' => $moved]]);
    }

    public function reorderStages(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'pipeline-manage');

        $data = $request->validate([
            'stage_ids' => ['required', 'array', 'min:1', 'max:100'],
            'stage_ids.*' => ['string', 'max:36'],
        ]);

        $pipeline = $this->pipelines->reorderStages(Pipeline::findOrFail($id), $data['stage_ids']);

        return response()->json(['success' => true, 'data' => $this->pipeline($pipeline)]);
    }

    /**
     * @param  array<string, int|string>|null  $counts  deals per stage id, when known
     * @return array<string, mixed>
     */
    private function pipeline(Pipeline $pipeline, ?array $counts = null): array
    {
        return [
            'id' => (string) $pipeline->id,
            'name' => $pipeline->name,
            'position' => $pipeline->position,
            'is_default' => $pipeline->is_default,
            'is_active' => $pipeline->is_active,
            // Every key filled in: null in the database reads as the defaults.
            'portal_modules' => PortalModules::ofPipeline($pipeline),
            // As stored (null: automatic), and the stage it resolves to now.
            'proposal_accepted_stage_id' => $pipeline->proposal_accepted_stage_id === null ? null : (string) $pipeline->proposal_accepted_stage_id,
            'proposal_accepted_stage' => app(ProposalStages::class)->present($pipeline),
            'stages' => $pipeline->stages->map(fn (PipelineStage $s) => $this->stage($s, $counts === null ? null : (int) ($counts[(string) $s->id] ?? 0)))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function stage(PipelineStage $stage, ?int $deals = null): array
    {
        return array_filter([
            'id' => (string) $stage->id,
            'pipeline_id' => (string) $stage->pipeline_id,
            'name' => $stage->name,
            'color' => $stage->color,
            'position' => $stage->position,
            'outcome' => $stage->outcome,
            'grants_portal' => $stage->grants_portal,
            'is_active' => $stage->is_active,
            // How many deals sit in it, so "retire" can ask where they go.
            'deal_count' => $deals,
        ], fn ($v, $k) => $k !== 'deal_count' || $v !== null, ARRAY_FILTER_USE_BOTH);
    }
}
