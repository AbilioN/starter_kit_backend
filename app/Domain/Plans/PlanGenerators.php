<?php

namespace App\Domain\Plans;

/**
 * Fills an area with a standard arrangement (root docs/28 §7.2).
 *
 * One implementation, here, behind an endpoint. The editor's "fill this
 * area" button and, later, the AI helper's `propose_layout` both call it —
 * there is no second copy in TypeScript. That is what lets the AI choose a
 * generator and its parameters without ever writing a coordinate: a model
 * asked for coordinates draws chairs inside walls, a generator cannot.
 *
 * Deterministic except for element ids, which must be fresh so the result
 * can be pasted into a plan that already holds elements.
 */
final class PlanGenerators
{
    /** Room around a table for its chairs: seat offset plus half a chair. */
    private const CHAIR_CLEARANCE = 60;

    /**
     * Rows of numbered seats in up to four blocks separated by aisles: a
     * theatre, a ceremony, a seated show. Seats are labelled `<row><n>`,
     * numbered left to right across the blocks, so "C12" means the same seat
     * on the plan, on the ticket and on the sale.
     *
     * @param  array<string, mixed>  $type  the row type (`seat_row`), as PlanCatalogue::typeData() gives it
     * @param  array<string, mixed>  $p
     * @return array<int, array<string, mixed>>
     */
    public function rows(array $type, array $p): array
    {
        ['x' => $cx, 'y' => $cy, 'w' => $w, 'h' => $h] = $p['area'];
        $spacing = (float) ($p['seat_spacing'] ?? $type['seat_rule']['spacing'] ?? 50);
        $rowSpacing = (float) ($p['row_spacing'] ?? 90);
        $aisle = (float) ($p['aisle_width'] ?? 120);
        $blocks = (int) ($p['blocks'] ?? 1);

        $blockWidth = ($w - ($blocks - 1) * $aisle) / $blocks;
        $perBlock = (int) floor($blockWidth / $spacing);
        $rows = (int) floor($h / $rowSpacing);

        if ($perBlock < 1 || $rows < 1) {
            throw new InvalidPlanDocumentException(['area' => __('plans.generator.too_small')]);
        }

        $rowWidth = $perBlock * $spacing;
        $firstRow = self::rowIndex((string) ($p['first_row'] ?? 'A'));
        $rule = ['type' => 'row', 'spacing' => $spacing];
        $out = [];

        for ($r = 0; $r < $rows; $r++) {
            $label = self::rowLabel($firstRow + $r);
            $y = $cy - $h / 2 + $rowSpacing / 2 + $r * $rowSpacing;

            for ($b = 0; $b < $blocks; $b++) {
                $x = $cx - $w / 2 + $b * ($blockWidth + $aisle) + $blockWidth / 2;
                $id = self::id();
                $seats = SeatRules::place($rule, $rowWidth, (float) $type['default_h'], $id, $label, $p['section'] ?? null, $p['chair'] ?? null);

                // Numbering runs across the blocks: block 2 starts where block 1 ended.
                foreach ($seats as $i => &$seat) {
                    $seat['label'] = $label.($b * $perBlock + $i + 1);
                }
                unset($seat);

                $out[] = $this->element($type, $id, $x, $y, $rowWidth, (float) $type['default_h'], [
                    'label' => $label,
                    'props' => ['row_label' => $label],
                    'seats' => $seats,
                ]);
            }
        }

        return $out;
    }

    /**
     * A grid of tables filling the area, each keeping its chairs inside it,
     * numbered row by row from `start_number`.
     *
     * @param  array<string, mixed>  $type  a table type with a seat rule
     * @param  array<string, mixed>  $p
     * @return array<int, array<string, mixed>>
     */
    public function banquet(array $type, array $p): array
    {
        ['x' => $cx, 'y' => $cy, 'w' => $w, 'h' => $h] = $p['area'];
        $gap = (float) ($p['gap'] ?? 60);
        $number = (int) ($p['start_number'] ?? 1);
        $tw = (float) $type['default_w'];
        $th = (float) $type['default_h'];
        $rule = $type['seat_rule'] ?? null;

        // The footprint is the table plus the chairs around it.
        [$fw, $fh] = match ($rule['type'] ?? null) {
            'around' => [max($tw, $th) + 2 * self::CHAIR_CLEARANCE, max($tw, $th) + 2 * self::CHAIR_CLEARANCE],
            'sides' => [$tw + (($rule['ends'] ?? false) ? 2 * self::CHAIR_CLEARANCE : 0), $th + 2 * self::CHAIR_CLEARANCE],
            default => [$tw, $th],
        };

        $cols = (int) floor(($w + $gap) / ($fw + $gap));
        $rows = (int) floor(($h + $gap) / ($fh + $gap));

        if ($cols < 1 || $rows < 1) {
            throw new InvalidPlanDocumentException(['area' => __('plans.generator.too_small')]);
        }

        // Centre the grid in the area: the leftover is shared at both sides.
        $left = $cx - ($cols * $fw + ($cols - 1) * $gap) / 2 + $fw / 2;
        $top = $cy - ($rows * $fh + ($rows - 1) * $gap) / 2 + $fh / 2;
        $out = [];

        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $id = self::id();
                $out[] = $this->element($type, $id, $left + $c * ($fw + $gap), $top + $r * ($fh + $gap), $tw, $th, [
                    'label' => (string) $number,
                    'props' => ['table_number' => $number],
                    'seats' => SeatRules::place($rule, $tw, $th, $id, null, $p['section'] ?? null, $p['chair'] ?? null),
                ]);
                $number++;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $type
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function element(array $type, string $id, float $x, float $y, float $w, float $h, array $extra): array
    {
        $style = $type['style'] ?? null;

        if (! empty($type['icon'])) {
            $style = [...(array) $style, 'icon' => $type['key']];
        }

        return array_filter([
            'id' => $id,
            'kind' => $type['kind'],
            'layer' => $type['layer'],
            'type' => $type['key'],
            'x' => round($x, 1),
            'y' => round($y, 1),
            'w' => round($w, 1),
            'h' => round($h, 1),
            'rotation' => 0,
            'style' => $style,
            ...(array) ($type['defaults'] ?? []),
            ...$extra,
        ], fn ($v) => $v !== null);
    }

    /** `e` + 8 base-36 characters: the editor's scheme, so ids never collide in style. */
    public static function id(): string
    {
        $alphabet = '0123456789abcdefghijklmnopqrstuvwxyz';
        $id = 'e';

        for ($i = 0; $i < 8; $i++) {
            $id .= $alphabet[random_int(0, 35)];
        }

        return $id;
    }

    /** A, B, … Z, AA, AB, … — row 0 is "A". */
    public static function rowLabel(int $index): string
    {
        $label = '';
        $index++;

        while ($index > 0) {
            $index--;
            $label = chr(65 + $index % 26).$label;
            $index = intdiv($index, 26);
        }

        return $label;
    }

    private static function rowIndex(string $label): int
    {
        $label = strtoupper(preg_replace('/[^A-Za-z]/', '', $label) ?: 'A');
        $index = 0;

        foreach (str_split($label) as $char) {
            $index = $index * 26 + (ord($char) - 64);
        }

        return $index - 1;
    }
}
