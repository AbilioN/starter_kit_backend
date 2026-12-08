<?php

namespace App\Application\AgentTools;

use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\AgentToolInterface;
use App\Domain\AgentTools\AgentToolResult;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Admin;

/** Finds administrators by name or email, e.g. to assign an appointment. */
final class SearchAdminsTool implements AgentToolInterface
{
    public function name(): string
    {
        return 'search_admins';
    }

    public function description(): string
    {
        return 'Find administrators by part of their name or email, with their roles and whether they are active.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => ['query' => ['type' => 'string', 'maxLength' => 100]],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'admin-read';
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function execute(array $arguments, AgentToolContext $context): AgentToolResult
    {
        $term = mb_strtolower(trim((string) ($arguments['query'] ?? '')));

        $query = Admin::with('roles:id,name')->orderBy('name');
        if ($term !== '') {
            $pattern = (new ListQuery(search: $term))->containsPattern();
            $query->where(fn ($q) => $q
                ->whereRaw(ListQuery::likeClause('lower(name)'), [$pattern])
                ->orWhereRaw(ListQuery::likeClause('lower(email)'), [$pattern]));
        }

        $rows = $query->limit($context->maxRows + 1)->get()->map(fn (Admin $admin) => [
            'name' => $admin->name,
            'email' => $admin->email,
            'active' => (bool) $admin->is_active,
            'roles' => $admin->roles->pluck('name')->implode(', '),
        ])->all();

        return AgentToolResult::rows($rows, $context->maxRows);
    }
}
