<?php

namespace App\Http\Controllers\Api\Portal;

use App\Application\Events\EventAccess;
use App\Application\Portal\PortalClient;
use App\Application\Portal\PortalEvents;
use App\Application\UseCases\Events\SeatGuestsUseCase;
use App\Domain\Exceptions\EventConflictException;
use App\Http\Controllers\Controller;
use App\Models\EventGuest;
use App\Models\EventPlan;
use App\Models\SeatAssignment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * A client's guest list and seating (root docs/29 §5.7), through the panel's
 * own SeatGuestsUseCase: the same lock, the same `seat_taken`, the same
 * `released` refusal once the booking is released.
 *
 * One rule of the portal's own: a seat sold at the box office is not the
 * client's to give or to empty, so it answers 409 `seat_taken` either way.
 */
class PortalGuestController extends Controller
{
    public function __construct(
        private PortalEvents $events,
        private EventAccess $access,
        private SeatGuestsUseCase $guests,
    ) {}

    public function store(Request $request, string $eventId): JsonResponse
    {
        $plan = $this->openPlan($request, $eventId, 'guests');

        $data = $request->validate([
            'guests' => ['required', 'array', 'min:1', 'max:500'],
            ...$this->rules('guests.*.', creating: true),
        ]);

        $created = $this->guests->add($plan, $data['guests'], via: 'portal');

        return response()->json(
            array_map(fn (EventGuest $g) => $this->events->guest($g->load('assignment')), $created),
            201,
        );
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $guest = $this->events->findGuest($this->client($request), $id);
        $this->events->assertModule($guest->plan->booking, 'guests');
        $this->access->assertOpen($guest->plan->booking);

        $data = $request->validate($this->rules('', creating: false));

        return response()->json($this->events->guest($this->guests->update($guest, $data)->load('assignment')));
    }

    public function destroy(Request $request, string $id): Response
    {
        $guest = $this->events->findGuest($this->client($request), $id);
        $this->events->assertModule($guest->plan->booking, 'guests');
        $this->access->assertOpen($guest->plan->booking);

        $this->guests->remove($guest);

        return response()->noContent();
    }

    /** `{ guest_id }` seats a guest (moving them); `{ guest_id: null }` empties the seat. */
    public function seat(Request $request, string $eventId, string $seatId): JsonResponse
    {
        $client = $this->client($request);
        $plan = $this->openPlan($request, $eventId, 'seating');

        $data = $request->validate(['guest_id' => ['present', 'nullable', 'string', 'max:36']]);
        $guest = $data['guest_id'] === null ? null : $this->events->findGuest($client, $data['guest_id']);

        $sold = SeatAssignment::query()
            ->where('event_plan_id', $plan->id)
            ->where('seat_id', $seatId)
            ->whereNotNull('sale_id')
            ->exists();

        if ($sold) {
            throw new EventConflictException(__('events.seat_taken'), 'seat_taken', ['seat_id' => $seatId]);
        }

        $this->guests->seat($plan, $seatId, $guest);

        return response()->json($this->events->detail($this->events->find($client, $eventId)));
    }

    /** The event's plan, once the event is the client's (404), the module on (403) and the event open (409). */
    private function openPlan(Request $request, string $eventId, string $module): EventPlan
    {
        $booking = $this->events->find($this->client($request), $eventId);
        $this->events->assertModule($booking, $module);
        $this->access->assertOpen($booking);

        return $booking->plan ?? throw new EventConflictException(__('plans.not_a_space'), 'no_plan');
    }

    /** The panel's rules for a guest (EventGuestController), no more and no less. */
    private function rules(string $prefix, bool $creating): array
    {
        return [
            "{$prefix}name" => [$creating ? 'required' : 'sometimes', 'string', 'max:120'],
            "{$prefix}group_label" => ['sometimes', 'nullable', 'string', 'max:80'],
            "{$prefix}tags" => ['sometimes', 'array', 'max:10'],
            "{$prefix}tags.*" => ['string', Rule::in(EventGuest::TAGS)],
            "{$prefix}allergy_note" => ['sometimes', 'nullable', 'string', 'max:500'],
            "{$prefix}rsvp" => ['sometimes', Rule::in(EventGuest::RSVP)],
        ];
    }

    private function client(Request $request): PortalClient
    {
        return $request->attributes->get(PortalClient::class);
    }
}
