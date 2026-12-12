<?php

namespace App\Http\Controllers\Api\Admin\Events;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Events\EventAccess;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Application\UseCases\Events\SellSeatsUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Domain\Exceptions\EventConflictException;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\EventPlan;
use App\Models\ResourceBooking;
use App\Models\SeatSale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The box office (root docs/28 §14): an event's price list, its seat sales,
 * and a contact's purchases. Selling needs `seat-sell` on an event the person
 * may see; setting prices is changing the event.
 */
class SeatSaleController extends Controller
{
    public function __construct(
        private EventAccess $access,
        private EventPresenter $presenter,
        private SellSeatsUseCase $sales,
        private FieldViewerFactory $viewers,
        private ProjectCustomFieldsUseCase $fields,
    ) {}

    /** A contact's purchases, for the contact's page. */
    public function index(Request $request): JsonResponse
    {
        $admin = $request->user();
        $data = $request->validate(['contact_id' => ['required', 'string', 'max:36']]);
        $contact = Contact::findOrFail($data['contact_id']);

        if (! $this->access->has($admin, 'contact-read') || ! $this->fields->readable('contacts', $contact, $this->viewers->forAdmin($admin))) {
            throw new AuthorizationException(__('crm.contact_not_readable'));
        }

        $sales = SeatSale::with(['lines', 'contact', 'plan.booking.resource'])
            ->where('contact_id', $contact->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['success' => true, 'data' => $sales->map(fn (SeatSale $s) => $this->presenter->sale($s, $admin) + [
            'event' => $this->access->canView($admin, $s->plan->booking)
                ? ['id' => (string) $s->plan->booking_id, 'title' => $s->plan->booking->title, 'starts_at' => $s->plan->booking->starts_at->toIso8601String(), 'resource' => $s->plan->booking->resource?->name]
                : null,
        ])->values()]);
    }

    public function prices(Request $request, string $eventId): JsonResponse
    {
        $booking = $this->booking($eventId);
        $this->access->assertEdit($request->user(), $booking);
        $this->access->assertOpen($booking);

        $data = $request->validate([
            'prices' => ['present', 'array', 'max:50'],
            'prices.*.section' => ['present', 'nullable', 'string', 'max:40', 'distinct'],
            'prices.*.price' => ['required', 'numeric', 'min:0', 'max:9999999'],
        ]);

        $this->sales->setPrices($this->plan($booking), $data['prices']);

        return response()->json(['success' => true, 'data' => $this->presenter->detail($booking->fresh(['resource', 'deal', 'plan']), $request->user())]);
    }

    public function store(Request $request, string $eventId): JsonResponse
    {
        $admin = $request->user();
        $booking = $this->booking($eventId);
        $this->access->assertSell($admin, $booking);

        $data = $request->validate([
            'contact_id' => ['required', 'string', 'max:36'],
            'seat_ids' => ['required', 'array', 'min:1', 'max:50'],
            'seat_ids.*' => ['string', 'max:50'],
            'payment_state' => ['sometimes', Rule::in([SeatSale::PENDING, SeatSale::PAID])],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $buyer = Contact::findOrFail($data['contact_id']);

        // The buyer is picked from the seller's own contacts list: one they
        // cannot read is one they cannot have picked.
        if (! $this->fields->readable('contacts', $buyer, $this->viewers->forAdmin($admin))) {
            throw new AuthorizationException(__('crm.contact_not_readable'));
        }

        $sale = $this->sales->sell($this->plan($booking), $buyer, $data['seat_ids'], $data['payment_state'] ?? SeatSale::PENDING, $data['note'] ?? null, (string) $admin->id);

        return response()->json(['success' => true, 'data' => $this->presenter->sale($sale->load('contact'), $admin)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $sale = $this->sale($request, $id);

        $data = $request->validate([
            'payment_state' => ['sometimes', Rule::in([SeatSale::PENDING, SeatSale::PAID])],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        if (isset($data['payment_state'])) {
            $this->sales->setPayment($sale, $data['payment_state']);
        }

        if (array_key_exists('note', $data)) {
            $sale->update(['note' => $data['note']]);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->sale($sale->fresh(['lines', 'contact']), $request->user())]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $sale = $this->sale($request, $id);

        $this->sales->cancel($sale);

        return response()->json(['success' => true, 'data' => $this->presenter->sale($sale->fresh(['lines', 'contact']), $request->user())]);
    }

    private function sale(Request $request, string $id): SeatSale
    {
        $sale = SeatSale::with(['plan.booking.deal', 'lines', 'contact'])->findOrFail($id);
        $this->access->assertSell($request->user(), $sale->plan->booking);

        return $sale;
    }

    private function booking(string $id): ResourceBooking
    {
        return ResourceBooking::with(['resource', 'deal', 'plan'])->findOrFail($id);
    }

    private function plan(ResourceBooking $booking): EventPlan
    {
        return $booking->plan ?? throw new EventConflictException(__('plans.not_a_space'), 'no_plan');
    }
}
