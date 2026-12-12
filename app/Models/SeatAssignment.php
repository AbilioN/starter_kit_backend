<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One occupied seat of an event (root docs/28 §9 and §14): by a guest, by a
 * sale, or by a sale whose holder has been named. One row per seat — the
 * unique index on (event_plan_id, seat_id) is what a race hits last.
 * Not audited: it names guests; the plan's counts are audited instead.
 */
class SeatAssignment extends Model
{
    use HasUuids;

    protected $fillable = ['event_plan_id', 'seat_id', 'guest_id', 'sale_id'];

    public function guest(): BelongsTo
    {
        return $this->belongsTo(EventGuest::class, 'guest_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(SeatSale::class, 'sale_id');
    }
}
