<?php

namespace App\Models;

use App\Models\Concerns\HasTenantFields;
use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Anyone the business has a relationship with — not, by itself, someone who
 * can log in (root `docs/27-contacts-deals-and-the-platform.md` §3).
 *
 * HasTenantFields hides every cf_* column from serialisation; read them only
 * through ProjectCustomFieldsUseCase, which applies the row and column rules.
 */
class Contact extends Model
{
    use HasAuditLog, HasTenantFields, HasUuids, SoftDeletes;

    public const SOURCES = ['manual', 'import', 'platform', 'api', 'form'];

    protected $fillable = [
        'name', 'email', 'phone', 'organization', 'locale',
        'source',
        'assigned_admin_id', 'created_by_admin_id',
        'consent_given_at', 'consent_source',
    ];

    protected function casts(): array
    {
        return [
            'consent_given_at' => 'datetime',
            'portal_invited_at' => 'datetime',
            'portal_ended_at' => 'datetime',
        ];
    }

    /**
     * Where this person stands with the customer portal (root docs/29 §5.4):
     * `ended` once access was ended on purpose, `client` with a user and
     * access, `linked` with a platform account but no match yet, `invited`
     * with an invitation sent and not accepted, `none` otherwise.
     *
     * `platform_account_id`, `user_id` and the two `portal_*` stamps are
     * deliberately not fillable: only the platform use cases set them.
     */
    public function portalStatus(): string
    {
        return match (true) {
            $this->user_id !== null && $this->portal_ended_at !== null => 'ended',
            $this->user_id !== null => 'client',
            $this->platform_account_id !== null => 'linked',
            $this->portal_invited_at !== null => 'invited',
            default => 'none',
        };
    }

    /** True while the person can use the portal. */
    public function hasPortalAccess(): bool
    {
        return $this->user_id !== null && $this->portal_ended_at === null;
    }

    /**
     * Digits and one leading +, so the same number typed three ways is one
     * value — and a search can find it whichever way it is typed next.
     */
    public static function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $trimmed = trim($phone);
        $digits = preg_replace('/\D+/', '', $trimmed);

        if ($digits === '' || $digits === null) {
            return null;
        }

        return (str_starts_with($trimmed, '+') ? '+' : '').$digits;
    }

    public function setPhoneAttribute(?string $value): void
    {
        $this->attributes['phone'] = self::normalizePhone($value);
    }

    public function setEmailAttribute(?string $value): void
    {
        $value = $value === null ? null : trim($value);
        $this->attributes['email'] = $value === '' || $value === null ? null : mb_strtolower($value);
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'assigned_admin_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
