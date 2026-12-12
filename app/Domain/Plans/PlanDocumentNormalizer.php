<?php

namespace App\Domain\Plans;

/**
 * Validates a plan document and rebuilds it from known fields only (root
 * docs/28 §4.2 and §15.1).
 *
 * Every document passes through here before it is stored, whoever produced
 * it: the editor, a generator, a copy, later the AI. Rebuilding rather than
 * merely checking is deliberate: a key this class does not know is dropped,
 * so the store never becomes a place to park arbitrary payloads, and every
 * reader (Konva, a Flutter CustomPainter) only ever meets the format it was
 * written for. Numbers are rounded to 0.1 cm.
 *
 * The limits are the doc's: 3 000 elements, 1 MB of JSON, unique ids, the
 * centre inside the room, plain-text labels, hex colours, icon paths of at
 * most 4 KB made only of SVG path characters.
 */
final class PlanDocumentNormalizer
{
    public const KINDS = ['rect', 'circle', 'ellipse', 'polyline', 'polygon', 'arc', 'text', 'icon'];

    public const SEAT_MODES = ['none', 'single', 'around', 'sides'];

    public const MAX_ELEMENTS = 3000;

    public const MAX_BYTES = 1048576;

    public const MAX_SEATS_PER_ELEMENT = 200;

    public const MAX_SEATS = 10000;

    public const MIN_SIDE = 100;

    public const MAX_SIDE = 50000;

    private const MAX_ICONS = 100;

    private const MAX_ERRORS = 50;

    private const ID = '/^[A-Za-z0-9_-]{1,40}$/';

    private const KEY = '/^[a-z0-9_]{1,40}$/';

    private const HEX = '/^#[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/';

    private const PATH = '/^[MmLlHhVvCcSsQqTtAaZz0-9eE.,\s+-]+$/';

    private const CONTROL = '/[\x00-\x08\x0B-\x1F\x7F]/';

    /** @var array<string, string> */
    private array $errors = [];

    /**
     * @param  array{w: int|float, h: int|float}|null  $bounds  the room's size, forced onto a layout or
     *                                                          event document; null for a structure, which
     *                                                          defines it
     * @return array<string, mixed>
     *
     * @throws InvalidPlanDocumentException
     */
    public function normalize(mixed $document, string $owner, ?array $bounds = null): array
    {
        $this->errors = [];

        if (! is_array($document) || array_is_list($document) && $document !== []) {
            $this->fail('document', 'not_object');
            $this->throwIfInvalid();
        }

        if (strlen((string) json_encode($document)) > self::MAX_BYTES) {
            $this->fail('document', 'too_large');
            $this->throwIfInvalid();
        }

        if ((int) ($document['schema'] ?? 0) !== 1) {
            $this->fail('document.schema', 'schema');
        }

        if (($document['unit'] ?? 'cm') !== 'cm') {
            $this->fail('document.unit', 'unit');
        }

        $bounds = $bounds === null ? $this->bounds($document['bounds'] ?? null) : [
            'w' => $this->round($bounds['w']),
            'h' => $this->round($bounds['h']),
        ];

        $icons = $this->icons($document['icons'] ?? []);

        $elements = $document['elements'] ?? [];

        if (! is_array($elements) || ! array_is_list($elements)) {
            $this->fail('document.elements', 'not_list');
            $elements = [];
        }

        if (count($elements) > self::MAX_ELEMENTS) {
            $this->fail('document.elements', 'too_many_elements', ['max' => self::MAX_ELEMENTS]);
            $this->throwIfInvalid();
        }

        $layers = PlanOwner::layers($owner);
        $ids = [];
        $seatTotal = 0;
        $out = [];
        $usedIcons = [];

        foreach ($elements as $i => $element) {
            $normalised = $this->element($element, "document.elements.{$i}", $layers, $bounds, $icons);

            if ($normalised === null) {
                continue;
            }

            if (isset($ids[$normalised['id']])) {
                $this->fail("document.elements.{$i}.id", 'duplicate_id');
            }

            $ids[$normalised['id']] = true;
            $seatTotal += count($normalised['seats'] ?? []);

            if (isset($normalised['style']['icon'])) {
                $usedIcons[$normalised['style']['icon']] = true;
            }

            $out[] = $normalised;
        }

        if ($seatTotal > self::MAX_SEATS) {
            $this->fail('document.elements', 'too_many_seats', ['max' => self::MAX_SEATS]);
        }

        $this->throwIfInvalid();

        // Only the icons something draws: a plan stays as small as it can be.
        $icons = array_intersect_key($icons, $usedIcons);

        return [
            'schema' => 1,
            'unit' => 'cm',
            'bounds' => $bounds,
            'icons' => $icons === [] ? (object) [] : $icons,
            'elements' => $out,
        ];
    }

    /**
     * One element, rebuilt. Exposed for the generators, which validate what
     * they produce before handing it to an editor.
     *
     * @param  array<int, string>  $layers
     * @param  array{w: float, h: float}|null  $bounds  null skips the "inside the room" check
     * @param  array<string, string>  $icons
     * @return array<string, mixed>|null
     */
    public function element(mixed $element, string $path, array $layers, ?array $bounds, array $icons): ?array
    {
        if (! is_array($element)) {
            $this->fail($path, 'not_object');

            return null;
        }

        $id = $element['id'] ?? null;

        if (! is_string($id) || ! preg_match(self::ID, $id)) {
            $this->fail("{$path}.id", 'id');

            return null;
        }

        $kind = $element['kind'] ?? null;

        if (! in_array($kind, self::KINDS, true)) {
            $this->fail("{$path}.kind", 'kind');

            return null;
        }

        $layer = $element['layer'] ?? null;

        if (! in_array($layer, $layers, true)) {
            $this->fail("{$path}.layer", 'layer', ['layers' => implode(', ', $layers)]);
        }

        $out = ['id' => $id, 'kind' => $kind, 'layer' => $layer];

        $type = $element['type'] ?? null;

        if ($type !== null) {
            if (! is_string($type) || ! preg_match(self::KEY, $type)) {
                $this->fail("{$path}.type", 'key');
            } else {
                $out['type'] = $type;
            }
        }

        $label = $this->text($element['label'] ?? null, 120, "{$path}.label");

        if ($label !== null && $label !== '') {
            $out['label'] = $label;
        }

        $out['x'] = $this->number($element['x'] ?? null, "{$path}.x", $bounds === null ? -self::MAX_SIDE : 0, $bounds['w'] ?? self::MAX_SIDE);
        $out['y'] = $this->number($element['y'] ?? null, "{$path}.y", $bounds === null ? -self::MAX_SIDE : 0, $bounds['h'] ?? self::MAX_SIDE);
        $out['w'] = $this->number($element['w'] ?? null, "{$path}.w", 0.1, self::MAX_SIDE);
        $out['h'] = $this->number($element['h'] ?? null, "{$path}.h", 0.1, self::MAX_SIDE);
        $out['rotation'] = $this->rotation($element['rotation'] ?? 0, "{$path}.rotation");

        $style = $this->style($element['style'] ?? null, "{$path}.style", $icons);

        if ($style !== null) {
            $out['style'] = $style;
        }

        $props = $this->props($element['props'] ?? null, "{$path}.props");

        if ($props !== null) {
            $this->seatProps($props, "{$path}.props");
            $out['props'] = $props;
        }

        match ($kind) {
            'polyline', 'polygon' => $this->points($element, $kind, $path, $out),
            'arc' => $this->arc($element, $path, $out),
            'text' => $this->textElement($element, $path, $out),
            default => null,
        };

        if (isset($element['zone'])) {
            if (! in_array($kind, ['rect', 'circle', 'ellipse', 'polygon'], true) || ! is_array($element['zone'])) {
                $this->fail("{$path}.zone", 'zone');
            } else {
                $out['zone'] = [
                    'standing_per_m2' => $this->number($element['zone']['standing_per_m2'] ?? null, "{$path}.zone.standing_per_m2", 0, 10),
                ];
            }
        }

        $seats = $this->seats($element['seats'] ?? null, $id, "{$path}.seats");

        if ($seats !== []) {
            $out['seats'] = $seats;
        }

        return $out;
    }

    /** @return array<string, string> errors collected by element(), then cleared */
    public function takeErrors(): array
    {
        $errors = $this->errors;
        $this->errors = [];

        return $errors;
    }

    /** @return array{w: float, h: float} */
    private function bounds(mixed $bounds): array
    {
        if (! is_array($bounds)) {
            $this->fail('document.bounds', 'bounds');

            return ['w' => 2000.0, 'h' => 1500.0];
        }

        return [
            'w' => $this->number($bounds['w'] ?? null, 'document.bounds.w', self::MIN_SIDE, self::MAX_SIDE),
            'h' => $this->number($bounds['h'] ?? null, 'document.bounds.h', self::MIN_SIDE, self::MAX_SIDE),
        ];
    }

    /** @return array<string, string> */
    private function icons(mixed $icons): array
    {
        if ($icons === null || $icons === [] || $icons instanceof \stdClass && get_object_vars($icons) === []) {
            return [];
        }

        if ($icons instanceof \stdClass) {
            $icons = get_object_vars($icons);
        }

        if (! is_array($icons) || array_is_list($icons)) {
            $this->fail('document.icons', 'not_object');

            return [];
        }

        if (count($icons) > self::MAX_ICONS) {
            $this->fail('document.icons', 'too_many_icons', ['max' => self::MAX_ICONS]);

            return [];
        }

        $out = [];

        foreach ($icons as $key => $path) {
            if (! is_string($key) || ! preg_match(self::KEY, $key)) {
                $this->fail('document.icons', 'key');

                continue;
            }

            if (! is_string($path) || strlen($path) > 4096 || ! preg_match(self::PATH, $path)) {
                $this->fail("document.icons.{$key}", 'icon_path');

                continue;
            }

            $out[$key] = $path;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function style(mixed $style, string $path, array $icons): ?array
    {
        if ($style === null) {
            return null;
        }

        if (! is_array($style)) {
            $this->fail($path, 'not_object');

            return null;
        }

        $out = [];

        foreach (['fill', 'stroke'] as $colour) {
            $value = $style[$colour] ?? null;

            if ($value === null) {
                $out[$colour] = null;
            } elseif (! is_string($value) || ! preg_match(self::HEX, $value)) {
                $this->fail("{$path}.{$colour}", 'colour');
            } else {
                $out[$colour] = strtoupper($value);
            }
        }

        if (isset($style['stroke_width'])) {
            $out['stroke_width'] = $this->number($style['stroke_width'], "{$path}.stroke_width", 0, 100);
        }

        $icon = $style['icon'] ?? null;

        if ($icon !== null) {
            if (! is_string($icon) || ! isset($icons[$icon])) {
                $this->fail("{$path}.icon", 'icon_missing');
            } else {
                $out['icon'] = $icon;
            }
        }

        return $out;
    }

    /** @return array<string, scalar|null>|null */
    private function props(mixed $props, string $path): ?array
    {
        if ($props === null || $props === []) {
            return null;
        }

        if (! is_array($props) || array_is_list($props)) {
            $this->fail($path, 'not_object');

            return null;
        }

        if (count($props) > 20) {
            $this->fail($path, 'too_many_props');

            return null;
        }

        $out = [];

        foreach ($props as $key => $value) {
            if (! is_string($key) || ! preg_match(self::KEY, $key)) {
                $this->fail($path, 'key');

                continue;
            }

            if (is_string($value)) {
                $out[$key] = $this->text($value, 200, "{$path}.{$key}");
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $out[$key] = $value;
            } else {
                $this->fail("{$path}.{$key}", 'scalar');
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * A shape's seat choice (§15.7). The seats stored beside it are what
     * count; this only keeps the choice the editor reopens with from
     * contradicting them in shape.
     *
     * @param  array<string, mixed>  $props
     */
    private function seatProps(array $props, string $path): void
    {
        if (array_key_exists('seat_mode', $props) && ! in_array($props['seat_mode'], self::SEAT_MODES, true)) {
            $this->fail("{$path}.seat_mode", 'seat_mode', ['modes' => implode(', ', self::SEAT_MODES)]);
        }

        if (array_key_exists('seat_count', $props)
            && (! is_int($props['seat_count']) || $props['seat_count'] < 1 || $props['seat_count'] > self::MAX_SEATS_PER_ELEMENT)) {
            $this->fail("{$path}.seat_count", 'seat_count', ['max' => self::MAX_SEATS_PER_ELEMENT]);
        }
    }

    /** @param array<string, mixed> $out */
    private function points(array $element, string $kind, string $path, array &$out): void
    {
        $points = $element['points'] ?? null;
        $min = $kind === 'polygon' ? 3 : 2;

        if (! is_array($points) || ! array_is_list($points) || count($points) < $min || count($points) > 1000) {
            $this->fail("{$path}.points", 'points', ['min' => $min]);

            return;
        }

        $out['points'] = [];

        foreach ($points as $j => $point) {
            if (! is_array($point) || count($point) !== 2 || ! array_is_list($point)) {
                $this->fail("{$path}.points.{$j}", 'point');

                return;
            }

            $out['points'][] = [
                $this->number($point[0], "{$path}.points.{$j}", -self::MAX_SIDE, self::MAX_SIDE),
                $this->number($point[1], "{$path}.points.{$j}", -self::MAX_SIDE, self::MAX_SIDE),
            ];
        }

        if ($kind === 'polyline') {
            $out['thickness'] = $this->number($element['thickness'] ?? 20, "{$path}.thickness", 1, 500);
        }
    }

    /** @param array<string, mixed> $out */
    private function arc(array $element, string $path, array &$out): void
    {
        $out['angle'] = $this->number($element['angle'] ?? 90, "{$path}.angle", 1, 360);
        $leaves = $element['leaves'] ?? 1;

        if (! in_array($leaves, [1, 2], true)) {
            $this->fail("{$path}.leaves", 'leaves');
        } else {
            $out['leaves'] = $leaves;
        }
    }

    /** @param array<string, mixed> $out */
    private function textElement(array $element, string $path, array &$out): void
    {
        $out['text'] = $this->text($element['text'] ?? '', 500, "{$path}.text", allowNewlines: true) ?? '';
        $out['font_size'] = $this->number($element['font_size'] ?? 30, "{$path}.font_size", 5, 1000);
    }

    /** @return array<int, array<string, mixed>> */
    private function seats(mixed $seats, string $elementId, string $path): array
    {
        if ($seats === null || $seats === []) {
            return [];
        }

        if (! is_array($seats) || ! array_is_list($seats)) {
            $this->fail($path, 'not_list');

            return [];
        }

        if (count($seats) > self::MAX_SEATS_PER_ELEMENT) {
            $this->fail($path, 'too_many_element_seats', ['max' => self::MAX_SEATS_PER_ELEMENT]);

            return [];
        }

        $pattern = '/^'.preg_quote($elementId, '/').'\.s\d{1,4}$/';
        $out = [];
        $ids = [];

        foreach ($seats as $k => $seat) {
            $seatPath = "{$path}.{$k}";

            if (! is_array($seat)) {
                $this->fail($seatPath, 'not_object');

                continue;
            }

            $id = $seat['id'] ?? null;

            if (! is_string($id) || ! preg_match($pattern, $id)) {
                $this->fail("{$seatPath}.id", 'seat_id', ['element' => $elementId]);

                continue;
            }

            if (isset($ids[$id])) {
                $this->fail("{$seatPath}.id", 'duplicate_id');

                continue;
            }

            $ids[$id] = true;

            $normalised = [
                'id' => $id,
                'x' => $this->number($seat['x'] ?? null, "{$seatPath}.x", -self::MAX_SIDE, self::MAX_SIDE),
                'y' => $this->number($seat['y'] ?? null, "{$seatPath}.y", -self::MAX_SIDE, self::MAX_SIDE),
                'rotation' => $this->rotation($seat['rotation'] ?? 0, "{$seatPath}.rotation"),
            ];

            foreach (['label' => 20, 'section' => 40] as $field => $max) {
                $value = $this->text($seat[$field] ?? null, $max, "{$seatPath}.{$field}");

                if ($value !== null && $value !== '') {
                    $normalised[$field] = $value;
                }
            }

            $chair = $seat['chair'] ?? null;

            if ($chair !== null) {
                if (! is_string($chair) || ! preg_match(self::KEY, $chair)) {
                    $this->fail("{$seatPath}.chair", 'key');
                } else {
                    $normalised['chair'] = $chair;
                }
            }

            $out[] = $normalised;
        }

        return $out;
    }

    private function text(mixed $value, int $max, string $path, bool $allowNewlines = false): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            $this->fail($path, 'text');

            return null;
        }

        $value = trim((string) $value);

        if (mb_strlen($value) > $max) {
            $this->fail($path, 'text_length', ['max' => $max]);

            return null;
        }

        $control = $allowNewlines ? self::CONTROL : '/[\x00-\x1F\x7F]/';

        if (preg_match($control, $value)) {
            $this->fail($path, 'plain_text');

            return null;
        }

        return $value;
    }

    private function number(mixed $value, string $path, float $min, float $max): float
    {
        if (! is_int($value) && ! is_float($value) || is_float($value) && ! is_finite($value)) {
            $this->fail($path, 'number');

            return 0.0;
        }

        if ($value < $min || $value > $max) {
            $this->fail($path, 'range', ['min' => $min, 'max' => $max]);

            return 0.0;
        }

        return $this->round($value);
    }

    private function rotation(mixed $value, string $path): float
    {
        if (! is_int($value) && ! is_float($value) || is_float($value) && ! is_finite($value)) {
            $this->fail($path, 'number');

            return 0.0;
        }

        $value = fmod((float) $value, 360.0);

        return $this->round($value < 0 ? $value + 360.0 : $value);
    }

    private function round(int|float $value): float
    {
        return round((float) $value, 1);
    }

    /** @param array<string, mixed> $replace */
    private function fail(string $path, string $code, array $replace = []): void
    {
        if (count($this->errors) >= self::MAX_ERRORS || isset($this->errors[$path])) {
            return;
        }

        $this->errors[$path] = __("plans.document.{$code}", $replace);
    }

    private function throwIfInvalid(): void
    {
        if ($this->errors !== []) {
            $errors = $this->errors;
            $this->errors = [];

            throw new InvalidPlanDocumentException($errors);
        }
    }
}
