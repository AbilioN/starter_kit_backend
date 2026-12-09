<?php

namespace App\Application\DataTransfer;

use RuntimeException;

/**
 * A cell that does not say what its column needs.
 *
 * Carries the KIND of value expected, not a message: the message is built
 * where the field's label and the reader's language are known.
 */
final class InvalidCell extends RuntimeException
{
    public function __construct(public readonly string $expected)
    {
        parent::__construct("Expected a {$expected}.");
    }
}
