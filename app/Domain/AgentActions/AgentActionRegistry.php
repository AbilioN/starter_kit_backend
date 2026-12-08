<?php

namespace App\Domain\AgentActions;

/**
 * The actions a confirmation may perform, by tool name.
 *
 * Filled from an explicit list in AgentToolServiceProvider — the same list
 * that registers the writing tools — so an action can only be performed if
 * its tool exists, and a stored proposal naming anything else is refused.
 */
class AgentActionRegistry
{
    /** @var array<string, AgentActionInterface> */
    private array $actions = [];

    public function register(AgentActionInterface $action): void
    {
        $this->actions[$action->name()] = $action;
    }

    public function forName(string $name): ?AgentActionInterface
    {
        return $this->actions[$name] ?? null;
    }
}
