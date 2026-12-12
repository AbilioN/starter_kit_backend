<?php

namespace App\Application\Payments;

use App\Application\Menus\EventMenus;
use App\Application\Menus\MenuServing;
use App\Domain\Plans\PlanSummaryCalculator;
use App\Models\ResourceBooking;

/**
 * What the plan builder starts from (root docs/31 §4.5): the menu's
 * `estimated_total` (docs/30 §4.5) and the event plan's `extras_total`
 * (docs/28 §14), nulls as zero, and their sum. A suggestion staff edit,
 * never a price.
 */
class SuggestedTotal
{
    public function __construct(
        private EventMenus $menus,
        private MenuServing $serving,
    ) {}

    /** @return array{menu_estimate: string, extras_total: string, sum: string} */
    public function of(ResourceBooking $booking): array
    {
        $menu = $this->menus->read($booking);
        $estimate = $this->serving->serve(
            $this->menus->selection($menu),
            $this->menus->forView($menu),
            $this->serving->guests($booking->plan),
        )['summary']['estimated_total'];

        $menuCents = $estimate === null ? 0 : PlanSummaryCalculator::cents($estimate);
        $extrasCents = $booking->plan?->extras_total === null ? 0 : PlanSummaryCalculator::cents($booking->plan->extras_total);

        return [
            'menu_estimate' => PlanSummaryCalculator::money($menuCents),
            'extras_total' => PlanSummaryCalculator::money($extrasCents),
            'sum' => PlanSummaryCalculator::money($menuCents + $extrasCents),
        ];
    }
}
