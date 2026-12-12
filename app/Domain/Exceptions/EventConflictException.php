<?php

namespace App\Domain\Exceptions;

use RuntimeException;

/**
 * A booking, an event plan, a seat or a sale asked to do what its state does
 * not allow: a date already taken, a seat already sold, an edit that would
 * remove a sold seat. Answered as 409 with a machine-readable `code` and the
 * `data` a screen needs to say what is in the way — never more than that
 * (a taken date names its dates, not the colleague's deal that took it).
 */
class EventConflictException extends RuntimeException
{
    /** @param array<string, mixed> $data */
    public function __construct(string $message, public readonly string $reason, public readonly array $data = [])
    {
        parent::__construct($message);
    }
}
