<?php

namespace App\Application\UseCases\Events;

use App\Application\Events\EventSeats;
use App\Domain\Exceptions\EventConflictException;
use App\Domain\Plans\PlanSummaryCalculator;
use App\Models\Contact;
use App\Models\EventPlan;
use App\Models\EventSeatPrice;
use App\Models\ResourceBooking;
use App\Models\SeatAssignment;
use App\Models\SeatSale;
use App\Models\SeatSaleLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The box office (root docs/28 §14): staff sell specific seats to a buyer,
 * who is a contact; payment is recorded by hand.
 *
 * **The same seat is never sold twice.** The sale locks the event plan's
 * row, checks every requested seat against the CURRENT plan and against
 * every occupied seat, and only then inserts — all or nothing, so a buyer
 * never ends up with three of the four seats they asked for. The unique
 * index on (event_plan_id, seat_id) is the backstop.
 *
 * Each line copies the seat's label, section and price at the moment of
 * sale: a price changed later never rewrites a sale.
 */
class SellSeatsUseCase
{
    public function __construct(private EventSeats $seats) {}

    /** @param array<int, array{section: ?string, price: int|float|string}> $prices */
    public function setPrices(EventPlan $plan, array $prices): void
    {
        DB::transaction(function () use ($plan, $prices) {
            $keep = [];

            foreach ($prices as $row) {
                $section = trim((string) ($row['section'] ?? ''));
                $keep[] = $section;

                $existing = EventSeatPrice::where('event_plan_id', $plan->id)->where('section', $section)->first();
                $existing === null
                    ? EventSeatPrice::create(['event_plan_id' => $plan->id, 'section' => $section, 'price' => $row['price']])
                    : $existing->update(['price' => $row['price']]);
            }

            // Row by row, so the audit log records each price removed.
            EventSeatPrice::where('event_plan_id', $plan->id)->whereNotIn('section', $keep)->get()->each->delete();
        });
    }

    /** @param array<int, string> $seatIds */
    public function sell(EventPlan $plan, Contact $buyer, array $seatIds, string $paymentState, ?string $note, ?string $adminId): SeatSale
    {
        if (! $plan->sells_seats) {
            throw new EventConflictException(__('events.not_on_sale'), 'not_on_sale');
        }

        if ($plan->booking->effectiveState() === ResourceBooking::RELEASED) {
            throw new EventConflictException(__('events.booking_released'), 'released');
        }

        // A hold lapses on its own and frees the date. Tickets sold against
        // it would outlive the booking they were sold for.
        if ($plan->booking->state !== ResourceBooking::CONFIRMED) {
            throw new EventConflictException(__('events.not_confirmed'), 'not_confirmed');
        }

        $seatIds = array_values(array_unique($seatIds));

        return DB::transaction(function () use ($plan, $buyer, $seatIds, $paymentState, $note, $adminId) {
            EventPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();

            $seats = $this->seats->of($plan);
            $unknown = array_values(array_diff($seatIds, array_keys($seats)));

            if ($unknown !== []) {
                throw ValidationException::withMessages(['seat_ids' => __('events.unknown_seats', ['seats' => implode(', ', $unknown)])]);
            }

            $taken = SeatAssignment::where('event_plan_id', $plan->id)->whereIn('seat_id', $seatIds)->pluck('seat_id')->all();

            if ($taken !== []) {
                throw new EventConflictException(
                    trans_choice('events.seats_taken', count($taken), ['seats' => implode(', ', array_map(fn ($id) => $seats[$id]['label'], $taken))]),
                    'seats_taken',
                    ['seats' => array_values($taken)],
                );
            }

            $prices = EventSeatPrice::where('event_plan_id', $plan->id)->pluck('price', 'section')->all();
            $unpriced = [];
            $lines = [];
            $total = 0;

            foreach ($seatIds as $id) {
                $section = $seats[$id]['section'];
                $price = $prices[$section] ?? null;

                if ($price === null) {
                    $unpriced[$section === '' ? '—' : $section] = true;

                    continue;
                }

                $cents = PlanSummaryCalculator::cents($price);
                $total += $cents;
                $lines[] = ['seat_id' => $id, 'seat_label' => $seats[$id]['label'], 'section' => $section, 'price' => PlanSummaryCalculator::money($cents)];
            }

            if ($unpriced !== []) {
                throw ValidationException::withMessages(['seat_ids' => __('events.no_price', ['sections' => implode(', ', array_keys($unpriced))])]);
            }

            $sale = SeatSale::create([
                'event_plan_id' => $plan->id,
                'contact_id' => $buyer->id,
                'seat_count' => count($lines),
                'total' => PlanSummaryCalculator::money($total),
                'currency' => $plan->currency,
                'payment_state' => $paymentState,
                'paid_at' => $paymentState === SeatSale::PAID ? now() : null,
                'note' => $note,
                'created_by_admin_id' => $adminId,
            ]);

            foreach ($lines as $line) {
                SeatSaleLine::create(['sale_id' => $sale->id, ...$line]);
                SeatAssignment::create(['event_plan_id' => $plan->id, 'seat_id' => $line['seat_id'], 'sale_id' => $sale->id]);
            }

            $plan->refreshCounts();

            return $sale->load('lines');
        });
    }

    public function setPayment(SeatSale $sale, string $state): SeatSale
    {
        if ($sale->payment_state === SeatSale::CANCELLED) {
            throw new EventConflictException(__('events.sale_cancelled'), 'cancelled');
        }

        $sale->update([
            'payment_state' => $state,
            'paid_at' => $state === SeatSale::PAID ? ($sale->paid_at ?? now()) : null,
        ]);

        return $sale;
    }

    /** Frees the seats; the sale stays, cancelled, with its lines. */
    public function cancel(SeatSale $sale): SeatSale
    {
        if ($sale->payment_state === SeatSale::CANCELLED) {
            return $sale;
        }

        DB::transaction(function () use ($sale) {
            EventPlan::whereKey($sale->event_plan_id)->lockForUpdate()->firstOrFail();

            SeatAssignment::where('sale_id', $sale->id)->get()->each->delete();

            $sale->update(['payment_state' => SeatSale::CANCELLED, 'cancelled_at' => now()]);
        });

        $sale->plan->refreshCounts();

        return $sale;
    }
}
