<?php

namespace App\Application\UseCases\Events;

use App\Application\Events\EventSeats;
use App\Domain\Exceptions\EventConflictException;
use App\Models\EventGuest;
use App\Models\EventGuestChoice;
use App\Models\EventPlan;
use App\Models\SeatAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The guest list and who sits where (root docs/28 §9).
 *
 * Seating locks the event plan's row, so two coordinators dragging guests at
 * once cannot put two people on one chair; the unique index on
 * (event_plan_id, seat_id) is the backstop. A seat sold at the box office can
 * be given its holder's name; a seat that already has a guest is never given
 * a second one.
 */
class SeatGuestsUseCase
{
    public function __construct(private EventSeats $seats) {}

    /**
     * @param  array<int, array<string, mixed>>  $guests
     * @param  string  $via  `panel`, or `portal` when the client added them (root docs/29 §5.7)
     * @return array<int, EventGuest>
     */
    public function add(EventPlan $plan, array $guests, string $via = 'panel'): array
    {
        $created = DB::transaction(fn () => array_map(fn (array $g) => EventGuest::create([
            'event_plan_id' => $plan->id,
            'name' => $g['name'],
            'group_label' => $g['group_label'] ?? null,
            'tags' => array_values(array_intersect($g['tags'] ?? [], EventGuest::TAGS)),
            'allergy_note' => $g['allergy_note'] ?? null,
            'rsvp' => $g['rsvp'] ?? 'pending',
            'contact_id' => $g['contact_id'] ?? null,
            'created_via' => $via,
        ]), $guests));

        $plan->refreshCounts();

        return $created;
    }

    /** @param array<string, mixed> $data */
    public function update(EventGuest $guest, array $data): EventGuest
    {
        if (array_key_exists('tags', $data)) {
            $data['tags'] = array_values(array_intersect((array) $data['tags'], EventGuest::TAGS));
        }

        $guest->update($data);

        return $guest;
    }

    public function remove(EventGuest $guest): void
    {
        DB::transaction(function () use ($guest) {
            $this->vacate($guest);
            // Their dishes go with them (root docs/30 §4.2); the foreign key
            // cascades too, this says it where the deletion is.
            EventGuestChoice::query()->where('guest_id', $guest->id)->delete();
            $guest->delete();
        });

        $guest->plan->refreshCounts();
    }

    /**
     * Puts a guest on a seat (moving them from wherever they sat), or — with
     * no guest — empties the seat of its guest. A sold seat keeps its sale.
     */
    public function seat(EventPlan $plan, string $seatId, ?EventGuest $guest): void
    {
        if ($guest !== null && (string) $guest->event_plan_id !== (string) $plan->id) {
            throw ValidationException::withMessages(['guest_id' => __('events.guest_of_other_event')]);
        }

        DB::transaction(function () use ($plan, $seatId, $guest) {
            EventPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();

            if (! isset($this->seats->of($plan)[$seatId])) {
                throw ValidationException::withMessages(['seat_id' => __('events.unknown_seat')]);
            }

            $taken = SeatAssignment::where('event_plan_id', $plan->id)->where('seat_id', $seatId)->first();

            if ($guest === null) {
                if ($taken !== null) {
                    $taken->sale_id === null ? $taken->delete() : $taken->update(['guest_id' => null]);
                }

                return;
            }

            if ($taken !== null && $taken->guest_id !== null && (string) $taken->guest_id !== (string) $guest->id) {
                throw new EventConflictException(__('events.seat_taken'), 'seat_taken', ['seat_id' => $seatId]);
            }

            if ($taken !== null && (string) $taken->guest_id === (string) $guest->id) {
                return;
            }

            $this->vacate($guest);

            $taken === null
                ? SeatAssignment::create(['event_plan_id' => $plan->id, 'seat_id' => $seatId, 'guest_id' => $guest->id])
                : $taken->update(['guest_id' => $guest->id]);
        });

        $plan->refreshCounts();
    }

    /** Takes a guest off their seat: the row goes, unless a sale holds it. */
    private function vacate(EventGuest $guest): void
    {
        $current = SeatAssignment::where('guest_id', $guest->id)->first();

        if ($current !== null) {
            $current->sale_id === null ? $current->delete() : $current->update(['guest_id' => null]);
        }
    }
}
