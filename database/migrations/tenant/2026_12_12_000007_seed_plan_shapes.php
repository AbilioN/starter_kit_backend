<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Plain geometric shapes for the editor's palette (root `docs/28` §15.7):
 * for whatever furniture the catalogue does not have — an oval table, a
 * triangular bar, a sofa — without first defining a type for it.
 *
 * A shape carries no seat rule of its own. Each placed shape chooses its
 * seats in the editor (none, one chair, around, or along two sides), the
 * choice is kept in its `props`, and its seats count as chairs (§15.3), the
 * same as a table's. Like the base catalogue: system rows, no prices.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    private const KEYS = ['shape_rect', 'shape_circle', 'shape_ellipse', 'shape_triangle', 'shape_polygon', 'shape_line'];

    /** key, kind, w, h, defaults, labels [en, pt, es, fr] */
    private function shapes(): array
    {
        return [
            ['shape_rect', 'rect', 120, 80, null, ['Rectangle', 'Retângulo', 'Rectángulo', 'Rectangle']],
            ['shape_circle', 'circle', 100, 100, null, ['Circle', 'Círculo', 'Círculo', 'Cercle']],
            ['shape_ellipse', 'ellipse', 140, 90, null, ['Ellipse', 'Elipse', 'Elipse', 'Ellipse']],
            // Points relative to the centre, inside the default 100 × 100 box.
            ['shape_triangle', 'polygon', 100, 100, ['points' => [[0, -50], [50, 50], [-50, 50]]], ['Triangle', 'Triângulo', 'Triángulo', 'Triangle']],
            ['shape_polygon', 'polygon', 200, 200, null, ['Free shape', 'Forma livre', 'Forma libre', 'Forme libre']],
            ['shape_line', 'polyline', 200, 4, ['thickness' => 4], ['Line', 'Linha', 'Línea', 'Ligne']],
        ];
    }

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $now = now();
        $position = (int) $db->table('plan_element_types')->max('position');

        foreach ($this->shapes() as [$key, $kind, $w, $h, $defaults, $labels]) {
            if ($db->table('plan_element_types')->where('key', $key)->exists()) {
                continue;
            }

            $line = $kind === 'polyline';

            $db->table('plan_element_types')->insert([
                'id' => (string) Str::uuid(),
                'key' => $key,
                'labels' => json_encode(array_combine(['en', 'pt', 'es', 'fr'], $labels), JSON_UNESCAPED_UNICODE),
                'category' => 'shape',
                'kind' => $kind,
                'layer' => 'furniture',
                'default_w' => $w,
                'default_h' => $h,
                'seat_rule' => null,
                'style' => json_encode($line
                    ? ['fill' => null, 'stroke' => '#475569', 'stroke_width' => 0]
                    : ['fill' => '#E2E8F0', 'stroke' => '#475569', 'stroke_width' => 2]),
                'icon' => null,
                'defaults' => $defaults === null ? null : json_encode($defaults),
                'unit_price' => null,
                'is_system' => true,
                'is_active' => true,
                'position' => ++$position,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->table('plan_element_types')
            ->where('is_system', true)->whereIn('key', self::KEYS)->delete();
    }
};
