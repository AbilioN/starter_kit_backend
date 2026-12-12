<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One event for the platform, waiting to be delivered or already delivered
 * (root docs/29 §5.3). Written only through PlatformOutbox::record(), inside
 * the transaction of the change it announces.
 *
 * Not audited: the change itself is (a contact, a user, a profile); this row
 * is its delivery receipt, and the audit log is not a queue.
 */
class PlatformOutboxEvent extends Model
{
    use HasUuids;

    protected $table = 'platform_outbox';

    public const UPDATED_AT = null;

    protected $fillable = ['type', 'payload', 'attempts', 'next_attempt_at', 'sent_at', 'last_error'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
            'next_attempt_at' => 'datetime',
        ];
    }

    /** Rows not yet done whose next attempt is due. */
    public function scopeDue(Builder $query): Builder
    {
        return $query->whereNull('sent_at')
            ->where(fn (Builder $q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));
    }
}
