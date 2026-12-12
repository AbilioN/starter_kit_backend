<?php

namespace App\Application\UseCases\Payments;

use App\Application\Events\EventAccess;
use App\Application\Events\EventOwnerNotifier;
use App\Domain\Exceptions\EventConflictException;
use App\Domain\Payments\PaymentRequest;
use App\Domain\Payments\PaymentResult;
use App\Domain\Services\PaymentProviderInterface;
use App\Domain\Plans\PlanSummaryCalculator;
use App\Models\PaymentAttempt;
use App\Models\PaymentCharge;
use App\Models\ResourceBooking;
use App\Models\User;
use App\Notifications\PaymentReceivedNotification;
use Illuminate\Support\Facades\DB;

/**
 * A client paying a charge in the portal (root docs/31 §4.4) — simulated:
 * the provider does what `simulate` says and no money moves.
 *
 * Under a lock on the charge, in this order: 409 `released`, 409
 * `charge_closed` (paid or cancelled), 409 `payments_unavailable` (the
 * production guard). A decline is an answer, not an error: the attempt is
 * recorded and the charge stays pending. A success marks the charge paid
 * (`paid_via = portal`) and, after the commit, tells the deal's owner.
 */
class PayChargeUseCase
{
    public function __construct(
        private PaymentProviderInterface $provider,
        private EventAccess $access,
        private EventOwnerNotifier $notifier,
    ) {}

    /** @return array{result: PaymentResult, charge: PaymentCharge} */
    public function pay(ResourceBooking $booking, PaymentCharge $charge, string $simulate, User $client): array
    {
        [$result, $charge] = DB::transaction(function () use ($booking, $charge, $simulate, $client) {
            $charge = PaymentCharge::query()->whereKey($charge->id)->lockForUpdate()->firstOrFail();

            $this->access->assertOpen($booking);

            if ($charge->state !== PaymentCharge::PENDING) {
                throw new EventConflictException(__('payments.errors.charge_closed'), 'charge_closed', ['state' => $charge->state]);
            }

            if (! $this->provider->isAvailable()) {
                throw new EventConflictException(__('payments.errors.payments_unavailable'), 'payments_unavailable');
            }

            $result = $this->provider->pay(new PaymentRequest(
                chargeId: (string) $charge->id,
                amount: PlanSummaryCalculator::money(PlanSummaryCalculator::cents($charge->amount)),
                currency: (string) $charge->currency,
                description: (string) $charge->description,
                simulate: $simulate,
            ));

            PaymentAttempt::create([
                'charge_id' => $charge->id,
                'provider' => $this->provider->name(),
                'outcome' => $result->outcome,
                'reference' => $result->reference,
                'amount' => $charge->amount,
                'by' => PaymentAttempt::BY_CLIENT,
                'actor_id' => $client->id,
            ]);

            if ($result->isSuccess()) {
                $charge->state = PaymentCharge::PAID;
                $charge->paid_at = now();
                $charge->paid_via = PaymentCharge::VIA_PORTAL;
                $charge->reference = $result->reference;
                $charge->save();
            }

            return [$result, $charge];
        });

        if ($result->isSuccess()) {
            $this->notifier->notify($booking, fn (ResourceBooking $b) => new PaymentReceivedNotification(
                (string) $b->id,
                (string) ($b->title ?? $b->deal?->title ?? ''),
                (string) ($b->deal?->contact?->name ?? ''),
                (string) $charge->description,
                PlanSummaryCalculator::money(PlanSummaryCalculator::cents($charge->amount)),
                (string) $charge->currency,
                (string) $charge->reference,
            ), 'Payment received');
        }

        return ['result' => $result, 'charge' => $charge];
    }
}
