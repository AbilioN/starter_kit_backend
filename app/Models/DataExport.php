<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One password-protected copy of tenant data (CRM roadmap 3.2).
 *
 * The password is never on this row, nor anywhere else at rest: it travels
 * only inside the encrypted payload of the jobs that build the file.
 */
class DataExport extends Model
{
    use HasUuids;

    public const QUEUED = 'queued';
    public const BUILDING = 'building';
    public const READY = 'ready';
    public const FAILED = 'failed';
    public const EXPIRED = 'expired';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'columns' => 'array',
            'filters' => 'array',
            'cursor' => 'array',
            'row_count' => 'integer',
            'withheld_count' => 'integer',
            'size_bytes' => 'integer',
            'download_count' => 'integer',
            'expires_at' => 'datetime',
            'last_downloaded_at' => 'datetime',
        ];
    }
}
