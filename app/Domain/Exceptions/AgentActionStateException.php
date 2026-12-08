<?php

namespace App\Domain\Exceptions;

use RuntimeException;

/**
 * A proposal that can no longer be decided: already confirmed or cancelled
 * (409), or past its deadline (410). The message is for the person.
 */
class AgentActionStateException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
