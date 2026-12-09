<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One spreadsheet on its way into the product (CRM roadmap 3.1).
 *
 * Not audited through HasAuditLog: the row changes on every chunk, and the
 * audit log would fill with progress counters. The import writes its own
 * entries at the moments that matter — completed, undone.
 */
class DataImport extends Model
{
    use HasUuids;

    public const ANALYSING = 'analysing';
    public const MAPPING = 'mapping';
    public const VALIDATING = 'validating';
    public const VALIDATED = 'validated';
    public const IMPORTING = 'importing';
    public const COMPLETED = 'completed';
    public const UNDOING = 'undoing';
    public const UNDONE = 'undone';
    public const FAILED = 'failed';
    public const EXPIRED = 'expired';

    /** States in which a job is expected to be moving the row along. */
    public const WORKING = [self::ANALYSING, self::VALIDATING, self::IMPORTING, self::UNDOING];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'columns' => 'array',
            'sample' => 'array',
            'mapping' => 'array',
            'options' => 'array',
            'warnings' => 'array',
            'undo_summary' => 'array',
            'total_rows' => 'integer',
            'processed_rows' => 'integer',
            'valid_count' => 'integer',
            'error_count' => 'integer',
            'created_count' => 'integer',
            'validated_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'undone_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DataImportLine::class, 'import_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'undone_by_admin_id');
    }
}
