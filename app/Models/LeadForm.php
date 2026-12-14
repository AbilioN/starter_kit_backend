<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A form a tenant puts on its own website (root docs/35). A submission opens
 * a contact and a deal, exactly like an inquiry from the platform.
 *
 * `fields` is a list of `{ key, required, label? }`: a built-in key
 * (LeadFormFields::BUILT_IN) or `deals.cf_<n>` / `contacts.cf_<n>`. `texts`
 * holds the tenant's wording; a blank one falls back to the default in the
 * form's language.
 */
class LeadForm extends Model
{
    use HasAuditLog, HasUuids, SoftDeletes;

    protected $fillable = [
        'name', 'locale', 'is_active', 'pipeline_id', 'assigned_admin_id',
        'notify_by_email', 'fields', 'texts', 'redirect_url', 'created_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'notify_by_email' => 'boolean',
            'fields' => 'array',
            'texts' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $form) {
            $form->public_key ??= self::newPublicKey();
        });
    }

    /** 24 characters from a 62-letter alphabet: about 143 bits, never guessed. */
    public static function newPublicKey(): string
    {
        return Str::random(24);
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(LeadSubmission::class);
    }
}
