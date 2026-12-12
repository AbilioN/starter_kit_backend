<?php

namespace App\Domain\Platform;

use RuntimeException;

/**
 * A request from the platform, or from a portal client, refused before it
 * reached anything (root docs/29 §3.1). Rendered as `{ message, code }` with
 * its own status: 401 for a token problem, 403 `not_a_client`, 503 when the
 * platform's keys cannot be fetched (a client must not throw its session
 * away for an outage that is not its fault).
 */
final class PlatformTokenException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $status = 401,
        ?string $message = null,
    ) {
        parent::__construct($message ?? __('platform.errors.'.$reason));
    }
}
