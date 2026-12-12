<?php

namespace App\Application\UseCases\Events;

use App\Domain\Exceptions\EventConflictException;
use App\Models\Deal;
use App\Models\Resource;
use App\Models\ResourceBooking;
use App\Models\SeatSale;
use Illuminate\Support\Facades\DB;

/**
 * Confirming, extending and releasing a booking (root docs/28 §3.2).
 *
 * - A hold past its expiry is released, here as everywhere: it can be
 *   neither confirmed nor extended. Book the date again.
 * - Confirming or extending a live hold still re-checks the dates under the
 *   resource's lock.
 * - **Losing a deal releases its holds, never its confirmed bookings.** A
 *   signed contract must not disappear because someone dragged a card; a
 *   confirmed booking is released only by an explicit action.
 * - An event with live seat sales is not released: cancel the sales first.
 */
class ChangeBookingStateUseCase
{
    public function confirm(ResourceBooking $booking): ResourceBooking
    {
        // A lapsed hold reads as released everywhere; it is released here
        // too, whether or not bookings:expire-holds has run yet. Otherwise
        // the same click would work at 10:05 and fail at 11:05.
        if ($booking->effectiveState() === ResourceBooking::RELEASED) {
            throw new EventConflictException(__('events.booking_released'), 'released');
        }

        return $this->underLock($booking, function (ResourceBooking $locked, Resource $resource) {
            BookResourceUseCase::assertFree($resource, $locked->starts_at, $locked->ends_at, (string) $locked->id);
            $locked->update(['state' => ResourceBooking::CONFIRMED, 'hold_expires_at' => null]);
        });
    }

    public function extendHold(ResourceBooking $booking, int $days): ResourceBooking
    {
        if ($booking->effectiveState() === ResourceBooking::RELEASED) {
            throw new EventConflictException(__('events.booking_released'), 'released');
        }

        if ($booking->state !== ResourceBooking::HELD) {
            throw new EventConflictException(__('events.not_a_hold'), 'not_held');
        }

        return $this->underLock($booking, function (ResourceBooking $locked, Resource $resource) use ($days) {
            BookResourceUseCase::assertFree($resource, $locked->starts_at, $locked->ends_at, (string) $locked->id);
            $locked->update(['hold_expires_at' => now()->addDays($days)]);
        });
    }

    public function release(ResourceBooking $booking, string $reason = 'manual'): ResourceBooking
    {
        if ($booking->state === ResourceBooking::RELEASED) {
            return $booking;
        }

        $liveSales = $booking->plan === null ? 0 : SeatSale::query()
            ->where('event_plan_id', $booking->plan->id)
            ->where('payment_state', '!=', SeatSale::CANCELLED)
            ->count();

        if ($liveSales > 0) {
            throw new EventConflictException(trans_choice('events.has_sales', $liveSales, ['count' => $liveSales]), 'has_sales', ['sales' => $liveSales]);
        }

        $booking->update([
            'state' => ResourceBooking::RELEASED,
            'released_at' => now(),
            'release_reason' => $reason,
        ]);

        return $booking;
    }

    /**
     * A deal lost or deleted lets its HOLDS go. Confirmed bookings stay until
     * someone releases them on purpose. Row by row, so each is audited.
     */
    public function releaseDealHolds(Deal $deal, string $reason): int
    {
        $holds = ResourceBooking::query()
            ->where('deal_id', $deal->id)
            ->where('state', ResourceBooking::HELD)
            ->get();

        foreach ($holds as $hold) {
            $hold->update([
                'state' => ResourceBooking::RELEASED,
                'released_at' => now(),
                'release_reason' => $reason,
            ]);
        }

        return $holds->count();
    }

    /**
     * Tidying, not the rule: a lapsed hold already stops blocking at its
     * expiry (ResourceBooking::scopeBlocking). This only makes the state say
     * so, for whoever reads the table.
     */
    public function expireLapsedHolds(): int
    {
        $lapsed = ResourceBooking::query()
            ->where('state', ResourceBooking::HELD)
            ->where('hold_expires_at', '<=', now())
            ->get();

        foreach ($lapsed as $hold) {
            $hold->update([
                'state' => ResourceBooking::RELEASED,
                'released_at' => $hold->hold_expires_at,
                'release_reason' => 'expired',
            ]);
        }

        return $lapsed->count();
    }

    /** @param callable(ResourceBooking, Resource): void $change */
    private function underLock(ResourceBooking $booking, callable $change): ResourceBooking
    {
        return DB::transaction(function () use ($booking, $change) {
            $resource = Resource::whereKey($booking->resource_id)->lockForUpdate()->firstOrFail();
            $locked = ResourceBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            $change($locked, $resource);

            return $locked->refresh();
        });
    }
}
