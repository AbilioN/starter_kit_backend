<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One try to pay a charge (root docs/31 §4.1): the trail. Append-only —
 * written once, never updated, never deleted — so it is not audited (it is
 * itself the record) and refuses anything but an insert.
 *
 * `provider` is `simulated` for a payment in the portal and `manual` for
 * one staff marked paid by hand (shown as "Simulated" and "Marked by hand").
 */
class PaymentAttempt extends Model
{
    use HasUuids;

    public const SIMULATED = 'simulated';

    public const MANUAL = 'manual';

    public const BY_CLIENT = 'client';

    public const BY_ADMIN = 'admin';

    public const UPDATED_AT = null;

    /** `created_at` keeps microseconds, so attempts in one second keep their order. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['charge_id', 'provider', 'outcome', 'reference', 'amount', 'by', 'actor_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('A payment attempt is never changed.'));
        static::deleting(fn () => throw new \LogicException('A payment attempt is never deleted.'));
    }

    public function charge(): BelongsTo
    {
        return $this->belongsTo(PaymentCharge::class, 'charge_id');
    }
}
