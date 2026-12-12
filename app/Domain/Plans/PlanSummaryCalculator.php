<?php

namespace App\Domain\Plans;

/**
 * What a plan holds, computed on every save (root docs/28 §7.1 and §15.3):
 * seats, standing capacity, area, seats per price section, counts by type,
 * and the bill of priced extras.
 *
 * Stored beside the version and copied into the owner's columns, so that no
 * list or filter ever needs to look inside a document.
 *
 * Counting chairs: the seats of a `table` or a `row` are chairs, each of the
 * model its seat names (`chair`, default the standard `chair`). A `seating`
 * element (a chair, a bench, an accessible place) counts as itself. Every
 * element also counts by its type. So twenty Tiffany chairs at the head table
 * appear as `chair_tiffany: 20`, priced if the tenant gave that type a price.
 */
final class PlanSummaryCalculator
{
    public const DEFAULT_CHAIR = 'chair';

    /**
     * @param  array<string, mixed>  $document  a normalised document
     * @param  array<string, array{category: string, label: string, unit_price: ?string}>  $catalogue  by key, retired types included
     * @return array<string, mixed>
     */
    public function summarize(array $document, string $owner, array $catalogue): array
    {
        $seats = 0;
        $standing = 0.0;
        $sections = [];
        $counts = [];
        $outlineArea = 0.0;
        $hasOutline = false;

        foreach ($document['elements'] as $element) {
            if ($element['layer'] === 'annotation') {
                continue;
            }

            $type = $element['type'] ?? null;
            $category = $type !== null ? ($catalogue[$type]['category'] ?? null) : null;

            if ($type !== null) {
                $counts[$type] = ($counts[$type] ?? 0) + 1;
            }

            if ($type === 'room_outline' && $element['kind'] === 'polygon') {
                $hasOutline = true;
                $outlineArea += self::area($element);
            }

            if (isset($element['zone'])) {
                $standing += self::area($element) / 10000 * (float) $element['zone']['standing_per_m2'];
            }

            if ($element['layer'] !== 'furniture') {
                continue;
            }

            foreach ($element['seats'] ?? [] as $seat) {
                $seats++;
                $section = $seat['section'] ?? '';
                $sections[$section] = ($sections[$section] ?? 0) + 1;

                // A table's, a row's or a shape's seats are chairs; a `seating`
                // element (a chair, a bench) counts as itself instead.
                if (in_array($category, ['table', 'row', 'shape'], true)) {
                    $model = $seat['chair'] ?? self::DEFAULT_CHAIR;
                    $counts[$model] = ($counts[$model] ?? 0) + 1;
                }
            }
        }

        ksort($sections);
        arsort($counts);

        [$extras, $extrasCents] = $this->extras($counts, $catalogue);

        $summary = [
            'element_count' => count($document['elements']),
            'seats' => $seats,
            'standing' => (int) floor($standing),
            'sections' => $sections === [] ? (object) [] : $sections,
            'counts' => array_map(fn ($type, $count) => ['type' => $type, 'count' => $count], array_keys($counts), $counts),
            'extras' => $extras,
            'extras_total' => self::money($extrasCents),
        ];

        if ($owner === PlanOwner::STRUCTURE) {
            $area = $hasOutline ? $outlineArea : $document['bounds']['w'] * $document['bounds']['h'];
            $summary['area_m2'] = round($area / 10000, 2);
        }

        return $summary;
    }

    /**
     * Area in cm² of a filled element, in its own frame (rotation does not
     * change an area).
     *
     * @param  array<string, mixed>  $element
     */
    public static function area(array $element): float
    {
        return match ($element['kind']) {
            'rect' => $element['w'] * $element['h'],
            'circle', 'ellipse' => M_PI * ($element['w'] / 2) * ($element['h'] / 2),
            'polygon' => self::shoelace($element['points'] ?? []),
            default => 0.0,
        };
    }

    /** @param array<int, array{0: float, 1: float}> $points */
    private static function shoelace(array $points): float
    {
        $sum = 0.0;
        $n = count($points);

        for ($i = 0; $i < $n; $i++) {
            [$x1, $y1] = $points[$i];
            [$x2, $y2] = $points[($i + 1) % $n];
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return abs($sum) / 2;
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, array{category: string, label: string, unit_price: ?string}>  $catalogue
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    private function extras(array $counts, array $catalogue): array
    {
        $lines = [];
        $total = 0;

        foreach ($counts as $type => $count) {
            $price = $catalogue[$type]['unit_price'] ?? null;

            if ($price === null) {
                continue;
            }

            $unit = self::cents($price);
            $line = $unit * $count;
            $total += $line;

            $lines[] = [
                'type' => $type,
                'label' => $catalogue[$type]['label'],
                'count' => $count,
                'unit_price' => self::money($unit),
                'total' => self::money($line),
            ];
        }

        return [$lines, $total];
    }

    /** Money as integer cents, so a bill never drifts by a float. */
    public static function cents(string|int|float $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
