<?php

namespace App\Models;

use App\Application\Services\TranslatedText;
use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One dish of a course (root docs/30 §4.1), with its diet tags and
 * allergens (fixed keys, Menu::TAGS and Menu::ALLERGENS) and an optional
 * supplement per person, and up to six photos (root docs/31 §3).
 */
class MenuOption extends Model
{
    use HasAuditLog, HasUuids;

    protected $fillable = ['group_id', 'names', 'descriptions', 'tags', 'allergens', 'extra_price', 'is_active', 'position'];

    protected function casts(): array
    {
        return [
            'names' => 'array',
            'descriptions' => 'array',
            'tags' => 'array',
            'allergens' => 'array',
            'extra_price' => 'decimal:2',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return (string) TranslatedText::pick($this->names, app()->getLocale());
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(MenuGroup::class, 'group_id');
    }

    /** Its photos, in the order the tenant set. */
    public function photos(): HasMany
    {
        return $this->hasMany(MenuOptionPhoto::class, 'option_id')->orderBy('position')->orderBy('created_at');
    }
}
