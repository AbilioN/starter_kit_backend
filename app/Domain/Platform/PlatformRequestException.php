<?php

namespace App\Domain\Platform;

use RuntimeException;

/**
 * A platform or portal request that was understood and refused: a link that
 * would steal a contact (409 `contact_linked`), a profile that is not listed
 * (404 `not_listed`), a plan the client may not rearrange (403
 * `not_adaptable`). Rendered as `{ message, code }`.
 */
final class PlatformRequestException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $status,
        ?string $message = null,
    ) {
        parent::__construct($message ?? __('platform.errors.'.$reason));
    }
}
