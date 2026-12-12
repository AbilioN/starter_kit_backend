<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Anything a tenant books (root docs/28 §3). A `space` has a floor plan: its
 * structure is the plan document owned by this row (`structure_version`),
 * and its layouts are named furniture arrangements drawn over it.
 *
 * Retired (`is_active = false`), never deleted.
 */
class Resource extends Model
{
    use HasAuditLog, HasUuids;

    public const SPACE = 'space';

    public const ITEM = 'item';

    public const KINDS = [self::SPACE, self::ITEM];

    public const BOOKING_UNITS = ['day', 'range'];

    protected $fillable = [
        'name', 'kind', 'description', 'booking_unit',
        'buffer_before_minutes', 'buffer_after_minutes', 'default_hold_days',
        'area_m2', 'structure_version', 'position', 'is_active',
        'customer_can_rearrange',
    ];

    protected function casts(): array
    {
        return [
            'buffer_before_minutes' => 'integer',
            'buffer_after_minutes' => 'integer',
            'default_hold_days' => 'integer',
            'area_m2' => 'decimal:2',
            'structure_version' => 'integer',
            'position' => 'integer',
            'is_active' => 'boolean',
            // An adaptable space (root docs/29 §5.5): a client may move, add
            // and remove furniture in their own event's plan.
            'customer_can_rearrange' => 'boolean',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return (string) ($this->name ?? $this->id);
    }

    public function layouts(): HasMany
    {
        return $this->hasMany(SpaceLayout::class)->orderBy('position')->orderBy('created_at');
    }
}
