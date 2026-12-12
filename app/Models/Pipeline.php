<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sequence of stages a deal moves through — the tenant's own words.
 * Retired (`is_active = false`), never deleted: deals hold a foreign key.
 */
class Pipeline extends Model
{
    use HasAuditLog, HasUuids;

    protected $fillable = ['name', 'position', 'is_default', 'is_active', 'portal_modules', 'proposal_accepted_stage_id'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            // What a client gets in the portal (root docs/30 §3.2); read only
            // through PortalModules.
            'portal_modules' => 'array',
        ];
    }

    public function stages(): HasMany
    {
        return $this->hasMany(PipelineStage::class)->orderBy('position');
    }

    /** The first active stage: where a new deal lands when none is named. */
    public function entryStage(): ?PipelineStage
    {
        return $this->stages()->where('is_active', true)->where('outcome', PipelineStage::OPEN)->first()
            ?? $this->stages()->where('is_active', true)->first();
    }
}
