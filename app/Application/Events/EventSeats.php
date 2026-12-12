<?php

namespace App\Application\Events;

use App\Application\Plans\PlanStore;
use App\Domain\Plans\PlanOwner;
use App\Models\EventPlan;

/**
 * The seats an event's CURRENT plan holds, with what a person reads on a
 * ticket: "C12" in a row, "7 · 4" at table 7. Seating and selling check a
 * seat against this, never against an older version.
 */
class EventSeats
{
    public function __construct(private PlanStore $store) {}

    /** @return array<string, array{label: string, section: string, element: ?string}> */
    public function of(EventPlan $plan): array
    {
        $latest = $this->store->latest(PlanOwner::EVENT, (string) $plan->id);
        $seats = [];

        foreach ($latest?->document['elements'] ?? [] as $element) {
            $elementLabel = $element['label'] ?? null;
            // A row's seats already carry the row ("C12"); a table's do not ("4").
            // Decided by what the element IS, never by comparing the strings:
            // table "1" and its seat "10" share a prefix, and that seat must
            // still read "1 · 10", not "10" (which is also table 10's name).
            $isRow = is_string($element['props']['row_label'] ?? null) && $element['props']['row_label'] !== '';

            foreach ($element['seats'] ?? [] as $seat) {
                $label = (string) ($seat['label'] ?? '');

                $full = ! $isRow && $elementLabel !== null && $elementLabel !== ''
                    ? "{$elementLabel} · {$label}"
                    : $label;

                $seats[$seat['id']] = [
                    'label' => mb_substr($full, 0, 60),
                    'section' => (string) ($seat['section'] ?? ''),
                    'element' => $elementLabel,
                ];
            }
        }

        return $seats;
    }
}
