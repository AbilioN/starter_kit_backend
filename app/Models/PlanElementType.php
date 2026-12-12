<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One entry of the floor-plan editor's palette (root docs/28 §5): a shape,
 * a default size, a seat rule, a style and, optionally, a price.
 *
 * The catalogue is the editor's business only. Readers never consult it —
 * a document carries its own styles and icons — so editing a type never
 * repaints a plan already drawn. The server reads it for two things: the
 * generators, and the prices in a plan's bill of extras (§14).
 */
class PlanElementType extends Model
{
    use HasAuditLog, HasUuids;

    public const CATEGORIES = ['table', 'row', 'seating', 'shape', 'structure', 'zone', 'service', 'decor', 'marker', 'annotation'];

    protected $fillable = [
        'key', 'labels', 'category', 'kind', 'layer', 'default_w', 'default_h',
        'seat_rule', 'style', 'icon', 'defaults', 'unit_price',
        'is_system', 'is_active', 'position',
    ];

    protected function casts(): array
    {
        return [
            'labels' => 'array',
            'seat_rule' => 'array',
            'style' => 'array',
            'defaults' => 'array',
            'default_w' => 'integer',
            'default_h' => 'integer',
            'unit_price' => 'decimal:2',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    protected function getModelIdentifier(): string
    {
        return (string) $this->key;
    }

    /** The label in the reader's language, falling back to English, then the key. */
    public function label(?string $locale = null): string
    {
        $labels = (array) $this->labels;
        $locale ??= app()->getLocale();

        return (string) ($labels[$locale] ?? $labels['en'] ?? reset($labels) ?: $this->key);
    }
}
