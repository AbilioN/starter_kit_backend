<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The base element catalogue (root `docs/28` §5 and §11): what every tenant's
 * editor palette starts with. Marked `is_system` — editable and retirable,
 * never deleted, since plans already drawn name these keys.
 *
 * Inserted by a migration rather than a seeder for the same reason as the
 * default pipeline: provisioning and the e2e reset both run every migration,
 * so there is one path and nothing to keep in step.
 *
 * Prices are deliberately absent: what a Tiffany chair costs is the tenant's
 * business (§14), not the product's. The icons are plain path data on a
 * 24×24 viewbox, drawn for this catalogue, so a plan stays self-contained.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    private const ICONS = [
        'power' => 'M13 2L4 14h7l-1 8 9-12h-7l1-8z',
        'exit' => 'M4 3h10v4h-2V5H6v14h6v-2h2v4H4V3zm12 4l5 5-5 5v-3h-6v-4h6V7z',
        'music' => 'M9 3v11.55A4 4 0 1 0 11 18V7h6V3H9z',
        'speaker' => 'M5 9h4l5-5v16l-5-5H5V9zm11.5 3a4.5 4.5 0 0 0-2.5-4v8a4.5 4.5 0 0 0 2.5-4z',
        'camera' => 'M4 7h3l2-3h6l2 3h3v13H4V7zm8 3a4 4 0 1 0 0 8 4 4 0 0 0 0-8z',
        'accessible' => 'M12 2a2 2 0 1 1 0 4 2 2 0 0 1 0-4zM10 8h4v5h4l2 7h-2l-1.6-5H10V8zM8 11.3V14a4 4 0 0 0 6.9 2.8l1 1.6A6 6 0 0 1 6 14v-2.7h2z',
    ];

    /**
     * key, category, kind, layer, w, h, seat_rule, style, icon, defaults, labels [en, pt, es, fr]
     *
     * @return array<int, array<int, mixed>>
     */
    private function types(): array
    {
        $table = ['fill' => '#FFFFFF', 'stroke' => '#334155', 'stroke_width' => 2];
        $wood = ['fill' => '#F5E9DA', 'stroke' => '#8B5E34', 'stroke_width' => 2];

        return [
            // Tables: their seats are chairs (docs/28 §15.3).
            ['round_table_8', 'table', 'circle', 'furniture', 150, 150, ['type' => 'around', 'count' => 8], $table, null, null, ['Round table (8)', 'Mesa redonda (8)', 'Mesa redonda (8)', 'Table ronde (8)']],
            ['round_table_10', 'table', 'circle', 'furniture', 180, 180, ['type' => 'around', 'count' => 10], $table, null, null, ['Round table (10)', 'Mesa redonda (10)', 'Mesa redonda (10)', 'Table ronde (10)']],
            ['round_table_12', 'table', 'circle', 'furniture', 210, 210, ['type' => 'around', 'count' => 12], $table, null, null, ['Round table (12)', 'Mesa redonda (12)', 'Mesa redonda (12)', 'Table ronde (12)']],
            ['rect_table', 'table', 'rect', 'furniture', 180, 80, ['type' => 'sides', 'spacing' => 60, 'ends' => false], $table, null, null, ['Rectangular table', 'Mesa retangular', 'Mesa rectangular', 'Table rectangulaire']],
            ['imperial_table', 'table', 'rect', 'furniture', 360, 120, ['type' => 'sides', 'spacing' => 60, 'ends' => true], $table, null, null, ['Imperial table', 'Mesa imperial', 'Mesa imperial', 'Table impériale']],

            // Seating: a chair or a bench counts as itself; a row's seats are chairs.
            ['chair', 'seating', 'rect', 'furniture', 45, 45, ['type' => 'single'], $wood, null, null, ['Chair', 'Cadeira', 'Silla', 'Chaise']],
            ['bench', 'seating', 'rect', 'furniture', 150, 45, ['type' => 'row', 'spacing' => 50], $wood, null, null, ['Bench', 'Banco', 'Banco', 'Banc']],
            ['accessible_place', 'seating', 'rect', 'furniture', 90, 140, ['type' => 'single'], ['fill' => '#DBEAFE', 'stroke' => '#1D4ED8', 'stroke_width' => 2], 'accessible', null, ['Accessible place', 'Lugar acessível', 'Plaza accesible', 'Place PMR']],
            ['seat_row', 'row', 'rect', 'furniture', 500, 50, ['type' => 'row', 'spacing' => 50], ['fill' => '#F1F5F9', 'stroke' => '#64748B', 'stroke_width' => 1], null, null, ['Row of seats', 'Fila de cadeiras', 'Fila de asientos', 'Rangée de sièges']],

            // The room's shell (structure layer).
            ['room_outline', 'structure', 'polygon', 'structure', 2000, 1500, null, ['fill' => '#F8FAFC', 'stroke' => '#94A3B8', 'stroke_width' => 2], null, null, ['Room outline', 'Contorno da sala', 'Contorno de la sala', 'Contour de la salle']],
            ['wall', 'structure', 'polyline', 'structure', 300, 20, null, ['fill' => null, 'stroke' => '#1F2937', 'stroke_width' => 0], null, ['thickness' => 20], ['Wall', 'Parede', 'Pared', 'Mur']],
            ['door', 'structure', 'arc', 'structure', 90, 90, null, ['fill' => null, 'stroke' => '#1F2937', 'stroke_width' => 2], null, ['angle' => 90, 'leaves' => 1], ['Door', 'Porta', 'Puerta', 'Porte']],
            ['double_door', 'structure', 'arc', 'structure', 160, 80, null, ['fill' => null, 'stroke' => '#1F2937', 'stroke_width' => 2], null, ['angle' => 90, 'leaves' => 2], ['Double door', 'Porta dupla', 'Puerta doble', 'Double porte']],
            ['window', 'structure', 'rect', 'structure', 120, 15, null, ['fill' => '#BFDBFE', 'stroke' => '#1E3A8A', 'stroke_width' => 1], null, null, ['Window', 'Janela', 'Ventana', 'Fenêtre']],
            ['column', 'structure', 'rect', 'structure', 40, 40, null, ['fill' => '#9CA3AF', 'stroke' => '#374151', 'stroke_width' => 1], null, null, ['Column', 'Coluna', 'Columna', 'Colonne']],
            ['emergency_exit', 'marker', 'icon', 'structure', 60, 60, null, ['fill' => '#16A34A', 'stroke' => null, 'stroke_width' => 0], 'exit', null, ['Emergency exit', 'Saída de emergência', 'Salida de emergencia', 'Sortie de secours']],
            ['power_outlet', 'marker', 'icon', 'structure', 30, 30, null, ['fill' => '#F59E0B', 'stroke' => null, 'stroke_width' => 0], 'power', null, ['Power outlet', 'Tomada', 'Toma de corriente', 'Prise électrique']],

            // Areas and service points.
            ['stage', 'zone', 'rect', 'furniture', 400, 300, null, ['fill' => '#E5E7EB', 'stroke' => '#4B5563', 'stroke_width' => 2], null, null, ['Stage', 'Palco', 'Escenario', 'Scène']],
            ['dance_floor', 'zone', 'rect', 'furniture', 600, 600, null, ['fill' => '#EDE9FE', 'stroke' => '#7C3AED', 'stroke_width' => 2], null, ['zone' => ['standing_per_m2' => 2]], ['Dance floor', 'Pista de dança', 'Pista de baile', 'Piste de danse']],
            ['standing_zone', 'zone', 'rect', 'furniture', 500, 500, null, ['fill' => '#FEF3C7', 'stroke' => '#D97706', 'stroke_width' => 1], null, ['zone' => ['standing_per_m2' => 2.5]], ['Standing area', 'Zona de pé', 'Zona de pie', 'Zone debout']],
            ['dj_booth', 'service', 'rect', 'furniture', 200, 100, null, ['fill' => '#1F2937', 'stroke' => '#111827', 'stroke_width' => 2], 'music', null, ['DJ booth', 'Cabine de DJ', 'Cabina de DJ', 'Cabine DJ']],
            ['bar', 'service', 'rect', 'furniture', 300, 80, null, $wood, null, null, ['Bar', 'Bar', 'Barra', 'Bar']],
            ['buffet', 'service', 'rect', 'furniture', 240, 80, null, $table, null, null, ['Buffet', 'Buffet', 'Bufé', 'Buffet']],
            ['cake_table', 'service', 'circle', 'furniture', 90, 90, null, $table, null, null, ['Cake table', 'Mesa do bolo', 'Mesa de la tarta', 'Table du gâteau']],
            ['photo_booth', 'decor', 'rect', 'furniture', 250, 250, null, ['fill' => '#FCE7F3', 'stroke' => '#BE185D', 'stroke_width' => 2], 'camera', null, ['Photo booth', 'Cabine de fotos', 'Fotomatón', 'Photobooth']],
            ['speaker', 'decor', 'rect', 'furniture', 50, 50, null, ['fill' => '#374151', 'stroke' => '#111827', 'stroke_width' => 1], 'speaker', null, ['Speaker', 'Coluna de som', 'Altavoz', 'Enceinte']],

            ['text_label', 'annotation', 'text', 'annotation', 200, 40, null, ['fill' => '#111827', 'stroke' => null, 'stroke_width' => 0], null, ['text' => 'Text', 'font_size' => 30], ['Text', 'Texto', 'Texto', 'Texte']],
        ];
    }

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $now = now();

        foreach ($this->types() as $position => [$key, $category, $kind, $layer, $w, $h, $seatRule, $style, $icon, $defaults, $labels]) {
            if ($db->table('plan_element_types')->where('key', $key)->exists()) {
                continue;
            }

            $db->table('plan_element_types')->insert([
                'id' => (string) Str::uuid(),
                'key' => $key,
                'labels' => json_encode(array_combine(['en', 'pt', 'es', 'fr'], $labels), JSON_UNESCAPED_UNICODE),
                'category' => $category,
                'kind' => $kind,
                'layer' => $layer,
                'default_w' => $w,
                'default_h' => $h,
                'seat_rule' => $seatRule === null ? null : json_encode($seatRule),
                'style' => json_encode($style),
                'icon' => $icon === null ? null : self::ICONS[$icon],
                'defaults' => $defaults === null ? null : json_encode($defaults),
                'unit_price' => null,
                'is_system' => true,
                'is_active' => true,
                'position' => $position + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->table('plan_element_types')->where('is_system', true)->delete();
    }
};
