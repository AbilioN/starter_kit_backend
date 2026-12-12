<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A menu the tenant offers its clients (root docs/30 §4.1): underneath, a
 * choice catalogue — groups ("courses") of options ("dishes"), each group
 * with a rule for how many to pick. Written in the tenant's words, in one
 * language. Retired, never deleted: event selections point at it.
 */
class Menu extends Model
{
    use HasAuditLog, HasUuids;

    /** The fixed diet tags an option may carry; the clients translate them. */
    public const TAGS = ['vegetarian', 'vegan', 'gluten_free', 'lactose_free'];

    /** The 14 allergens of EU Regulation 1169/2011; the clients translate them. */
    public const ALLERGENS = [
        'gluten', 'crustaceans', 'eggs', 'fish', 'peanuts', 'soy', 'milk',
        'nuts', 'celery', 'mustard', 'sesame', 'sulphites', 'lupin', 'molluscs',
    ];

    protected $fillable = ['name', 'description', 'photo_path', 'price_per_person', 'for_children', 'is_active', 'position'];

    protected function casts(): array
    {
        return [
            'price_per_person' => 'decimal:2',
            'for_children' => 'boolean',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return (string) $this->name;
    }

    /** Every group, retired ones included, in order. */
    public function groups(): HasMany
    {
        return $this->hasMany(MenuGroup::class)->orderBy('position');
    }
}
