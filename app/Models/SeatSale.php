<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Seats sold to one buyer at the box office (root docs/28 §14). The buyer is
 * a contact, so the sale is part of that person's history in the CRM.
 *
 * Payment is recorded by hand. A cancelled sale frees its seats and stays,
 * never deleted; its lines keep the labels and prices it was sold at.
 */
class SeatSale extends Model
{
    use HasAuditLog, HasUuids;

    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'event_plan_id', 'contact_id', 'seat_count', 'total', 'currency',
        'payment_state', 'paid_at', 'cancelled_at', 'note', 'created_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'seat_count' => 'integer',
            'total' => 'decimal:2',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(EventPlan::class, 'event_plan_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SeatSaleLine::class, 'sale_id');
    }
}
