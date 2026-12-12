<?php

namespace App\Domain\Plans;

/**
 * Who a plan document belongs to (root docs/28 §6). The owner decides which
 * layers the document may hold: a structure is the room's shell; a layout or
 * an event plan is what is put in it.
 */
final class PlanOwner
{
    public const STRUCTURE = 'structure';

    public const LAYOUT = 'layout';

    public const EVENT = 'event';

    public const ALL = [self::STRUCTURE, self::LAYOUT, self::EVENT];

    /** @return array<int, string> */
    public static function layers(string $owner): array
    {
        return $owner === self::STRUCTURE ? ['structure'] : ['furniture', 'annotation'];
    }

    /** An empty room: what version 0 of a structure reads as. */
    public static function emptyDocument(int $w = 2000, int $h = 1500): array
    {
        return ['schema' => 1, 'unit' => 'cm', 'bounds' => ['w' => $w, 'h' => $h], 'icons' => (object) [], 'elements' => []];
    }
}
