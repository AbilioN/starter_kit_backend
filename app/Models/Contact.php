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

    public const SOURCES = ['manual', 'import', 'platform', 'api'];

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
        ];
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
