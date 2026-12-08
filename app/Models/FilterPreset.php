<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A screen's filter under a name — "Today's no-shows" — kept for one admin or
 * published to everyone (CRM roadmap 2.2).
 *
 * `filters` holds query parameters, never results. Applying a preset runs the
 * query again under the reader's own row and column rules.
 */
class FilterPreset extends Model
{
    use HasUuids;

    protected $fillable = ['screen', 'name', 'filters', 'is_shared', 'created_by_admin_id'];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'is_shared' => 'boolean',
        ];
    }
}
