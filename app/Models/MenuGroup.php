<?php

namespace App\Models;

use App\Application\Services\TranslatedText;
use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One course of a menu (root docs/30 §4.1): the client picks between
 * `min_choices` and `max_choices` of its options. In a `per_guest` group each
 * guest is served ONE of the picked options; otherwise everyone is served
 * all of them.
 */
class MenuGroup extends Model
{
    use HasAuditLog, HasUuids;

    protected $fillable = ['menu_id', 'names', 'min_choices', 'max_choices', 'per_guest', 'is_active', 'position'];

    protected function casts(): array
    {
        return [
            'names' => 'array',
            'min_choices' => 'integer',
            'max_choices' => 'integer',
            'per_guest' => 'boolean',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return (string) TranslatedText::pick($this->names, app()->getLocale());
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class);
    }

    /** Every option, retired ones included, in order. */
    public function options(): HasMany
    {
        return $this->hasMany(MenuOption::class, 'group_id')->orderBy('position');
    }
}
