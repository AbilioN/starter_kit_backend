<?php

namespace App\Domain\Exceptions;

use Exception;

/**
 * A record the product depends on: the change is refused whoever asks and
 * whatever their permissions. Its message is translated and meant for the
 * person; controllers answer 422 with it.
 */
class ProtectedRecordException extends Exception
{
    public function __construct(string $message, int $code = 422, ?Exception $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
