<?php

namespace App\Http\Controllers\Api\Admin\Events;

use App\Application\Events\EventAccess;
use App\Application\UseCases\Events\SeatGuestsUseCase;
use App\Domain\Exceptions\EventConflictException;
use App\Http\Controllers\Controller;
use App\Models\EventGuest;
use App\Models\EventPlan;
use App\Models\ResourceBooking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * An event's guest list and seating (root docs/28 §9). Everything here needs
 * the right to edit the event; reading guests comes with the event itself.
 */
class EventGuestController extends Controller
{
    public function __construct(
        private EventAccess $access,
        private EventPresenter $presenter,
        private SeatGuestsUseCase $guests,
    ) {}

    public function store(Request $request, string $eventId): JsonResponse
    {
        $plan = $this->editablePlan($request, $eventId);

        $data = $request->validate([
            'guests' => ['required', 'array', 'min:1', 'max:500'],
            ...$this->rules('guests.*.', creating: true),
        ]);

        $created = $this->guests->add($plan, $data['guests']);

        return response()->json([
            'success' => true,
            'data' => array_map(fn (EventGuest $g) => $this->presenter->guest($g->load('assignment'), true), $created),
        ], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $guest = EventGuest::with('plan.booking')->findOrFail($id);
        $this->access->assertEdit($request->user(), $guest->plan->booking);
        $this->access->assertOpen($guest->plan->booking);

        $data = $request->validate($this->rules('', creating: false));

        return response()->json(['success' => true, 'data' => $this->presenter->guest($this->guests->update($guest, $data)->load('assignment'), true)]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $guest = EventGuest::with('plan.booking')->findOrFail($id);
        $this->access->assertEdit($request->user(), $guest->plan->booking);
        $this->access->assertOpen($guest->plan->booking);

        $this->guests->remove($guest);

        return response()->json(['success' => true]);
    }

    /** Seat a guest (`guest_id`), or empty the seat of its guest (`guest_id: null`). */
    public function seat(Request $request, string $eventId, string $seatId): JsonResponse
    {
        $plan = $this->editablePlan($request, $eventId);

        $data = $request->validate(['guest_id' => ['present', 'nullable', 'string', 'max:36']]);
        $guest = $data['guest_id'] === null ? null : EventGuest::findOrFail($data['guest_id']);

        $this->guests->seat($plan, $seatId, $guest);

        return response()->json(['success' => true, 'data' => $this->presenter->detail($plan->booking->fresh(['resource', 'deal', 'plan']), $request->user())]);
    }

    private function editablePlan(Request $request, string $eventId): EventPlan
    {
        $booking = ResourceBooking::with(['resource', 'deal', 'plan'])->findOrFail($eventId);
        $this->access->assertEdit($request->user(), $booking);
        $this->access->assertOpen($booking);

        return $booking->plan ?? throw new EventConflictException(__('plans.not_a_space'), 'no_plan');
    }

    /** @return array<string, mixed> */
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
}
