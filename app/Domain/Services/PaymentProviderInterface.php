<?php

namespace App\Domain\Services;

use App\Domain\Payments\PaymentRequest;
use App\Domain\Payments\PaymentResult;

/**
 * Collects a payment for a charge (root docs/31 §4.2). The seam a real
 * provider would use one day; today the only implementation is
 * Infrastructure\Services\Payments\SimulatedPaymentProvider, which moves no
 * money. Bound by `config('payments.provider')`.
 */
interface PaymentProviderInterface
{
    /** The name an attempt records (`payment_attempts.provider`). */
    public function name(): string;

    /** Whether this provider may take payments in this installation at all. */
    public function isAvailable(): bool;

    /**
     * A decline is an answer, not an error. Throws only when the provider
     * cannot be used (EventConflictException `payments_unavailable`).
     */
    public function pay(PaymentRequest $request): PaymentResult;
}
