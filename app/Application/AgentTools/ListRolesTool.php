<?php

namespace App\Application\AgentTools;

use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\AgentToolInterface;
use App\Domain\AgentTools\AgentToolResult;
use App\Models\Role;

/** The roles that exist, with the permissions each grants. */
final class ListRolesTool implements AgentToolInterface
{
    public function name(): string
    {
        return 'list_roles';
    }

    public function description(): string
    {
        return 'List the roles in this workspace and the permission slugs each one grants.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
    }

    public function permission(): ?string
    {
        return 'role-read';
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function execute(array $arguments, AgentToolContext $context): AgentToolResult
    {
        $rows = Role::with('permissions:id,slug')
            ->orderBy('name')
            ->get()
            ->map(fn (Role $role) => [
                'slug' => $role->slug,
                'name' => $role->name,
                'description' => $role->description,
                'permissions' => $role->slug === 'super-admin'
                    ? 'all'
                    : $role->permissions->pluck('slug')->sort()->values()->implode(', '),
            ])
            ->all();

        return AgentToolResult::rows($rows, $context->maxRows);
    }
}
