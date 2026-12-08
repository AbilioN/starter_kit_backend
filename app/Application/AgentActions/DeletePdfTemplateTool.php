<?php

namespace App\Application\AgentActions;

use App\Application\UseCases\Template\DeleteTemplateUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Models\Template;
use Illuminate\Database\Eloquent\Model;

/**
 * Proposes deleting one PDF template (one language of it). Never a system
 * e-mail template: those render the product's own messages.
 */
class DeletePdfTemplateTool extends ChangingTool
{
    use FindsTemplates;

    public function __construct(private DeleteTemplateUseCase $deleteTemplate) {}

    public function name(): string
    {
        return 'delete_pdf_template';
    }

    public function effect(): string
    {
        return 'delete';
    }

    public function description(): string
    {
        return 'Prepare deleting a PDF template (one language of it). Cannot be undone; the person confirms on a '
            .'card. `template` is its id from list_templates or its exact name. To stop using it but keep it, prefer '
            .'update_pdf_template with active=false.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => ['template' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Its id (from list_templates) or its exact name']],
            'required' => ['template'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'template-delete';
    }

    protected function locate(string $id): ?Model
    {
        return Template::find($id);
    }

    protected function snapshot(Model $record): array
    {
        return [
            'name' => $record->name,
            'locale' => $record->locale,
            'active' => (bool) $record->is_active,
            'body' => sha1((string) $record->body),
        ];
    }

    protected function refusal(Model $record, string $actorId, array $changes): ?string
    {
        return $record->type === 'pdf' && $record->key === null ? null : 'refuse_not_pdf_template';
    }

    protected function normalize(array $arguments, AgentToolContext $context): array
    {
        $template = $this->findTemplate($arguments['template']);
        $this->refuseToModel($template, $context->actorId);

        return [
            'target_id' => (string) $template->id,
            'label' => $template->name,
            'before' => $this->snapshot($template),
        ];
    }

    public function summarize(array $arguments): array
    {
        $before = $arguments['before'];

        return [
            ['label' => __('agent_actions.template'), 'value' => $before['name']],
            ['label' => __('agent_actions.language'), 'value' => strtoupper((string) $before['locale'])],
            ['label' => __('agent_actions.active'), 'value' => self::yesNo($before['active'])],
        ];
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $template = $this->confirmable($arguments, $actorId);
        $this->deleteTemplate->execute((string) $template->id);

        return ['id' => (string) $template->id, 'label' => $template->name];
    }
}
