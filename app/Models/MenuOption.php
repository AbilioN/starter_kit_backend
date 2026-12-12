<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One dish of a course (root docs/30 §4.1), with its diet tags and
 * allergens (fixed keys, Menu::TAGS and Menu::ALLERGENS) and an optional
 * supplement per person.
 */
class MenuOption extends Model
{
    use HasAuditLog, HasUuids;

    protected $fillable = ['group_id', 'name', 'description', 'tags', 'allergens', 'extra_price', 'is_active', 'position'];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'allergens' => 'array',
            'extra_price' => 'decimal:2',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return (string) $this->name;
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(MenuGroup::class, 'group_id');
    }
}
