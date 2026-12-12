<?php

namespace App\Domain\Plans;

/**
 * Where a catalogue type's seats go (root docs/28 §15.2).
 *
 * The editor has a TypeScript copy of this, used to reseat a table while it
 * is resized; this one serves the generators. The duplication is deliberate
 * and harmless: readers draw the stored seats and never apply a rule, so if
 * the two ever disagree, the only effect is a seat a few centimetres off.
 * Keep them in step all the same: same order (clockwise from the top), same
 * labels, same 35 cm from the table's edge.
 */
final class SeatRules
{
    /** From a table's edge to the centre of its chair. */
    public const OFFSET = 35;

    /**
     * @param  array<string, mixed>|null  $rule
     * @return array<int, array<string, mixed>>
     */
    public static function place(?array $rule, float $w, float $h, string $elementId, ?string $rowLabel = null, ?string $section = null, ?string $chair = null): array
    {
        $positions = match ($rule['type'] ?? null) {
            'around' => self::around((int) ($rule['count'] ?? 0), $w, $h),
            'sides' => self::sides((float) ($rule['spacing'] ?? 60), (bool) ($rule['ends'] ?? false), $w, $h),
            'row' => self::row((float) ($rule['spacing'] ?? 50), $w),
            'single' => [[0.0, 0.0, 0.0]],
            default => [],
        };

        $seats = [];

        foreach ($positions as $i => [$x, $y, $rotation]) {
            $n = $i + 1;
            $seat = [
                'id' => "{$elementId}.s{$n}",
                'x' => round($x, 1),
                'y' => round($y, 1),
                'rotation' => round($rotation, 1),
                'label' => ($rule['type'] ?? null) === 'row' ? ($rowLabel ?? '').$n : (string) $n,
            ];

            if ($section !== null && $section !== '') {
                $seat['section'] = $section;
            }

            if ($chair !== null && $chair !== '') {
                $seat['chair'] = $chair;
            }

            $seats[] = $seat;
        }

        return $seats;
    }

    /** @return array<int, array{0: float, 1: float, 2: float}> */
    private static function around(int $count, float $w, float $h): array
    {
        $count = max(0, min($count, PlanDocumentNormalizer::MAX_SEATS_PER_ELEMENT));
        $radius = max($w, $h) / 2 + self::OFFSET;
        $out = [];

        for ($i = 0; $i < $count; $i++) {
            $theta = $i * 2 * M_PI / $count;
            $out[] = [$radius * sin($theta), -$radius * cos($theta), rad2deg($theta)];
        }

        return $out;
    }

    /** @return array<int, array{0: float, 1: float, 2: float}> */
    private static function sides(float $spacing, bool $ends, float $w, float $h): array
    {
        $xs = self::along($spacing, $w);
        $top = -($h / 2 + self::OFFSET);
        $bottom = $h / 2 + self::OFFSET;
        $out = [];

        foreach ($xs as $x) {
            $out[] = [$x, $top, 0.0];
        }

        if ($ends) {
            $out[] = [$w / 2 + self::OFFSET, 0.0, 90.0];
        }

        foreach (array_reverse($xs) as $x) {
            $out[] = [$x, $bottom, 180.0];
        }

        if ($ends) {
            $out[] = [-($w / 2 + self::OFFSET), 0.0, 270.0];
        }

        return $out;
    }

    /** @return array<int, array{0: float, 1: float, 2: float}> */
    private static function row(float $spacing, float $w): array
    {
        return array_map(fn (float $x) => [$x, 0.0, 0.0], self::along($spacing, $w));
    }

    /**
     * Centres of `floor(w / spacing)` seats spread along a length, the
     * leftover shared equally at both ends.
     *
     * @return array<int, float>
     */
    private static function along(float $spacing, float $w): array
    {
        if ($spacing <= 0) {
            return [];
        }

        $n = min((int) floor($w / $spacing), PlanDocumentNormalizer::MAX_SEATS_PER_ELEMENT);
        $offset = ($w - $n * $spacing) / 2;
        $out = [];

        for ($i = 0; $i < $n; $i++) {
            $out[] = -$w / 2 + $offset + $spacing / 2 + $i * $spacing;
        }

        return $out;
    }
}
