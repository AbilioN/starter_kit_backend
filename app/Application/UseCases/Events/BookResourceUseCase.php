<?php

namespace App\Application\UseCases\Events;

use App\Application\UseCases\Plans\SavePlanDocumentUseCase;
use App\Domain\Exceptions\EventConflictException;
use App\Helpers\Settings;
use App\Models\Deal;
use App\Models\EventPlan;
use App\Models\Resource;
use App\Models\ResourceBooking;
use App\Models\SpaceLayout;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Takes a resource for a date range (root docs/28 §3.2) — the one way a
 * booking is made.
 *
 * **The same date can never be sold twice.** Inside one transaction the
 * resource's own row is locked, then every blocking booking is read —
 * whoever owns it, never through a row rule — and only then is the new one
 * inserted. Two people clicking the same Saturday at the same moment queue
 * on that lock; the second one finds the first one's booking.
 *
 * A space gets its event plan at the same time, copied from the chosen
 * layout (§6: booking copies the layout; editing the template afterwards
 * never changes the event).
 */
class BookResourceUseCase
{
    public function __construct(
        private SavePlanDocumentUseCase $plans,
    ) {}

    /**
     * @param  array{title?: ?string, state?: string, hold_days?: ?int, hold_until?: ?CarbonInterface, layout?: ?SpaceLayout, sells_seats?: bool}  $options  `hold_until` sets the hold's end exactly (a proposal's validity, root docs/32 §4.1)
     */
    public function execute(Resource $resource, ?Deal $deal, CarbonInterface $startsAt, CarbonInterface $endsAt, array $options, ?string $adminId): ResourceBooking
    {
        if (! $resource->is_active) {
            throw new EventConflictException(__('events.resource_retired'), 'resource_retired');
        }

        if ($deal !== null && $deal->lost_at !== null) {
            throw new EventConflictException(__('events.deal_lost'), 'deal_lost');
        }

        $state = $options['state'] ?? ResourceBooking::HELD;
        $holdDays = $options['hold_days'] ?? $resource->default_hold_days;
        $layout = $options['layout'] ?? null;

        if ($layout !== null && (string) $layout->resource_id !== (string) $resource->id) {
            throw new EventConflictException(__('events.layout_of_other_space'), 'layout_mismatch');
        }

        $holdUntil = $options['hold_until'] ?? now()->addDays($holdDays);

        return DB::transaction(function () use ($resource, $deal, $startsAt, $endsAt, $state, $holdUntil, $layout, $options, $adminId) {
            $locked = Resource::whereKey($resource->id)->lockForUpdate()->firstOrFail();

            self::assertFree($locked, $startsAt, $endsAt);

            $booking = ResourceBooking::create([
                'resource_id' => $locked->id,
                'deal_id' => $deal?->id,
                'title' => $options['title'] ?? $deal?->title,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'state' => $state,
                'hold_expires_at' => $state === ResourceBooking::HELD ? $holdUntil : null,
                'created_by_admin_id' => $adminId,
            ]);

            if ($locked->kind === Resource::SPACE) {
                $plan = EventPlan::create([
                    'booking_id' => $booking->id,
                    'structure_version' => $locked->structure_version,
                    'sells_seats' => (bool) ($options['sells_seats'] ?? false),
                    'currency' => (string) Settings::get('crm.currency', 'EUR'),
                ]);

                if ($layout !== null) {
                    $this->plans->copyLayoutIntoEvent($layout, $plan, $adminId);
                }
            }

            return $booking->refresh();
        });
    }

    /**
     * Refuses a range that touches a blocking booking of this resource, the
     * resource's buffers included. Call it with the resource row LOCKED.
     *
     * Reads every booking, whoever owns it: a seller who cannot read a
     * colleague's deal must still be stopped from booking its Saturday. The
     * refusal names the dates, never the deal.
     */
    public static function assertFree(Resource $resource, CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $exceptId = null): void
    {
        $gap = (int) $resource->buffer_before_minutes + (int) $resource->buffer_after_minutes;

        $conflict = ResourceBooking::query()
            ->where('resource_id', $resource->id)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->blocking()
            ->where('starts_at', '<', $endsAt->copy()->addMinutes($gap))
            ->where('ends_at', '>', $startsAt->copy()->subMinutes($gap))
            ->orderBy('starts_at')
            ->first();

        if ($conflict !== null) {
            // A day booking ends at the midnight after its last day: say the
            // last day, not the morning after it.
            $from = $conflict->starts_at->toDateString();
            $endsAtMidnight = $conflict->ends_at->format('H:i:s') === '00:00:00' && $conflict->ends_at->gt($conflict->starts_at);
            $to = ($endsAtMidnight ? $conflict->ends_at->copy()->subDay() : $conflict->ends_at)->toDateString();

            throw new EventConflictException($from === $to
                ? __('events.date_taken_day', ['date' => $from])
                : __('events.date_taken', ['from' => $from, 'to' => $to]), 'date_taken', [
                    'starts_at' => $conflict->starts_at->toIso8601String(),
                    'ends_at' => $conflict->ends_at->toIso8601String(),
                    'state' => $conflict->state,
                ]);
        }
    }
}
