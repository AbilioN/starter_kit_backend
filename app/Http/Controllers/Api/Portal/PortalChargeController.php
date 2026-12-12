<?php

namespace App\Http\Controllers\Api\Portal;

use App\Application\Payments\EventCharges;
use App\Application\Portal\PortalClient;
use App\Application\Portal\PortalEvents;
use App\Application\UseCases\Payments\PayChargeUseCase;
use App\Domain\Payments\PaymentRequest;
use App\Http\Controllers\Controller;
use App\Models\PaymentCharge;
use App\Models\ResourceBooking;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A client's charges for one event, and paying one (root docs/31 §4.4) —
 * simulated: no money moves, the client picks the outcome, and nothing that
 * looks like card or bank data is ever asked for or accepted.
 *
 * Refusals, in order: 404 (not their event, or not a charge of it), 403
 * `module_off`, 422 on `simulate`, then the use case's 409 `released`,
 * `charge_closed` and `payments_unavailable`.
 */
class PortalChargeController extends Controller
{
    public function __construct(
        private PortalEvents $events,
        private EventCharges $charges,
        private PayChargeUseCase $pay,
    ) {}

    public function index(Request $request, string $id): JsonResponse
    {
        $booking = $this->events->find($this->client($request), $id);
        $this->events->assertModule($booking, 'payments');

        return response()->json($this->charges->forClient($booking));
    }

    public function pay(Request $request, string $id, string $chargeId): JsonResponse
    {
        $client = $this->client($request);
        $booking = $this->events->find($client, $id);
        $charge = PaymentCharge::query()->whereKey($chargeId)->where('booking_id', $booking->id)->first()
            ?? throw (new ModelNotFoundException)->setModel(PaymentCharge::class, [$chargeId]);
        $this->events->assertModule($booking, 'payments');

        $data = $request->validate([
            'simulate' => ['required', Rule::in([PaymentRequest::SUCCEED, PaymentRequest::DECLINE])],
        ]);

        ['result' => $result, 'charge' => $charge] = $this->pay->pay($booking, $charge, $data['simulate'], $client->user);

        return response()->json([
            'outcome' => $result->outcome,
            ...($result->reason === null ? [] : ['reason' => $result->reason]),
            'charge' => $this->charges->charge($charge),
            'totals' => $this->charges->totals($this->charges->of($booking)),
        ]);
    }

    private function client(Request $request): PortalClient
    {
        return $request->attributes->get(PortalClient::class);
    }
}
