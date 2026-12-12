<?php

namespace Tests\Feature\Plans;

/**
 * "Fill this area" (root docs/28 §7.2): deterministic arrangements, already
 * valid, that a person inserts and saves.
 */
class GeneratorsTest extends PlansTestCase
{
    public function test_rows_number_seats_across_blocks_like_a_ticket(): void
    {
        $this->manager();

        $elements = $this->postJson('/api/admin/plan-generators/rows', [
            'area' => ['x' => 1000, 'y' => 600, 'w' => 1120, 'h' => 270],
            'seat_spacing' => 50,
            'row_spacing' => 90,
            'aisle_width' => 120,
            'blocks' => 2,
            'section' => 'Stalls',
        ])->assertOk()->json('data.elements');

        // 3 rows × 2 blocks; each block (1120 - 120) / 2 = 500 cm = 10 seats.
        $this->assertCount(6, $elements);
        $this->assertSame('seat_row', $elements[0]['type']);
        $this->assertSame('A', $elements[0]['props']['row_label']);
        $this->assertSame(['A1', 'A10'], [$elements[0]['seats'][0]['label'], $elements[0]['seats'][9]['label']]);
        $this->assertSame(['A11', 'A20'], [$elements[1]['seats'][0]['label'], $elements[1]['seats'][9]['label']]);
        $this->assertSame('C', $elements[4]['props']['row_label']);
        $this->assertSame('Stalls', $elements[0]['seats'][0]['section']);
        $this->assertSame($elements[0]['id'].'.s1', $elements[0]['seats'][0]['id']);

        // What a generator returns is saved as it is.
        $layout = $this->layoutOf($this->space());
        $this->putJson("/api/admin/space-layouts/{$layout->id}/document", [
            'base_version' => 0,
            'document' => $this->doc($elements),
        ])->assertOk()
            ->assertJsonPath('data.capacity_seated', 60)
            ->assertJsonPath('data.summary.sections.Stalls', 60);
    }

    public function test_a_banquet_keeps_every_table_and_its_chairs_inside_the_area(): void
    {
        $this->manager();

        $elements = $this->postJson('/api/admin/plan-generators/banquet', [
            'area' => ['x' => 1000, 'y' => 750, 'w' => 1200, 'h' => 900],
            'type' => 'round_table_10',
            'gap' => 60,
            'start_number' => 1,
        ])->assertOk()->json('data.elements');

        // Footprint 180 + 2×60 = 300; (1200+60)/(300+60) = 3 columns, (900+60)/360 = 2 rows.
        $this->assertCount(6, $elements);
        $this->assertSame([1, 6], [$elements[0]['props']['table_number'], $elements[5]['props']['table_number']]);
        $this->assertCount(10, $elements[0]['seats']);

        // The first seat is at the top, 35 cm off the table's edge.
        $this->assertEquals(['x' => 0, 'y' => -125], ['x' => $elements[0]['seats'][0]['x'], 'y' => $elements[0]['seats'][0]['y']]);

        foreach ($elements as $table) {
            $this->assertGreaterThanOrEqual(400 + 150, $table['x']); // area left 400 + half footprint
            $this->assertLessThanOrEqual(1600 - 150, $table['x']);
        }
    }

    public function test_a_generator_refuses_a_type_that_seats_nobody_or_an_area_too_small(): void
    {
        $this->manager();

        $this->postJson('/api/admin/plan-generators/banquet', [
            'area' => ['x' => 1000, 'y' => 750, 'w' => 1200, 'h' => 900],
            'type' => 'dance_floor',
        ])->assertUnprocessable()->assertJsonValidationErrors(['type']);

        $this->postJson('/api/admin/plan-generators/banquet', [
            'area' => ['x' => 1000, 'y' => 750, 'w' => 100, 'h' => 100],
            'type' => 'round_table_10',
        ])->assertUnprocessable()->assertJsonValidationErrors(['area']);

        $this->postJson('/api/admin/plan-generators/spiral', ['area' => ['x' => 1, 'y' => 1, 'w' => 10, 'h' => 10]])->assertNotFound();
    }
}
