<?php

namespace App\Application\AgentActions;

use App\Application\Services\PlaceholderResolverService;
use App\Application\UseCases\Template\UpdateTemplateUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Domain\Services\MergeContextInterface;
use App\Domain\Services\PdfRenderServiceInterface;
use App\Models\Template;
use Illuminate\Database\Eloquent\Model;

/**
 * Proposes a change to a PDF template: its name, description, whether it is
 * active, or its whole content. The content is REPLACED, never patched: the
 * stored body is HTML the template editor may have changed by hand, and the
 * model must not be asked to read or write HTML. The card says it replaces
 * the current content, and its Preview shows the new PDF.
 */
class UpdatePdfTemplateTool extends ChangingTool
{
    use BuildsPdfTemplateContent;
    use FindsTemplates;

    private const CONTENT_KEYS = ['title', 'body', 'footer', 'logo', 'logo_file_id'];

    public function __construct(
        private UpdateTemplateUseCase $updateTemplate,
        private PlaceholderResolverService $resolver,
        private PdfRenderServiceInterface $pdf,
        private MergeContextInterface $mergeContext,
    ) {}

    public function name(): string
    {
        return 'update_pdf_template';
    }

    public function effect(): string
    {
        return 'update';
    }

    public function description(): string
    {
        return 'Prepare a change to an existing PDF template: its name, description, whether it is active, or its '
            .'content. New content REPLACES the current content entirely, so send all of it (title and body, plus '
            .'footer and logo if wanted). Cannot be undone; the person confirms on a card, where they can preview '
            .'the new PDF. `template` is its id from list_templates or its exact name. '.$this->contentFormatHelp();
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'template' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Its id (from list_templates) or its exact name'],
                'name' => ['type' => 'string', 'maxLength' => 255],
                'description' => ['type' => 'string', 'maxLength' => 255],
                'active' => ['type' => 'boolean'],
                'title' => ['type' => 'string', 'maxLength' => 200],
                'body' => ['type' => 'string', 'maxLength' => 8000],
                'footer' => ['type' => 'string', 'maxLength' => 500],
                'logo' => ['type' => 'string', 'enum' => ['none', 'tenant_logo', 'attached_image']],
                'logo_file_id' => ['type' => 'string', 'maxLength' => 36],
            ],
            'required' => ['template'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'template-update';
    }

    protected function locate(string $id): ?Model
    {
        return Template::find($id);
    }

    protected function snapshot(Model $record): array
    {
        return [
            'name' => $record->name,
            'description' => $record->description,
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
        $changes = [];

        $name = trim((string) ($arguments['name'] ?? ''));
        if ($name !== '' && $name !== $template->name) {
            $changes['name'] = $name;
        }
        if (array_key_exists('description', $arguments) && trim((string) $arguments['description']) !== (string) $template->description) {
            $changes['description'] = trim((string) $arguments['description']);
        }
        if (array_key_exists('active', $arguments) && (bool) $arguments['active'] !== (bool) $template->is_active) {
            $changes['is_active'] = (bool) $arguments['active'];
        }

        if (array_intersect(self::CONTENT_KEYS, array_keys($arguments)) !== []) {
            if ($template->body_format !== 'html') {
                throw AgentToolFailure::validation(
                    'This template places fields at positions on a background PDF; its content can only be changed '
                    .'in the template editor. Its name, description and active flag can be changed here.'
                );
            }
            if (! isset($arguments['title'], $arguments['body'])) {
                throw AgentToolFailure::validation(
                    'New content replaces the current content entirely: send title and body (and footer, logo if wanted).'
                );
            }
            $changes['content'] = $this->pdfContent($arguments, $context);
        }

        if ($changes === []) {
            throw AgentToolFailure::validation('Nothing would change in that template. Ask the person what to change.');
        }

        return [
            'target_id' => (string) $template->id,
            'label' => $template->name,
            'locale' => $template->locale,
            'before' => $this->snapshot($template),
            'changes' => $changes,
        ];
    }

    public function summarize(array $arguments): array
    {
        $before = $arguments['before'];
        $changes = $arguments['changes'];
        $lines = [['label' => __('agent_actions.template'), 'value' => $before['name'].' ('.strtoupper((string) $arguments['locale']).')']];

        if (isset($changes['name'])) {
            $lines[] = ['label' => __('agent_actions.name'), 'value' => self::change($before['name'], $changes['name'])];
        }
        if (array_key_exists('description', $changes)) {
            $lines[] = ['label' => __('agent_actions.description'), 'value' => self::change($before['description'], $changes['description'])];
        }
        if (array_key_exists('is_active', $changes)) {
            $lines[] = ['label' => __('agent_actions.active'), 'value' => self::change(self::yesNo($before['active']), self::yesNo($changes['is_active']))];
        }
        if (isset($changes['content'])) {
            $lines[] = ['label' => __('agent_actions.content'), 'value' => __('agent_actions.content_replaced')];
            array_push($lines, ...$this->contentLines($changes['content']));
        }

        return $lines;
    }

    public function supportsPreview(array $arguments): bool
    {
        return isset($arguments['changes']['content']);
    }

    public function preview(array $arguments): ?string
    {
        return isset($arguments['changes']['content']) ? $this->renderContent($arguments['changes']['content']) : null;
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $template = $this->confirmable($arguments, $actorId);
        $changes = $arguments['changes'];

        $this->updateTemplate->execute(
            id: (string) $template->id,
            name: $changes['name'] ?? null,
            body: isset($changes['content']) ? $this->contentHtml($changes['content']) : null,
            description: $changes['description'] ?? null,
            isActive: $changes['is_active'] ?? null,
        );

        return [
            'id' => (string) $template->id,
            'label' => $changes['name'] ?? $template->name,
            'link' => "/templates/{$template->id}/edit",
        ];
    }
}
