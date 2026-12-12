<?php

namespace App\Domain\Plans;

use RuntimeException;

/**
 * A plan document that breaks the format of root docs/28 §4 and §15.
 * Answered as 422 with `errors` keyed by the document path
 * (`document.elements.12.x`), the same shape as a Laravel validation error,
 * so the editor can point at the element.
 */
class InvalidPlanDocumentException extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct((string) (reset($errors) ?: 'Invalid plan document.'));
    }
}
