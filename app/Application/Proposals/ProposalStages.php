<?php

namespace App\Application\Proposals;

use App\Models\Pipeline;
use App\Models\PipelineStage;

/**
 * Where a deal goes when its proposal is accepted (root docs/32 §4.4): the
 * pipeline's `proposal_accepted_stage_id` while it names one of its active
 * stages; otherwise the first active stage that grants the portal, else the
 * first active won stage, else nowhere (the deal stays).
 */
class ProposalStages
{
    public function acceptedStage(?Pipeline $pipeline): ?PipelineStage
    {
        if ($pipeline === null) {
            return null;
        }

        $stages = PipelineStage::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('is_active', true)
            ->orderBy('position')
            ->get();

        return $stages->first(fn (PipelineStage $s) => (string) $s->id === (string) $pipeline->proposal_accepted_stage_id)
            ?? $stages->first(fn (PipelineStage $s) => (bool) $s->grants_portal)
            ?? $stages->first(fn (PipelineStage $s) => $s->outcome === PipelineStage::WON);
    }

    /** @return array{id: string, name: string}|null as the pipeline editor shows it */
    public function present(Pipeline $pipeline): ?array
    {
        $stage = $this->acceptedStage($pipeline);

        return $stage === null ? null : ['id' => (string) $stage->id, 'name' => $stage->name];
    }
}
