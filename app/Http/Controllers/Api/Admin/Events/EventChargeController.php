<?php

namespace App\Http\Controllers\Api\Admin\Events;

use App\Application\Events\EventAccess;
use App\Application\Payments\EventCharges;
use App\Application\Payments\PaymentPlanBuilder;
use App\Application\Payments\SuggestedTotal;
use App\Application\UseCases\Payments\ManageChargesUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\PaymentCharge;
use App\Models\ResourceBooking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * An event's charges, as staff work them (root docs/31 §4.5) — simulated
 * payments: nothing here moves money.
 *
 * Reading needs view rights on the event (EventAccess). Changing needs
 * `payment-manage` AND edit rights on the event. A single charge's change
 * answers that charge (the staff shape); the plan and the order answer the
 * whole list, totals included.
 */
class EventChargeController extends Controller
{
    private const AMOUNT = ['numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'];

    public function __construct(
        private EventAccess $access,
        private EventCharges $charges,
        private ManageChargesUseCase $manage,
        private SuggestedTotal $suggested,
    ) {}

    public function index(Request $request, string $eventId): JsonResponse
    {
        $booking = $this->booking($eventId);
        $this->access->assertView($this->admin($request), $booking);

        return $this->list($request, $booking);
    }

    public function store(Request $request, string $eventId): JsonResponse
    {
        $booking = $this->booking($eventId);
        $this->assertManage($request, $booking);

        $data = $request->validate([
            'description' => ['required', 'string', 'max:160'],
            'amount' => ['required', ...self::AMOUNT],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $charge = $this->manage->create($booking, $data, $this->admin($request));

        return response()->json(['success' => true, 'data' => $this->charges->staffCharge($charge->fresh())], 201);
    }

    /**
     * Builds a payment plan. With `preview: true` nothing is written and
     * the answer is the lines `{ description, amount, due_on }` it would
     * create; otherwise 201 and the whole list.
     */
    public function plan(Request $request, string $eventId): JsonResponse
    {
        $booking = $this->booking($eventId);
        $this->assertManage($request, $booking);

        $data = $request->validate([
            'total' => ['required', ...self::AMOUNT],
            'deposit_percent' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'deposit_due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'instalments' => ['required', 'integer', 'min:0', 'max:'.PaymentPlanBuilder::MAX_INSTALMENTS],
            'balance_due_on' => ['required', 'date_format:Y-m-d'],
            'preview' => ['sometimes', 'boolean'],
        ]);

        $preview = (bool) ($data['preview'] ?? false);
        $lines = $this->manage->plan($booking, $data, $this->admin($request), $preview);

        return $preview
            ? response()->json(['success' => true, 'data' => ['lines' => $lines]])
            : $this->list($request, $booking, 201);
    }

    public function reorder(Request $request, string $eventId): JsonResponse
    {
        $booking = $this->booking($eventId);
        $this->assertManage($request, $booking);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['string', 'max:36'],
        ]);

        $this->manage->reorder($booking, $data['ids']);

        return $this->list($request, $booking);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $charge = $this->charge($request, $id);

        $data = $request->validate([
            'description' => ['sometimes', 'string', 'max:160'],
            'amount' => ['sometimes', ...self::AMOUNT],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        return $this->one($this->manage->update($charge, $data));
    }

    public function markPaid(Request $request, string $id): JsonResponse
    {
        $charge = $this->charge($request, $id);

        $data = $request->validate([
            'reference' => ['sometimes', 'nullable', 'string', 'max:120'],
            'paid_at' => ['sometimes', 'nullable', 'date', 'before_or_equal:now'],
        ]);

        return $this->one($this->manage->markPaid(
            $charge,
            $data['reference'] ?? null,
            isset($data['paid_at']) ? Carbon::parse($data['paid_at']) : null,
            $this->admin($request),
        ));
    }

    public function markUnpaid(Request $request, string $id): JsonResponse
    {
        return $this->one($this->manage->markUnpaid($this->charge($request, $id)));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->one($this->manage->cancel($this->charge($request, $id)));
    }

    private function list(Request $request, ResourceBooking $booking, int $status = 200): JsonResponse
    {
        $admin = $this->admin($request);
        $manage = $this->mayManage($admin, $booking);
        $open = $booking->effectiveState() !== ResourceBooking::RELEASED;

        return response()->json(['success' => true, 'data' => $this->charges->forStaff(
            $booking,
            // create/edit: new charges, plans and edits, which a released
            // event refuses; settle: mark paid or unpaid, cancel, reorder.
            ['create' => $manage && $open, 'edit' => $manage && $open, 'settle' => $manage],
            $this->suggested->of($booking),
        )], $status);
    }

    private function one(PaymentCharge $charge): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->charges->staffCharge($charge->fresh())]);
    }

    /** The charge, if the person may change its event's charges. */
    private function charge(Request $request, string $id): PaymentCharge
    {
        $charge = PaymentCharge::findOrFail($id);
        $this->assertManage($request, $this->booking((string) $charge->booking_id));

        return $charge;
    }

    private function assertManage(Request $request, ResourceBooking $booking): void
    {
        $admin = $this->admin($request);
        $this->access->assertEdit($admin, $booking);

        if (! $this->access->has($admin, 'payment-manage')) {
            throw new AuthorizationException(__('payments.errors.not_allowed'));
        }
    }

    private function mayManage(Admin $admin, ResourceBooking $booking): bool
    {
        return $this->access->has($admin, 'payment-manage') && $this->access->canEdit($admin, $booking);
    }

    private function booking(string $id): ResourceBooking
    {
        return ResourceBooking::with(['resource', 'deal.pipeline', 'deal.contact', 'plan'])->findOrFail($id);
    }

    private function admin(Request $request): Admin
    {
        return $request->user();
    }
}
