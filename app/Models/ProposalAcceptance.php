<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The evidence of a signature (root docs/32 §1.2): who accepted, when, from
 * where, and the SHA-256 of the exact document they were shown. Append-only
 * — written once, never updated, never deleted — so it is not audited (it is
 * itself the record) and refuses anything but an insert.
 *
 * `via` is `portal` when the person accepted it there, `staff` when staff
 * recorded an acceptance made on paper or by phone.
 */
class ProposalAcceptance extends Model
{
    use HasUuids;

    public const VIA_PORTAL = 'portal';

    public const VIA_STAFF = 'staff';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'proposal_id', 'signer_name', 'via', 'platform_account_id', 'admin_id', 'note', 'ip', 'user_agent', 'document_sha256',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('An acceptance is never changed.'));
        static::deleting(fn () => throw new \LogicException('An acceptance is never deleted.'));
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }
}
