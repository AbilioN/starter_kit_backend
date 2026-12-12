<?php

namespace App\Domain\Payments;

/** What a provider answered: succeeded with a reference, or declined with a reason. */
final class PaymentResult
{
    public const SUCCEEDED = 'succeeded';

    public const DECLINED = 'declined';

    private function __construct(
        public readonly string $outcome,
        public readonly ?string $reference,
        public readonly ?string $reason,
    ) {}

    public static function succeeded(string $reference): self
    {
        return new self(self::SUCCEEDED, $reference, null);
    }

    public static function declined(string $reason, ?string $reference = null): self
    {
        return new self(self::DECLINED, $reference, $reason);
    }

    public function isSuccess(): bool
    {
        return $this->outcome === self::SUCCEEDED;
    }
}
