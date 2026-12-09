<?php

namespace App\Application\UseCases\Crm;

use App\Application\Crm\CrmRows;
use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use Illuminate\Database\Eloquent\Builder;

/**
 * One pipeline as a board: a column per active stage, each with its count,
 * its value, and its most recently moved deals.
 *
 * The COUNT includes masked deals, as the agenda's counts include masked
 * appointments: how much work sits in a column is not a secret. The VALUE
 * sums only the deals this reader may read — a masked deal hides its value,
 * and a total over every deal would give it back by subtraction.
 */
class BuildDealBoardUseCase
{
    /** Enough to work a column; the list view pages through the rest. */
    public const PER_STAGE = 50;

    public function __construct(
        private ListDealsUseCase $deals,
        private ProjectCustomFieldsUseCase $customFields,
        private CrmRows $rows,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  as ListDealsUseCase::query(), without pipeline/stage
     * @return array<string, mixed>
     */
    public function execute(Pipeline $pipeline, FieldViewer $viewer, array $filters, ListQuery $list): array
    {
        $stages = $pipeline->stages()->where('is_active', true)->get();
        $filters = ['pipeline_id' => (string) $pipeline->id] + array_diff_key($filters, array_flip(['pipeline_id', 'stage_id']));

        $columns = [];
        $records = [];

        foreach ($stages as $stage) {
            $base = fn (): Builder => $this->deals->query($viewer, $filters, $list)->where('deals.stage_id', $stage->id);

            $readable = $base();
            $this->customFields->scopeReadable('deals', $readable, $viewer);

            $deals = $base()->with(['stage', 'contact'])
                ->orderByDesc('deals.stage_changed_at')
                ->orderBy('deals.id')
                ->limit(self::PER_STAGE)
                ->get();

            $records[(string) $stage->id] = $deals;

            $columns[] = [
                'stage' => $this->stage($stage),
                'count' => $base()->count(),
                'totals' => $readable->whereNotNull('deals.value')
                    ->groupBy('deals.currency')
                    ->selectRaw('deals.currency as currency, SUM(deals.value) as value')
                    ->reorder()
                    ->get()
                    ->map(fn ($row) => ['currency' => $row->currency, 'value' => number_format((float) $row->value, 2, '.', '')])
                    ->values()
                    ->all(),
            ];
        }

        $names = $this->rows->assigneeNames(collect($records)->flatMap(fn ($deals) => $deals->all()));

        foreach ($columns as $i => $column) {
            $columns[$i]['deals'] = $records[$column['stage']['id']]
                ->map(fn (Deal $d) => $this->rows->deal($d, $viewer, $names))
                ->values()
                ->all();
        }

        return [
            'pipeline' => [
                'id' => (string) $pipeline->id,
                'name' => $pipeline->name,
                'is_active' => $pipeline->is_active,
            ],
            'columns' => $columns,
            'per_stage' => self::PER_STAGE,
        ];
    }

    /** @return array<string, mixed> */
    private function stage(PipelineStage $stage): array
    {
        return [
            'id' => (string) $stage->id,
            'name' => $stage->name,
            'color' => $stage->color,
            'outcome' => $stage->outcome,
            'grants_portal' => $stage->grants_portal,
            'position' => $stage->position,
        ];
    }
}
