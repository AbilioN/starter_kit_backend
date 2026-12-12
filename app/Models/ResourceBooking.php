<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A resource taken for a date range (root docs/28 §3): for a deal, or — with
 * no deal — for the tenant's own event. Every state change is audited.
 *
 * Booked only through BookResourceUseCase and changed only through
 * ChangeBookingStateUseCase: both lock the resource's row before checking
 * for an overlap, which is what keeps one Saturday from being sold twice.
 */
class ResourceBooking extends Model
{
    use HasAuditLog, HasUuids;

    public const HELD = 'held';

    public const CONFIRMED = 'confirmed';

    public const RELEASED = 'released';

    protected $fillable = [
        'resource_id', 'deal_id', 'title', 'starts_at', 'ends_at', 'state',
        'hold_expires_at', 'created_by_admin_id', 'released_at', 'release_reason', 'portal_modules',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'hold_expires_at' => 'datetime',
            'released_at' => 'datetime',
            // This event's override of its pipeline's portal modules (root
            // docs/30 §3.2); read only through PortalModules.
            'portal_modules' => 'array',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return (string) ($this->title ?? $this->id);
    }

    /**
     * The bookings that take their dates NOW: confirmed ones, and holds not
     * yet expired. A lapsed hold stops blocking at its expiry whether or not
     * the scheduler has been round to mark it released — a machine that was
     * off at that moment must not keep a date taken.
     */
    public function scopeBlocking(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('state', self::CONFIRMED)
                ->orWhere(fn (Builder $held) => $held->where('state', self::HELD)->where('hold_expires_at', '>', now()));
        });
    }

    /** What the screens call the state: a hold past its expiry reads as released. */
    public function effectiveState(): string
    {
        if ($this->state === self::HELD && $this->hold_expires_at !== null && $this->hold_expires_at->isPast()) {
            return self::RELEASED;
        }

        return $this->state;
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class)->withTrashed();
    }

    /** Its charges (root docs/31 §4), cancelled ones included, in order. */
    public function charges(): HasMany
    {
        return $this->hasMany(PaymentCharge::class, 'booking_id')->orderBy('position')->orderBy('due_on')->orderBy('created_at');
    }

    public function plan(): HasOne
    {
        return $this->hasOne(EventPlan::class, 'booking_id');
    }

    public function menu(): HasOne
    {
        return $this->hasOne(EventMenu::class, 'booking_id');
    }
}
