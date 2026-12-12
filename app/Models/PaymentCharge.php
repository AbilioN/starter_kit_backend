<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One line a client owes for an event (root docs/31 §4.1): a deposit, an
 * instalment, the balance. Paid in the portal (simulated) or marked paid by
 * staff; never deleted — a pending one is cancelled, a paid one may be set
 * back to pending by staff. Audited.
 *
 * "Overdue" is not stored: pending with a due date before today in the
 * tenant's time zone, computed on read (ChargePresenter).
 */
class PaymentCharge extends Model
{
    use HasAuditLog, HasUuids;

    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    public const VIA_PORTAL = 'portal';

    public const VIA_MANUAL = 'manual';

    protected $fillable = [
        'booking_id', 'description', 'amount', 'currency', 'due_on', 'state',
        'paid_at', 'paid_via', 'reference', 'position', 'created_by_admin_id', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'due_on' => 'date',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'position' => 'integer',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return (string) $this->description;
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(ResourceBooking::class, 'booking_id');
    }

    /** Every try to pay it, oldest first. */
    public function attempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class, 'charge_id')->orderBy('created_at')->orderBy('id');
    }
}
