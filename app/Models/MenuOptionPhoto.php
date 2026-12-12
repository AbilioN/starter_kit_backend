<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One photo of a dish (root docs/31 §3), a file on the public disk under
 * `menus/<tenant subdomain>/`. Part of the catalogue, so audited like it.
 */
class MenuOptionPhoto extends Model
{
    use HasAuditLog, HasUuids;

    /** How many photos one dish may have. */
    public const MAX_PER_OPTION = 6;

    public const UPDATED_AT = null;

    protected $fillable = ['option_id', 'path', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    protected function getModelIdentifier(): string
    {
        return basename((string) $this->path);
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(MenuOption::class, 'option_id');
    }
}
