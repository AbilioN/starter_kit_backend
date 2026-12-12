<?php

namespace App\Models;

use App\Helpers\Settings;
use App\Traits\HasAuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A deal's proposal, which is also its contract (root docs/32 §2): lines,
 * totals, payment terms and the terms text. Accepting it is signing it.
 *
 * Only a draft is edited. A sent proposal is changed by a new version with
 * the same number. "Expired" is not stored: a sent proposal whose
 * `valid_until` is before today in the tenant's time zone reads as expired
 * (effectiveState()). Audited.
 */
class Proposal extends Model
{
    use HasAuditLog, HasUuids;

    public const DRAFT = 'draft';

    public const SENT = 'sent';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    /** Never stored: what a sent proposal past its date reads as. */
    public const EXPIRED = 'expired';

    protected $fillable = [
        'deal_id', 'number', 'version', 'title', 'state', 'locale', 'currency', 'valid_until',
        'resource_id', 'starts_on', 'ends_on', 'booking_id', 'guests_estimate',
        'subtotal', 'discount_total', 'tax_rate', 'tax_total', 'total',
        'payment_terms', 'terms', 'pdf_file_id', 'pdf_sha256', 'signed_pdf_file_id',
        'sent_at', 'accepted_at', 'declined_at', 'decline_reason', 'withdrawn_at', 'created_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'valid_until' => 'date',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'guests_estimate' => 'integer',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'payment_terms' => 'array',
            'sent_at' => 'datetime',
            'accepted_at' => 'datetime',
            'declined_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return $this->number.' v'.$this->version;
    }

    /** The state the screens show: a sent proposal past its date reads as expired. */
    public function effectiveState(): string
    {
        if ($this->state === self::SENT && $this->isPastValidity()) {
            return self::EXPIRED;
        }

        return $this->state;
    }

    public function isPastValidity(): bool
    {
        return $this->valid_until !== null && $this->valid_until->toDateString() < self::today()->toDateString();
    }

    /** Today in the tenant's time zone. */
    public static function today(): CarbonImmutable
    {
        $zone = (string) (Settings::get('app.timezone') ?: config('app.timezone', 'UTC'));

        try {
            return CarbonImmutable::now($zone)->startOfDay();
        } catch (\Throwable) {
            return CarbonImmutable::now('UTC')->startOfDay();
        }
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(ResourceBooking::class, 'booking_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ProposalLine::class)->orderBy('position');
    }

    public function acceptance(): HasOne
    {
        return $this->hasOne(ProposalAcceptance::class);
    }
}
