<?php

namespace App\Application\UseCases\Crm;

use App\Domain\Exceptions\CrmConflictException;
use App\Models\Deal;
use App\Models\PipelineStage;
use Illuminate\Support\Facades\DB;

/**
 * The one way a deal changes stage — from the board, the edit form, or a
 * stage being retired.
 *
 * The stage decides the pipeline, so moving a deal from "Weddings" to
 * "Corporate events" is choosing a stage of the other pipeline. The stage's
 * `outcome` decides the timestamps: `won_at` and `lost_at` say what is true
 * NOW, so a deal reopened after being lost loses its `lost_at`, and "won this
 * month" stays a query on one column. The history row is written by the
 * model, whatever path moved it.
 *
 * Entering a stage with `grants_portal` is the match (root docs/29 §5.4),
 * made by the model's own hook — inside this save's transaction, so the
 * stage change, its history row, the new user and the outbox row commit
 * together or not at all.
 */
class MoveDealToStageUseCase
{
    public function execute(Deal $deal, PipelineStage $stage, ?string $lostReason = null): Deal
    {
        if (! $stage->is_active || ! $stage->pipeline?->is_active) {
            throw new CrmConflictException(__('crm.inactive_stage'));
        }

        if ((string) $deal->stage_id === (string) $stage->id) {
            if ($stage->outcome === PipelineStage::LOST && $lostReason !== null) {
                $deal->lost_reason = $lostReason;
                $deal->save();
            }

            return $deal;
        }

        $deal->pipeline_id = $stage->pipeline_id;
        $deal->stage_id = $stage->id;
        $deal->stage_changed_at = now();

        match ($stage->outcome) {
            PipelineStage::WON => $this->outcome($deal, wonAt: $deal->won_at ?? now(), lostAt: null, reason: null),
            PipelineStage::LOST => $this->outcome($deal, wonAt: null, lostAt: now(), reason: $lostReason),
            default => $this->outcome($deal, wonAt: null, lostAt: null, reason: null),
        };

        DB::transaction(fn () => $deal->save());

        return $deal;
    }

    /**
     * The fields a new deal gets from the stage it starts in — the same rule,
     * for a deal that has no previous stage.
     *
     * @return array<string, mixed>
     */
    public function initialState(PipelineStage $stage): array
    {
        if (! $stage->is_active || ! $stage->pipeline?->is_active) {
            throw new CrmConflictException(__('crm.inactive_stage'));
        }

        return [
            'pipeline_id' => $stage->pipeline_id,
            'stage_id' => $stage->id,
            'stage_changed_at' => now(),
            'won_at' => $stage->outcome === PipelineStage::WON ? now() : null,
            'lost_at' => $stage->outcome === PipelineStage::LOST ? now() : null,
        ];
    }

    private function outcome(Deal $deal, mixed $wonAt, mixed $lostAt, ?string $reason): void
    {
        $deal->won_at = $wonAt;
        $deal->lost_at = $lostAt;
        $deal->lost_reason = $reason;
    }
}
