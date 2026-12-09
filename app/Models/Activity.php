<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry on a contact's timeline: a call, an e-mail, a meeting, a note,
 * or a message in the customer conversation.
 *
 * Readable by whoever can read its contact. Changed or deleted only by the
 * person who logged it; a `message` is the conversation itself and is never
 * edited.
 */
class Activity extends Model
{
    use HasAuditLog, HasUuids;

    public const KINDS = ['call', 'email', 'meeting', 'note', 'message'];

    /** The kinds a person logs from the panel. `message` arrives through a channel. */
    public const LOGGABLE_KINDS = ['call', 'email', 'meeting', 'note'];

    public const DIRECTIONS = ['in', 'out'];

    protected $fillable = [
        'contact_id', 'deal_id', 'kind', 'direction', 'occurred_at',
        'duration_seconds', 'subject', 'body', 'outcome', 'admin_id', 'via',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'duration_seconds' => 'integer',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return $this->kind.' '.$this->id;
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
