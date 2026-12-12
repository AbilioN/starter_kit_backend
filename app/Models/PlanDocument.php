<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One saved version of a floor plan (root docs/28 §6): a space's structure,
 * a layout, or (later) an event's plan. Append-only; a save writes a new row.
 *
 * Deliberately NOT audited row by row, and `document` is hidden: a 300 KB
 * plan copied into the immutable `audit_logs` on every save could never be
 * cleaned. The owner row's update (version + summary) is the audit entry.
 */
class PlanDocument extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['owner_type', 'owner_id', 'version', 'schema', 'document', 'summary', 'created_by_admin_id'];

    protected $hidden = ['document'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'schema' => 'integer',
            'document' => 'array',
            'summary' => 'array',
        ];
    }

    public function author(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }
}
