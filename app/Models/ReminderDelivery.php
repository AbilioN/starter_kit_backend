<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One reminder that went out (root docs/33 §3): unique per (kind, subject,
 * occurrence). Written only by ReminderLedger; no address, no text.
 */
class ReminderDelivery extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const CONTACT = 'contact';

    public const ADMIN = 'admin';

    protected $fillable = ['kind', 'subject_id', 'occurrence', 'recipient_type', 'recipient_id', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
