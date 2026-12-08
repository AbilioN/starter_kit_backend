<?php

namespace App\Application\AgentTools;

use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\AgentToolInterface;
use App\Domain\AgentTools\AgentToolResult;
use App\Models\Permission;

/** The permission slugs a role can grant, so a proposed role names real ones. */
final class ListPermissionsTool implements AgentToolInterface
{
    public function name(): string
    {
        return 'list_permissions';
    }

    public function description(): string
    {
        return 'List the permissions a role can grant (slug and meaning), optionally for one resource '
            .'such as "appointment" or "template".';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => ['resource' => ['type' => 'string', 'maxLength' => 50]],
            'additionalProperties' => false,
        ];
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
        $resource = trim((string) ($arguments['resource'] ?? ''));

        $rows = Permission::query()
            ->where('is_active', true)
            ->when($resource !== '', fn ($q) => $q->where('resource', $resource))
            ->orderBy('slug')
            ->get(['slug', 'name'])
            ->map(fn (Permission $p) => ['slug' => $p->slug, 'name' => $p->name])
            ->all();

        return AgentToolResult::rows($rows, $context->maxRows);
    }
}
