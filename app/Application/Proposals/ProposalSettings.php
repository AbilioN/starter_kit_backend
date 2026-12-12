<?php

namespace App\Application\Proposals;

use App\Application\Services\TranslatedText;
use App\Helpers\Settings;

/**
 * The tenant's proposal settings (root docs/32 §5.3), Settings > Proposals:
 * the number prefix, how many days a new proposal is valid, the payment
 * terms it starts with, and its default terms per language.
 */
class ProposalSettings
{
    public const PREFIX = 'proposals.number_prefix';

    public const VALIDITY = 'proposals.default_validity_days';

    public const PAYMENT_TERMS = 'proposals.default_payment_terms';

    public const TERMS = 'proposals.default_terms';

    public function __construct(private TranslatedText $text) {}

    public function numberPrefix(): string
    {
        $prefix = trim((string) Settings::get(self::PREFIX, 'P'));

        return $prefix === '' ? 'P' : $prefix;
    }

    public function validityDays(): int
    {
        return max(1, min(365, (int) Settings::get(self::VALIDITY, 15)));
    }

    /** @return array<string, int|float> */
    public function paymentTerms(): array
    {
        return PaymentTerms::clean((array) Settings::get(self::PAYMENT_TERMS, []));
    }

    /** @return array<string, string> language → text */
    public function termsMap(): array
    {
        return TranslatedText::clean(Settings::get(self::TERMS, []));
    }

    /** The default terms in this language, else the tenant's, else any. */
    public function terms(?string $locale): ?string
    {
        return $this->text->resolve($this->termsMap(), $locale);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'number_prefix' => $this->numberPrefix(),
            'default_validity_days' => $this->validityDays(),
            'default_payment_terms' => $this->paymentTerms(),
            'default_terms' => (object) $this->termsMap(),
        ];
    }

    /** @param array<string, mixed> $data validated */
    public function save(array $data): void
    {
        if (array_key_exists('number_prefix', $data)) {
            Settings::set(self::PREFIX, trim((string) $data['number_prefix']));
        }

        if (array_key_exists('default_validity_days', $data)) {
            Settings::set(self::VALIDITY, (int) $data['default_validity_days']);
        }

        if (array_key_exists('default_payment_terms', $data)) {
            Settings::set(self::PAYMENT_TERMS, PaymentTerms::clean((array) $data['default_payment_terms'], $this->paymentTerms()));
        }

        if (array_key_exists('default_terms', $data)) {
            Settings::set(self::TERMS, TranslatedText::clean($data['default_terms']));
        }
    }
}
