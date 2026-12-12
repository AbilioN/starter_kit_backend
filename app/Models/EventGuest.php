<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Someone invited to an event, to be seated (root docs/28 §9).
 *
 * Third parties' personal data, and an allergy is health data. So:
 * deliberately NO HasAuditLog — the immutable audit log would keep their
 * names forever; the event plan's counts are what is audited instead — and
 * the allergy note is encrypted and shown only to whoever may edit the event.
 */
class EventGuest extends Model
{
    use HasUuids;

    public const RSVP = ['pending', 'yes', 'no'];

    /** The fixed tags (§9): a seating plan needs these, and nothing free-form. */
    public const TAGS = ['child', 'vegetarian', 'vegan', 'accessible_seat', 'high_chair'];

    protected $fillable = ['event_plan_id', 'name', 'group_label', 'tags', 'allergy_note', 'rsvp', 'contact_id', 'created_via'];

    protected $hidden = ['allergy_note'];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'allergy_note' => 'encrypted',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(EventPlan::class, 'event_plan_id');
    }

    public function assignment(): HasOne
    {
        return $this->hasOne(SeatAssignment::class, 'guest_id');
    }
}
