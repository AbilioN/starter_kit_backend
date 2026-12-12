<?php

namespace App\Infrastructure\Services\Payments;

use App\Domain\Exceptions\EventConflictException;
use App\Domain\Payments\PaymentRequest;
use App\Domain\Payments\PaymentResult;
use App\Domain\Services\PaymentProviderInterface;
use Illuminate\Support\Str;

/**
 * The only payment provider (root docs/31 §4.2): a simulation that moves no
 * money. It does what the request says — `succeed` gives a reference
 * `SIM-<12 random chars>`, `decline` gives the reason "Simulated decline" —
 * and it never asks for, accepts or stores card or bank data.
 *
 * **Production guard.** With APP_ENV=production it refuses unless
 * PAYMENTS_SIMULATED_IN_PRODUCTION=true: otherwise a charge would read
 * "paid" with no money received.
 */
class SimulatedPaymentProvider implements PaymentProviderInterface
{
    public const NAME = 'simulated';

    public function name(): string
    {
        return self::NAME;
    }

    public function isAvailable(): bool
    {
        return ! app()->environment('production') || (bool) config('payments.simulated_in_production', false);
    }

    public function pay(PaymentRequest $request): PaymentResult
    {
        if (! $this->isAvailable()) {
            throw new EventConflictException(__('payments.errors.payments_unavailable'), 'payments_unavailable');
        }

        return $request->simulate === PaymentRequest::DECLINE
            ? PaymentResult::declined(__('payments.simulated_decline'))
            : PaymentResult::succeeded('SIM-'.strtoupper(Str::random(12)));
    }
}
