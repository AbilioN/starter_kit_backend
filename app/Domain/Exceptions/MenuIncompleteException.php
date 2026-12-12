<?php

namespace App\Domain\Exceptions;

use RuntimeException;

/**
 * A menu submitted or approved before it is complete (root docs/30 §4.3):
 * 422 `menu_incomplete`, with `errors` keyed as a save's would be
 * (`menu_id`, `options.<group_id>`), so a screen can point at each course.
 */
class MenuIncompleteException extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(__('menus.errors.menu_incomplete'));
    }
}
