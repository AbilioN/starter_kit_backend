<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The business as the platform's directory shows it (root docs/29 §5.6).
 * One row per tenant. Logo and colour are the tenant theme's, never copied
 * here, so changing the theme cannot leave the directory with an old logo.
 */
class PlatformProfile extends Model
{
    use HasAuditLog, HasUuids;

    protected $table = 'platform_profile';

    /** Suggestions the panel offers; `kind` stays free text. */
    public const KIND_SUGGESTIONS = ['weddings', 'corporate_events', 'concerts', 'venues', 'other'];

    protected $fillable = ['listed', 'name', 'kind', 'description', 'city', 'published_at', 'updated_by_admin_id'];

    protected function casts(): array
    {
        return [
            'listed' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return 'public profile';
    }
}
