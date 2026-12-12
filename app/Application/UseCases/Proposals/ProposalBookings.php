<?php

namespace App\Application\UseCases\Proposals;

use App\Application\UseCases\Events\BookResourceUseCase;
use App\Models\Admin;
use App\Models\Proposal;
use App\Models\Resource;
use App\Models\ResourceBooking;
use App\Models\SpaceLayout;
use Carbon\CarbonImmutable;

/**
 * The date a proposal names (root docs/32 §4.1, §4.2): the deal's booking of
 * the proposal's resource for its days, placed through BookResourceUseCase —
 * so "the same date is never sold twice" holds for proposals too.
 *
 * A space's event plan starts from its first active layout, the one a
 * booking form would suggest; staff change it on the event.
 */
class ProposalBookings
{
    public function __construct(private BookResourceUseCase $book) {}

    /** Whether the proposal names a resource and its days. */
    public function names(Proposal $proposal): bool
    {
        return $proposal->resource_id !== null && $proposal->starts_on !== null;
    }

    /** The deal's live booking of this resource for exactly these days, if any. */
    public function existing(Proposal $proposal): ?ResourceBooking
    {
        [$starts, $ends] = $this->range($proposal);

        return ResourceBooking::query()
            ->where('deal_id', $proposal->deal_id)
            ->where('resource_id', $proposal->resource_id)
            ->where('starts_at', $starts)
            ->where('ends_at', $ends)
            ->where('state', '!=', ResourceBooking::RELEASED)
            ->orderBy('created_at')
            ->get()
            ->first(fn (ResourceBooking $b) => $b->effectiveState() !== ResourceBooking::RELEASED);
    }

    /**
     * Books the days: held until `$holdUntil`, or confirmed. A taken date is
     * BookResourceUseCase's 409 `date_taken`.
     */
    public function book(Proposal $proposal, string $state, ?CarbonImmutable $holdUntil, ?Admin $admin): ResourceBooking
    {
        $resource = Resource::query()->findOrFail($proposal->resource_id);
        [$starts, $ends] = $this->range($proposal);

        $layout = $resource->kind === Resource::SPACE
            ? SpaceLayout::query()->where('resource_id', $resource->id)->where('is_active', true)->where('current_version', '>', 0)->orderBy('position')->first()
            : null;

        return $this->book->execute($resource, $proposal->deal, $starts, $ends, array_filter([
            'state' => $state,
            'layout' => $layout,
            'hold_until' => $holdUntil,
            'title' => null,
        ], fn ($v) => $v !== null), $admin?->id);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} first day's midnight, the midnight after the last day */
    public function range(Proposal $proposal): array
    {
        $starts = CarbonImmutable::parse($proposal->starts_on->toDateString())->startOfDay();
        $ends = CarbonImmutable::parse(($proposal->ends_on ?? $proposal->starts_on)->toDateString())->startOfDay()->addDay();

        return [$starts, $ends];
    }
}
