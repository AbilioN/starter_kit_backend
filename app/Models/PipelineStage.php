<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stage of a pipeline. Its name and colour are the tenant's; `outcome`
 * and `grants_portal` are frozen in MEANING and declared by the tenant — the
 * code reads them, the tenant decides which stage carries them.
 */
class PipelineStage extends Model
{
    use HasAuditLog, HasUuids;

    public const OPEN = 'open';

    public const WON = 'won';

    public const LOST = 'lost';

    public const OUTCOMES = [self::OPEN, self::WON, self::LOST];

    protected $fillable = ['pipeline_id', 'name', 'position', 'color', 'outcome', 'grants_portal', 'is_active'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'grants_portal' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }
}
