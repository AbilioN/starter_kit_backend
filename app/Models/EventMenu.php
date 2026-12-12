<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One event's menu (root docs/30 §4.2, §4.4): which menus are offered, until
 * when the client may change it, what was chosen, and where it stands —
 * draft, submitted (waiting for the business), approved. Versioned like a
 * plan: every write sends the version it read.
 *
 * Audited: it says what the business agreed to serve. The guests' own dishes
 * (EventGuestChoice) are not, as guests are not.
 */
class EventMenu extends Model
{
    use HasAuditLog, HasUuids;

    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    protected $fillable = [
        'booking_id', 'offered_menu_ids', 'closes_at', 'menu_id', 'child_menu_id', 'state', 'version',
        'submitted_at', 'approved_at', 'approved_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'offered_menu_ids' => 'array',
            'closes_at' => 'datetime',
            'version' => 'integer',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return 'menu of '.($this->booking?->title ?? $this->booking_id);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(ResourceBooking::class, 'booking_id');
    }

    public function choices(): HasMany
    {
        return $this->hasMany(EventMenuChoice::class);
    }
}
