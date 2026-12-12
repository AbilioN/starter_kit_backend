<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A named furniture arrangement of a space — "Banquet, 120 at round tables",
 * "Ceremony, 150 chairs in rows" (root docs/28 §6). A template: booking one
 * copies its document into the event, so editing it never changes an event
 * already planned.
 *
 * Its document lives in `plan_documents`; this row carries what lists need
 * (capacity, element count, extras) and is what the audit log records on a
 * save, so the document itself never reaches `audit_logs`.
 */
class SpaceLayout extends Model
{
    use HasAuditLog, HasUuids;

    protected $fillable = [
        'resource_id', 'name', 'current_version', 'structure_version',
        'capacity_seated', 'capacity_standing', 'element_count', 'extras_total',
        'position', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'current_version' => 'integer',
            'structure_version' => 'integer',
            'capacity_seated' => 'integer',
            'capacity_standing' => 'integer',
            'element_count' => 'integer',
            'extras_total' => 'decimal:2',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return (string) ($this->name ?? $this->id);
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }

    /** The room changed since this arrangement was last saved against it. */
    public function isStale(): bool
    {
        $current = (int) ($this->resource?->structure_version ?? 0);

        return $this->current_version > 0 && $this->structure_version < $current;
    }
}
