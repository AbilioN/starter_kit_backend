<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A booking's own floor plan, copied from a layout (root docs/28 §6): edited
 * for this event only, never changing the template.
 *
 * The document is in `plan_documents` (owner `event`). This row carries what
 * the audit log may hold: versions, capacity, extras, and COUNTS of guests,
 * seated and sold — never the guests themselves (§9).
 */
class EventPlan extends Model
{
    use HasAuditLog, HasUuids;

    protected $fillable = [
        'booking_id', 'source_layout_id', 'source_layout_version', 'current_version',
        'structure_version', 'capacity_seated', 'capacity_standing', 'extras_total',
        'sells_seats', 'currency', 'guest_count', 'seated_count', 'sold_count',
    ];

    protected function casts(): array
    {
        return [
            'source_layout_version' => 'integer',
            'current_version' => 'integer',
            'structure_version' => 'integer',
            'capacity_seated' => 'integer',
            'capacity_standing' => 'integer',
            'extras_total' => 'decimal:2',
            'sells_seats' => 'boolean',
            'guest_count' => 'integer',
            'seated_count' => 'integer',
            'sold_count' => 'integer',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(ResourceBooking::class, 'booking_id');
    }

    public function guests(): HasMany
    {
        return $this->hasMany(EventGuest::class)->orderBy('group_label')->orderBy('name');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(SeatAssignment::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(EventSeatPrice::class)->orderBy('section');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(SeatSale::class)->orderByDesc('created_at');
    }

    /** Recount what the audit log records of guests and sales. */
    public function refreshCounts(): void
    {
        $this->update([
            'guest_count' => $this->guests()->count(),
            'seated_count' => $this->assignments()->whereNotNull('guest_id')->count(),
            'sold_count' => $this->assignments()->whereNotNull('sale_id')->count(),
        ]);
    }
}
