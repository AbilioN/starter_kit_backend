<?php

namespace App\Application\Plans;

use App\Models\PlanElementType;

/**
 * The element catalogue as the server needs it: prices and categories for a
 * plan's summary, and a type's shape for the generators. Retired types are
 * included — a plan drawn last year still names them, and its bill must
 * still read.
 */
class PlanCatalogue
{
    /** @var array<string, PlanElementType>|null */
    private ?array $types = null;

    /** @return array<string, array{category: string, label: string, unit_price: ?string}> */
    public function summaryMap(): array
    {
        return array_map(fn (PlanElementType $t) => [
            'category' => $t->category,
            'label' => $t->label(),
            'unit_price' => $t->unit_price === null ? null : (string) $t->unit_price,
        ], $this->types());
    }

    /** @return array<string, mixed>|null the shape a generator places, or null for an unknown or retired key */
    public function typeData(string $key): ?array
    {
        $type = $this->types()[$key] ?? null;

        if ($type === null || ! $type->is_active) {
            return null;
        }

        return [
            'key' => $type->key,
            'category' => $type->category,
            'kind' => $type->kind,
            'layer' => $type->layer,
            'default_w' => $type->default_w,
            'default_h' => $type->default_h,
            'seat_rule' => $type->seat_rule,
            'style' => $type->style,
            'icon' => $type->icon,
            'defaults' => $type->defaults,
        ];
    }

    /** Forget what was loaded: the catalogue changed during this request. */
    public function refresh(): void
    {
        $this->types = null;
    }

    /** @return array<string, PlanElementType> */
    private function types(): array
    {
        return $this->types ??= PlanElementType::query()->get()->keyBy('key')->all();
    }
}
