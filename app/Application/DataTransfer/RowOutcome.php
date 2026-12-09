<?php

namespace App\Application\DataTransfer;

/** A host's verdict on one row's own columns. */
final class RowOutcome
{
    /**
     * @param  array<string, mixed>  $attributes  ready for the model
     * @param  array<int, string>  $errors  already in the reader's language
     * @param  string|null  $matchKey  what makes two rows the same record
     */
    public function __construct(
        public readonly array $attributes,
        public readonly array $errors = [],
        public readonly ?string $matchKey = null,
    ) {}
}
