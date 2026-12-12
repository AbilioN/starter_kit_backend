<?php

namespace App\Domain\Exceptions;

use RuntimeException;

/**
 * Someone saved the plan after the editor loaded it (root docs/28 §6: a
 * version check, no live co-editing). Answered as 409 with who saved and
 * when, so the screen can say "changed by X — reload" instead of
 * overwriting their work.
 */
class PlanVersionConflictException extends RuntimeException
{
    public function __construct(
        public readonly int $version,
        public readonly ?array $updatedBy,
        public readonly ?string $updatedAt,
    ) {
        parent::__construct(__('plans.version_conflict', ['name' => $updatedBy['name'] ?? '?']));
    }
}
