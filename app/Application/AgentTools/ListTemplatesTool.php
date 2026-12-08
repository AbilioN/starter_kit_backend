<?php

namespace App\Application\AgentTools;

use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\AgentToolInterface;
use App\Domain\AgentTools\AgentToolResult;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Template;

/**
 * The workspace's templates, so the helper can name the one the person means
 * before proposing to change or delete it. `assistant_can_change` marks the
 * PDF templates the helper's tools accept: system e-mail templates are edited
 * in the Templates screen only.
 */
final class ListTemplatesTool implements AgentToolInterface
{
    public function name(): string
    {
        return 'list_templates';
    }

    public function description(): string
    {
        return 'List the templates in this workspace (id, name, type, language, active), optionally filtered by '
            .'name. Use the id with update_pdf_template or delete_pdf_template.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => ['query' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Part of the name.']],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'template-read';
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function execute(array $arguments, AgentToolContext $context): AgentToolResult
    {
        $query = Template::query()->orderBy('name')->orderBy('locale');
        $term = mb_strtolower(trim((string) ($arguments['query'] ?? '')));

        if ($term !== '') {
            $query->whereRaw(ListQuery::likeClause('lower(name)'), [(new ListQuery(search: $term))->containsPattern()]);
        }

        $rows = $query->limit($context->maxRows + 1)->get()->map(fn (Template $template) => [
            'id' => $template->id,
            'name' => $template->name,
            'type' => $template->type,
            'language' => $template->locale,
            'active' => (bool) $template->is_active,
            'assistant_can_change' => $template->type === 'pdf' && $template->key === null,
        ])->all();

        return AgentToolResult::rows($rows, $context->maxRows);
    }
}
