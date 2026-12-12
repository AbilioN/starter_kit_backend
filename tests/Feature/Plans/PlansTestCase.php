<?php

namespace Tests\Feature\Plans;

use App\Models\Resource;
use App\Models\SpaceLayout;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Crm\CrmTestCase;

/**
 * Spaces and floor plans (root docs/28): a tenant with roles, and helpers to
 * draw small documents by hand.
 */
abstract class PlansTestCase extends CrmTestCase
{
    protected function manager(): void
    {
        Sanctum::actingAs($this->adminWith(['resource-read', 'resource-manage'], 'venue-manager'));
    }

    protected function space(string $name = 'Hall'): Resource
    {
        return Resource::create(['name' => $name, 'kind' => Resource::SPACE]);
    }

    protected function layoutOf(Resource $space, string $name = 'Banquet'): SpaceLayout
    {
        return SpaceLayout::create(['resource_id' => $space->id, 'name' => $name]);
    }

    /** @param array<int, array<string, mixed>> $elements */
    protected function doc(array $elements, int $w = 2000, int $h = 1500): array
    {
        return ['schema' => 1, 'unit' => 'cm', 'bounds' => ['w' => $w, 'h' => $h], 'icons' => [], 'elements' => $elements];
    }

    /** A round table of `$seats` seats, the first `$priced` of them on a given chair model. */
    protected function table(string $id, float $x, float $y, int $seats = 10, ?string $chair = null, ?string $section = null): array
    {
        $out = [];

        for ($i = 1; $i <= $seats; $i++) {
            $out[] = array_filter(['id' => "{$id}.s{$i}", 'x' => 0, 'y' => -125, 'label' => (string) $i, 'chair' => $chair, 'section' => $section], fn ($v) => $v !== null);
        }

        return [
            'id' => $id, 'kind' => 'circle', 'layer' => 'furniture', 'type' => 'round_table_10',
            'x' => $x, 'y' => $y, 'w' => 180, 'h' => 180, 'rotation' => 0,
            'style' => ['fill' => '#FFFFFF', 'stroke' => '#334155'],
            'seats' => $out,
        ];
    }

    protected function wall(string $id): array
    {
        return [
            'id' => $id, 'kind' => 'polyline', 'layer' => 'structure', 'type' => 'wall',
            'x' => 1000, 'y' => 10, 'w' => 2000, 'h' => 20, 'rotation' => 0,
            'points' => [[-1000, 0], [1000, 0]], 'thickness' => 20,
        ];
    }
}
