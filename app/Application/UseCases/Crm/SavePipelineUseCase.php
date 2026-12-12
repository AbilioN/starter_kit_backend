<?php

namespace App\Application\UseCases\Crm;

use App\Application\Portal\PortalModules;
use App\Domain\Exceptions\CrmConflictException;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use Illuminate\Support\Facades\DB;

/**
 * Pipelines and their stages: the tenant's vocabulary for selling.
 *
 * The agenda's rules, for the same reasons: retired, never deleted, because
 * deals hold a foreign key; never the last active one, because a pipeline
 * with no stage cannot hold a deal. Two of its own:
 *
 *  - exactly one pipeline is the default, the one a deal lands in when
 *    nothing names another. Making one the default unmarks the rest; the
 *    default cannot be retired or unmarked directly.
 *  - a stage that still holds deals is retired only with a stage to move
 *    them to. Otherwise they would sit in a column the board no longer
 *    draws — present in the counts, absent from the screen.
 */
class SavePipelineUseCase
{
    public function __construct(private MoveDealToStageUseCase $move) {}

    /**
     * @param  array<int, array{name: string, color?: ?string, outcome?: string, grants_portal?: bool}>  $stages
     */
    public function createPipeline(string $name, array $stages, bool $isDefault = false): Pipeline
    {
        return DB::transaction(function () use ($name, $stages, $isDefault) {
            $pipeline = Pipeline::create([
                'name' => $name,
                'position' => ((int) Pipeline::query()->max('position')) + 1,
                'is_default' => false,
                'is_active' => true,
            ]);

            foreach (array_values($stages) as $i => $stage) {
                PipelineStage::create([
                    'pipeline_id' => $pipeline->id,
                    'name' => $stage['name'],
                    'color' => $stage['color'] ?? null,
                    'outcome' => $stage['outcome'] ?? PipelineStage::OPEN,
                    'grants_portal' => (bool) ($stage['grants_portal'] ?? false),
                    'position' => $i + 1,
                    'is_active' => true,
                ]);
            }

            if ($isDefault || ! Pipeline::query()->where('is_default', true)->exists()) {
                $this->makeDefault($pipeline);
            }

            return $pipeline->fresh('stages');
        });
    }

    /**
     * `portal_modules` (root docs/30 §3.2) is merged into what the pipeline
     * already says and stored whole; null goes back to the defaults.
     *
     * @param  array{name?: string, position?: int, is_default?: bool, portal_modules?: ?array<string, mixed>}  $attributes
     */
    public function updatePipeline(Pipeline $pipeline, array $attributes): Pipeline
    {
        return DB::transaction(function () use ($pipeline, $attributes) {
            if (array_key_exists('is_default', $attributes)) {
                if ($attributes['is_default']) {
                    $this->makeDefault($pipeline);
                } elseif ($pipeline->is_default) {
                    throw new CrmConflictException(__('crm.default_pipeline_unset'));
                }
            }

            $pipeline->fill(array_intersect_key($attributes, array_flip(['name', 'position', 'proposal_accepted_stage_id'])));

            if (array_key_exists('portal_modules', $attributes)) {
                $pipeline->portal_modules = $attributes['portal_modules'] === null
                    ? null
                    : array_replace(PortalModules::ofPipeline($pipeline), PortalModules::clean($attributes['portal_modules']));
            }

            $pipeline->save();

            return $pipeline->fresh('stages');
        });
    }

    public function retirePipeline(Pipeline $pipeline): Pipeline
    {
        if ($pipeline->is_default) {
            throw new CrmConflictException(__('crm.default_pipeline_retire'));
        }

        $othersActive = Pipeline::query()->where('is_active', true)->whereKeyNot($pipeline->id)->exists();

        if (! $othersActive) {
            throw new CrmConflictException(__('crm.last_active_pipeline'));
        }

        // Its deals keep their stage: they stay readable and editable, and a
        // pipeline can be reactivated. The board simply stops offering it.
        $pipeline->is_active = false;
        $pipeline->save();

        return $pipeline;
    }

    public function reactivatePipeline(Pipeline $pipeline): Pipeline
    {
        $pipeline->is_active = true;
        $pipeline->save();

        return $pipeline;
    }

    /** @param array{name: string, color?: ?string, outcome?: string, grants_portal?: bool, position?: int} $attributes */
    public function createStage(Pipeline $pipeline, array $attributes): PipelineStage
    {
        return PipelineStage::create([
            'pipeline_id' => $pipeline->id,
            'name' => $attributes['name'],
            'color' => $attributes['color'] ?? null,
            'outcome' => $attributes['outcome'] ?? PipelineStage::OPEN,
            'grants_portal' => (bool) ($attributes['grants_portal'] ?? false),
            // Appended rather than colliding: two rows sharing a position sort
            // arbitrarily, and the board would reorder itself between loads.
            'position' => $attributes['position']
                ?? ((int) PipelineStage::query()->where('pipeline_id', $pipeline->id)->max('position')) + 1,
            'is_active' => true,
        ]);
    }

    /** @param array{name?: string, color?: ?string, outcome?: string, grants_portal?: bool} $attributes */
    public function updateStage(PipelineStage $stage, array $attributes): PipelineStage
    {
        // Changing a stage's outcome does not rewrite the deals already in
        // it: `won_at` records when a deal was won, and a tenant correcting a
        // flag has not just won every deal in the column.
        $stage->fill(array_intersect_key($attributes, array_flip(['name', 'color', 'outcome', 'grants_portal'])));
        $stage->save();

        return $stage;
    }

    /**
     * @param  array<int, string>  $orderedIds  every stage of the pipeline, active or not
     */
    public function reorderStages(Pipeline $pipeline, array $orderedIds): Pipeline
    {
        $existing = PipelineStage::query()->where('pipeline_id', $pipeline->id)->pluck('id')->map(fn ($id) => (string) $id)->all();

        $sortedExisting = $existing;
        $sortedGiven = array_map('strval', $orderedIds);
        sort($sortedExisting);
        sort($sortedGiven);

        if ($sortedExisting !== $sortedGiven) {
            throw new CrmConflictException(__('crm.stage_order_mismatch'));
        }

        DB::transaction(function () use ($orderedIds) {
            foreach (array_values($orderedIds) as $i => $id) {
                $stage = PipelineStage::find($id);

                if ($stage->position !== $i + 1) {
                    $stage->position = $i + 1;
                    $stage->save();
                }
            }
        });

        return $pipeline->fresh('stages');
    }

    /**
     * @return int how many deals were moved out of it first
     */
    public function retireStage(PipelineStage $stage, ?PipelineStage $moveTo = null): int
    {
        $othersActive = PipelineStage::query()
            ->where('pipeline_id', $stage->pipeline_id)
            ->where('is_active', true)
            ->whereKeyNot($stage->id)
            ->exists();

        if (! $othersActive) {
            throw new CrmConflictException(__('crm.last_active_stage'));
        }

        $holding = Deal::query()->where('stage_id', $stage->id)->count();

        if ($holding > 0) {
            if ($moveTo === null) {
                throw new CrmConflictException(trans_choice('crm.stage_has_deals', $holding, ['count' => $holding]));
            }

            if ((string) $moveTo->id === (string) $stage->id || ! $moveTo->is_active) {
                throw new CrmConflictException(__('crm.move_target_invalid'));
            }
        }

        return DB::transaction(function () use ($stage, $moveTo, $holding) {
            if ($holding > 0) {
                // One by one, through the use case: every deal gets its
                // history row and its outcome timestamps, and the audit log
                // says who moved it. A bulk UPDATE would skip all three.
                // By id, not by offset: each move takes a row out of the very
                // query being paged, and offset paging would skip every other one.
                Deal::query()->where('stage_id', $stage->id)->lazyById(200)
                    ->each(fn (Deal $deal) => $this->move->execute($deal, $moveTo));
            }

            $stage->is_active = false;
            $stage->save();

            return $holding;
        });
    }

    public function reactivateStage(PipelineStage $stage): PipelineStage
    {
        $stage->is_active = true;
        $stage->save();

        return $stage;
    }

    private function makeDefault(Pipeline $pipeline): void
    {
        // Model by model, not a bulk update: the audit trail records which
        // pipeline stopped being the default as well as which one became it.
        Pipeline::query()->where('is_default', true)->whereKeyNot($pipeline->id)->get()
            ->each(function (Pipeline $other) {
                $other->is_default = false;
                $other->save();
            });

        $pipeline->is_default = true;
        $pipeline->is_active = true;
        $pipeline->save();
    }
}
