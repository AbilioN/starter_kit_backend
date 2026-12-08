<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A write the AI proposed and a person has yet to confirm. See the migration.
 */
class AgentAction extends Model
{
    use HasUuids;

    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const CANCELLED = 'cancelled';
    public const FAILED = 'failed';
    public const EXPIRED = 'expired';

    protected $fillable = [
        'chat_id',
        'openai_request_id',
        'actor_id',
        'tool',
        'arguments',
        'summary',
        'status',
        'result',
        'error',
        'expires_at',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'summary' => 'array',
            'result' => 'array',
            'expires_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /** Pending and past its deadline: shown as expired, never performed. */
    public function hasExpired(): bool
    {
        return $this->status === self::PENDING && $this->expires_at->isPast();
    }
}
