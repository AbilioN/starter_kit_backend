<?php

namespace Tests\Feature\Plans;

use App\Models\AuditLog;
use App\Models\PlanDocument;
use App\Models\PlanElementType;
use App\Models\Resource;
use Laravel\Sanctum\Sanctum;

/**
 * Resources, structures and layouts: the configuration half of root docs/28.
 */
class SpacesTest extends PlansTestCase
{
    public function test_reading_needs_resource_read_and_drawing_needs_resource_manage(): void
    {
        $space = $this->space();

        Sanctum::actingAs($this->adminWith([], 'nobody'));
        $this->getJson('/api/admin/resources')->assertForbidden();
        $this->getJson('/api/admin/plan-element-types')->assertForbidden();

        Sanctum::actingAs($this->adminWith(['resource-read'], 'viewer'));
        $this->getJson('/api/admin/resources')->assertOk()->assertJsonPath('data.0.name', 'Hall');
        $this->getJson("/api/admin/resources/{$space->id}/structure")->assertOk()
            ->assertJsonPath('data.version', 0)
            ->assertJsonPath('data.document.bounds.w', 2000);
        $this->getJson('/api/admin/plan-element-types')->assertOk()->assertJsonPath('data.0.key', 'round_table_8');

        $this->postJson('/api/admin/resources', ['name' => 'Garden'])->assertForbidden();
        $this->putJson("/api/admin/resources/{$space->id}/structure", ['base_version' => 0, 'document' => $this->doc([])])->assertForbidden();
        $this->postJson('/api/admin/plan-generators/banquet', ['area' => ['x' => 500, 'y' => 500, 'w' => 800, 'h' => 800], 'type' => 'round_table_10'])->assertForbidden();
    }

    public function test_a_space_is_created_retired_and_restored_never_deleted(): void
    {
        $this->manager();

        $id = $this->postJson('/api/admin/resources', ['name' => 'Garden', 'description' => 'By the lake'])
            ->assertCreated()
            ->assertJsonPath('data.kind', 'space')
            ->assertJsonPath('data.default_hold_days', 7)
            ->json('data.id');

        $this->deleteJson("/api/admin/resources/{$id}")->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertDatabaseHas('resources', ['id' => $id], 'tenant');
        $this->getJson('/api/admin/resources')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/resources?include_retired=1')->assertOk()->assertJsonCount(1, 'data');

        $this->patchJson("/api/admin/resources/{$id}", ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);

        // The kind is what decides whether there is a plan at all: fixed once created.
        $this->patchJson("/api/admin/resources/{$id}", ['kind' => 'item'])->assertUnprocessable();
    }

    public function test_saving_the_structure_versions_it_and_computes_the_area(): void
    {
        $this->manager();
        $space = $this->space();

        $outline = [
            'id' => 'room', 'kind' => 'polygon', 'layer' => 'structure', 'type' => 'room_outline',
            'x' => 1000, 'y' => 750, 'w' => 2000, 'h' => 1500, 'rotation' => 0,
            'points' => [[-1000, -750], [1000, -750], [1000, 750], [-1000, 750]],
        ];

        $this->putJson("/api/admin/resources/{$space->id}/structure", [
            'base_version' => 0,
            'document' => $this->doc([$outline, $this->wall('w1')]),
        ])->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.summary.area_m2', 300)
            ->assertJsonPath('data.updated_by.id', (string) auth()->id());

        $space->refresh();
        $this->assertSame(1, $space->structure_version);
        $this->assertEquals(300.0, (float) $space->area_m2);

        $this->getJson("/api/admin/resources/{$space->id}/structure")->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.document.elements.1.thickness', 20);
    }

    public function test_a_save_over_someone_elses_save_is_a_409_naming_them(): void
    {
        $this->manager();
        $space = $this->space();
        $url = "/api/admin/resources/{$space->id}/structure";

        $this->putJson($url, ['base_version' => 0, 'document' => $this->doc([$this->wall('w1')])])->assertOk();

        // A second editor who also loaded version 0.
        $this->putJson($url, ['base_version' => 0, 'document' => $this->doc([])])
            ->assertStatus(409)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.updated_by.id', (string) auth()->id());

        $this->assertSame(1, PlanDocument::where('owner_id', $space->id)->count());
    }

    public function test_an_invalid_document_is_refused_with_the_path_of_the_mistake(): void
    {
        $this->manager();
        $space = $this->space();
        $url = "/api/admin/resources/{$space->id}/structure";

        $outside = $this->wall('w1');
        $outside['x'] = 5000; // the room is 20 m wide

        $this->putJson($url, ['base_version' => 0, 'document' => $this->doc([$outside])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['document.elements.0.x']);

        // Furniture does not belong in the room's shell.
        $this->putJson($url, ['base_version' => 0, 'document' => $this->doc([$this->table('t1', 500, 500)])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['document.elements.0.layer']);

        $dup = [$this->wall('w1'), $this->wall('w1')];
        $this->putJson($url, ['base_version' => 0, 'document' => $this->doc($dup)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['document.elements.1.id']);

        $bad = $this->wall('w1');
        $bad['style'] = ['fill' => 'red'];
        $bad['label'] = "Line\u{0007}bell";
        $this->putJson($url, ['base_version' => 0, 'document' => $this->doc([$bad])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['document.elements.0.style.fill', 'document.elements.0.label']);

        $this->assertSame(0, $space->refresh()->structure_version);
    }

    public function test_unknown_keys_are_dropped_and_icons_kept_only_when_drawn(): void
    {
        $this->manager();
        $space = $this->space();

        $wall = $this->wall('w1') + ['onclick' => 'alert(1)', 'secret' => ['a' => 1]];
        $exit = [
            'id' => 'x1', 'kind' => 'icon', 'layer' => 'structure', 'type' => 'emergency_exit',
            'x' => 100, 'y' => 100, 'w' => 60, 'h' => 60, 'style' => ['fill' => '#16a34a', 'icon' => 'exit'],
        ];

        $doc = $this->doc([$wall, $exit]);
        $doc['icons'] = ['exit' => 'M4 3h10v4z', 'unused' => 'M0 0h1z'];
        $doc['extra'] = 'ignored';

        $saved = $this->putJson("/api/admin/resources/{$space->id}/structure", ['base_version' => 0, 'document' => $doc])
            ->assertOk()
            ->json('data.document');

        $this->assertArrayNotHasKey('onclick', $saved['elements'][0]);
        $this->assertArrayNotHasKey('secret', $saved['elements'][0]);
        $this->assertArrayNotHasKey('extra', $saved);
        $this->assertSame(['exit' => 'M4 3h10v4z'], $saved['icons']);
        $this->assertSame('#16A34A', $saved['elements'][1]['style']['fill']);
    }

    public function test_the_document_never_reaches_the_audit_log(): void
    {
        $this->manager();
        $space = $this->space();
        $layout = $this->layoutOf($space);

        $this->putJson("/api/admin/space-layouts/{$layout->id}/document", [
            'base_version' => 0,
            'document' => $this->doc([$this->table('t1', 500, 500, 10, null, null) + ['label' => 'NEEDLE-IN-AUDIT']]),
        ])->assertOk()->assertJsonPath('data.capacity_seated', 10);

        $logs = AuditLog::query()->get()->map(fn ($l) => json_encode([$l->old_values, $l->new_values]))->implode("\n");

        $this->assertStringNotContainsString('NEEDLE-IN-AUDIT', $logs);
        // The owner row's update is what is recorded: version and capacity.
        $this->assertStringContainsString('capacity_seated', $logs);
    }

    public function test_a_layout_reads_the_live_structure_and_goes_stale_when_the_room_changes(): void
    {
        $this->manager();
        $space = $this->space();
        $structureUrl = "/api/admin/resources/{$space->id}/structure";

        $this->putJson($structureUrl, ['base_version' => 0, 'document' => $this->doc([$this->wall('w1')], 3000, 2000)])->assertOk();

        $layoutId = $this->postJson("/api/admin/resources/{$space->id}/layouts", ['name' => 'Banquet 120'])
            ->assertCreated()
            ->json('data.id');

        // A layout draws inside the structure's bounds, whatever it sends.
        $this->putJson("/api/admin/space-layouts/{$layoutId}/document", [
            'base_version' => 0,
            'structure_version' => 1,
            'document' => $this->doc([$this->table('t1', 2800, 500)], 100, 100),
        ])->assertOk()
            ->assertJsonPath('data.document.bounds.w', 3000)
            ->assertJsonPath('data.stale', false)
            ->assertJsonPath('data.structure.version', 1);

        $this->putJson($structureUrl, ['base_version' => 1, 'document' => $this->doc([$this->wall('w1'), $this->wall('w2')], 3000, 2000)])->assertOk();

        $this->getJson("/api/admin/resources/{$space->id}")->assertOk()
            ->assertJsonPath('data.layouts.0.stale', true)
            ->assertJsonPath('data.layout_count', 1);

        // Saving it again against the new shell clears the flag.
        $this->putJson("/api/admin/space-layouts/{$layoutId}/document", [
            'base_version' => 1,
            'structure_version' => 2,
            'document' => $this->doc([$this->table('t1', 2800, 500)]),
        ])->assertOk()->assertJsonPath('data.stale', false);
    }

    public function test_duplicating_a_layout_copies_its_plan_and_the_two_are_edited_apart(): void
    {
        $this->manager();
        $space = $this->space();
        $layout = $this->layoutOf($space, 'Banquet');

        $this->putJson("/api/admin/space-layouts/{$layout->id}/document", [
            'base_version' => 0,
            'document' => $this->doc([$this->table('t1', 500, 500), $this->table('t2', 900, 500)]),
        ])->assertOk();

        $copy = $this->postJson("/api/admin/space-layouts/{$layout->id}/duplicate")
            ->assertCreated()
            ->assertJsonPath('data.name', 'Copy of Banquet')
            ->assertJsonPath('data.capacity_seated', 20)
            ->json('data');

        $this->putJson("/api/admin/space-layouts/{$copy['id']}/document", [
            'base_version' => 1,
            'document' => $this->doc([$this->table('t1', 500, 500)]),
        ])->assertOk()->assertJsonPath('data.capacity_seated', 10);

        $this->assertSame(20, $layout->refresh()->capacity_seated);
    }

    public function test_priced_chair_models_make_a_bill_of_extras(): void
    {
        $this->manager();

        $tiffany = $this->postJson('/api/admin/plan-element-types', [
            'key' => 'chair_tiffany',
            'labels' => ['en' => 'Tiffany chair', 'pt' => 'Cadeira Tiffany'],
            'category' => 'seating', 'kind' => 'rect', 'layer' => 'furniture',
            'default_w' => 45, 'default_h' => 45,
            'seat_rule' => ['type' => 'single'],
            'style' => ['fill' => '#E7C873'],
            'unit_price' => 3.5,
        ])->assertCreated()->assertJsonPath('data.unit_price', '3.50')->json('data');

        PlanElementType::where('key', 'photo_booth')->update(['unit_price' => 300]);

        $space = $this->space();
        $layout = $this->layoutOf($space);

        $booth = ['id' => 'pb', 'kind' => 'rect', 'layer' => 'furniture', 'type' => 'photo_booth', 'x' => 1500, 'y' => 1000, 'w' => 250, 'h' => 250];

        $summary = $this->putJson("/api/admin/space-layouts/{$layout->id}/document", [
            'base_version' => 0,
            'document' => $this->doc([
                $this->table('head', 500, 500, 10, 'chair_tiffany'),
                $this->table('t2', 900, 500, 10),
                $booth,
            ]),
        ])->assertOk()->assertJsonPath('data.extras_total', '335.00')->json('data.summary');

        $this->assertSame(20, $summary['seats']);
        $counts = collect($summary['counts'])->pluck('count', 'type')->all();
        $this->assertEquals(['round_table_10' => 2, 'chair_tiffany' => 10, 'chair' => 10, 'photo_booth' => 1], array_intersect_key($counts, array_flip(['round_table_10', 'chair_tiffany', 'chair', 'photo_booth'])));
        $this->assertSame([
            ['type' => 'chair_tiffany', 'label' => 'Tiffany chair', 'count' => 10, 'unit_price' => '3.50', 'total' => '35.00'],
            ['type' => 'photo_booth', 'label' => 'Photo booth', 'count' => 1, 'unit_price' => '300.00', 'total' => '300.00'],
        ], collect($summary['extras'])->sortBy('type')->values()->all());

        // A system type is edited, never deleted; its shape stays fixed.
        $round = PlanElementType::where('key', 'round_table_10')->first();
        $this->patchJson("/api/admin/plan-element-types/{$round->id}", ['kind' => 'rect', 'unit_price' => 12])
            ->assertOk()
            ->assertJsonPath('data.kind', 'circle')
            ->assertJsonPath('data.unit_price', '12.00');
        $this->deleteJson("/api/admin/plan-element-types/{$tiffany['id']}")->assertOk()->assertJsonPath('data.is_active', false);
    }

    public function test_a_plain_shape_can_be_a_table_or_a_chair_and_its_seats_count(): void
    {
        $this->manager();
        $keys = collect($this->getJson('/api/admin/plan-element-types')->assertOk()->json('data'))
            ->where('category', 'shape')->pluck('kind', 'key')->all();
        $this->assertSame(['shape_rect' => 'rect', 'shape_circle' => 'circle', 'shape_ellipse' => 'ellipse',
            'shape_triangle' => 'polygon', 'shape_polygon' => 'polygon', 'shape_line' => 'polyline'], $keys);

        $layout = $this->layoutOf($this->space());
        $seats = fn (string $id, int $n, ?string $chair = null) => array_map(
            fn ($i) => array_filter(['id' => "{$id}.s{$i}", 'x' => 0, 'y' => -60, 'label' => (string) $i, 'chair' => $chair], fn ($v) => $v !== null),
            range(1, $n),
        );

        $summary = $this->putJson("/api/admin/space-layouts/{$layout->id}/document", ['base_version' => 0, 'document' => $this->doc([
            // An oval table of 6, a lone stool, and a triangular bar with no seats.
            ['id' => 'oval', 'kind' => 'ellipse', 'layer' => 'furniture', 'type' => 'shape_ellipse', 'x' => 500, 'y' => 500, 'w' => 200, 'h' => 120,
                'props' => ['seat_mode' => 'around', 'seat_count' => 6], 'seats' => $seats('oval', 6)],
            ['id' => 'stool', 'kind' => 'circle', 'layer' => 'furniture', 'type' => 'shape_circle', 'x' => 900, 'y' => 500, 'w' => 40, 'h' => 40,
                'props' => ['seat_mode' => 'single'], 'seats' => $seats('stool', 1, 'chair_tiffany')],
            ['id' => 'bar', 'kind' => 'polygon', 'layer' => 'furniture', 'type' => 'shape_triangle', 'x' => 1300, 'y' => 500, 'w' => 100, 'h' => 100,
                'points' => [[0, -50], [50, 50], [-50, 50]], 'style' => ['fill' => '#FDE68A', 'stroke' => '#92400E']],
        ])])->assertOk()->assertJsonPath('data.capacity_seated', 7)->json('data.summary');

        // The choice the editor reopens with must be one it knows.
        $this->putJson("/api/admin/space-layouts/{$layout->id}/document", ['base_version' => 1, 'document' => $this->doc([
            ['id' => 'odd', 'kind' => 'circle', 'layer' => 'furniture', 'type' => 'shape_circle', 'x' => 500, 'y' => 500, 'w' => 100, 'h' => 100,
                'props' => ['seat_mode' => 'everywhere', 'seat_count' => 2.5]],
        ])])->assertUnprocessable()->assertJsonValidationErrors(['document.elements.0.props.seat_mode', 'document.elements.0.props.seat_count']);

        // Editing the triangle in the catalogue (to price it, say) keeps its points.
        $triangle = PlanElementType::where('key', 'shape_triangle')->firstOrFail();
        $this->patchJson("/api/admin/plan-element-types/{$triangle->id}", [
            'unit_price' => 12, 'defaults' => ['points' => [[0, -50], [50, 50], [-50, 50]]],
        ])->assertOk()->assertJsonPath('data.defaults.points.1', [50, 50]);

        $counts = collect($summary['counts'])->pluck('count', 'type')->all();
        $this->assertSame(6, $counts['chair']);
        $this->assertSame(1, $counts['chair_tiffany']);
        $this->assertSame(1, $counts['shape_triangle']);
    }

    public function test_sections_are_counted_for_the_price_list(): void
    {
        $this->manager();
        $layout = $this->layoutOf($this->space());

        $this->putJson("/api/admin/space-layouts/{$layout->id}/document", [
            'base_version' => 0,
            'document' => $this->doc([
                $this->table('t1', 500, 500, 10, null, 'VIP'),
                $this->table('t2', 900, 500, 8),
            ]),
        ])->assertOk()
            ->assertJsonPath('data.summary.sections.VIP', 10)
            ->assertJsonPath('data.summary.sections', ['' => 8, 'VIP' => 10]);
    }
}
