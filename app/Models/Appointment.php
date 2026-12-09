<?php

namespace App\Models;

use App\Models\Concerns\HasTenantFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Appointment extends Model
{

    /**
     * Every status change writes a history row, wherever it came from.
     *
     * A model event rather than a call in the three places that currently
     * write the column: `store`, `update` and `changeStatus` today, and
     * whatever a later feature adds. A timeline with a gap is worse than no
     * timeline, because it is read as "nothing happened".
     *
     * The label is COPIED rather than joined at read time. A tenant renames a
     * status and the history must keep saying what it said when it happened.
     */
    protected static function booted(): void
    {
        // `created` and `updated` separately, NOT `saved`.
        //
        // `wasRecentlyCreated` stays true for the whole life of the instance,
        // so a `saved` hook guarding on it wrote an opening row again on every
        // later update of the same object — and `wasChanged()` is only
        // meaningful on an update anyway.
        static::created(fn (self $a) => $a->recordStatusTransition(null));

        static::updated(function (self $a) {
            if (! $a->wasChanged('appointment_status_id')) {
                // Otherwise a timeline fills with rows saying nothing changed
                // and the one row that matters becomes hard to find.
                return;
            }

            // Still the pre-save value here: Laravel fires the event before
            // syncOriginal().
            $a->recordStatusTransition($a->getOriginal('appointment_status_id'));
        });
    }

    /**
     * One history row for one transition.
     *
     * The label is COPIED rather than joined at read time, because a tenant
     * renames a status afterwards and a timeline that silently rewrites its
     * own past to match today's vocabulary answers the wrong question.
     */
    private function recordStatusTransition(?string $fromId): void
    {
        $to = $this->appointment_status_id;

        if ($to === null) {
            return;
        }

        \Illuminate\Support\Facades\DB::table('appointment_status_history')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'appointment_id' => $this->id,
            'from_status_id' => $fromId,
            'to_status_id' => $to,
            'from_label' => $fromId === null ? null : AppointmentStatus::find($fromId)?->label,
            'to_label' => AppointmentStatus::find($to)?->label ?? '(unknown)',
            // Null when nobody is signed in — a scheduled sweep or an import
            // moves rows too, and a false actor is worse than none.
            'changed_by_admin_id' => \Illuminate\Support\Facades\Auth::id(),
            'created_at' => now(),
        ]);
    }
    // HasTenantFields hides every cf_* column from serialisation. It ships
    // with the models rather than with the read path, because this controller
    // returns the raw model as `data` from three methods — so the columns must
    // never be visible in the window between the reconciler creating them and
    // the projector existing.
    use HasTenantFields, HasUuids, SoftDeletes;

    protected $fillable = [
        'subject_type', 'subject_id',
        'appointment_type_id', 'appointment_status_id',
        'title', 'description',
        'starts_at', 'ends_at', 'all_day',
        'assigned_admin_id', 'created_by_admin_id',
        'location_address', 'location_postcode', 'location_city',
        'location_lat', 'location_lng',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'all_day' => 'boolean',
            'location_lat' => 'float',
            'location_lng' => 'float',
            'metadata' => 'array',
        ];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(AppointmentType::class, 'appointment_type_id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(AppointmentStatus::class, 'appointment_status_id');
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'assigned_admin_id');
    }

    /** Whatever this appointment is about — a client, an order, a patient. */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Everything that touches a window, including the things that started
     * before it and are still running.
     *
     * Written as an overlap rather than `starts_at BETWEEN`, because a two-day
     * appointment must appear on its second day too — the case a
     * one-column-per-appointment design has to expand rows in PHP to fake.
     */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): Builder
    {
        return $query->where('starts_at', '<', $to)->where('ends_at', '>', $from);
    }

    public function scopeRoutable(Builder $query): Builder
    {
        return $query->whereNotNull('location_lat')->whereNotNull('location_lng');
    }
}
