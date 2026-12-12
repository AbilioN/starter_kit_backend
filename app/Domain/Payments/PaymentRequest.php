<?php

namespace App\Domain\Payments;

/**
 * What a provider is asked to collect (root docs/31 §4.2). Never card or
 * bank data: the simulated provider takes only which outcome to simulate.
 */
final class PaymentRequest
{
    public const SUCCEED = 'succeed';

    public const DECLINE = 'decline';

    public function __construct(
        public readonly string $chargeId,
        public readonly string $amount,
        public readonly string $currency,
        public readonly string $description,
        public readonly ?string $simulate = null,
    ) {}
}
