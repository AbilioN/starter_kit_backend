<?php

namespace App\Application\AgentActions;

use App\Application\Services\PlaceholderResolverService;
use App\Application\UseCases\Template\CreateTemplateUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\Services\MergeContextInterface;
use App\Domain\Services\PdfRenderServiceInterface;

/**
 * Proposes a PDF template written in conversation with the person.
 *
 * The card can show the real PDF before anything is saved (`preview()`), and
 * the saved template is an ordinary HTML-bodied PDF template: it opens in the
 * template editor and can be edited by hand afterwards.
 */
class CreatePdfTemplateTool extends ProposingTool
{
    use BuildsPdfTemplateContent;

    public function __construct(
        private CreateTemplateUseCase $createTemplate,
        private PlaceholderResolverService $resolver,
        private PdfRenderServiceInterface $pdf,
        private MergeContextInterface $mergeContext,
    ) {}

    public function name(): string
    {
        return 'create_pdf_template';
    }

    public function description(): string
    {
        return 'Prepare a PDF template (a document the organisation fills in and prints). Nothing is saved until '
            .'the person confirms it on a card, where they can also preview the PDF. '.$this->contentFormatHelp();
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Name in the template list.'],
                'title' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Heading printed at the top.'],
                'body' => ['type' => 'string', 'maxLength' => 8000],
                'footer' => ['type' => 'string', 'maxLength' => 500],
                'logo' => ['type' => 'string', 'enum' => ['none', 'tenant_logo', 'attached_image']],
                'logo_file_id' => ['type' => 'string', 'maxLength' => 36],
                'locale' => ['type' => 'string', 'enum' => array_values(config('app.available_locales', ['en']))],
                'description' => ['type' => 'string', 'maxLength' => 255],
            ],
            'required' => ['name', 'title', 'body'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'template-create';
    }

    protected function normalize(array $arguments, AgentToolContext $context): array
    {
        return [
            'name' => trim($arguments['name']),
            ...$this->pdfContent($arguments, $context),
            'locale' => $arguments['locale'] ?? app()->getLocale(),
            'description' => trim((string) ($arguments['description'] ?? '')) ?: null,
        ];
    }

    public function summarize(array $arguments): array
    {
        return [
            ['label' => __('agent_actions.name'), 'value' => $arguments['name']],
            ...$this->contentLines($arguments),
            ['label' => __('agent_actions.language'), 'value' => strtoupper($arguments['locale'])],
        ];
    }

    public function supportsPreview(array $arguments): bool
    {
        return true;
    }

    public function preview(array $arguments): ?string
    {
        return $this->renderContent($arguments);
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $template = $this->createTemplate->execute(
            name: $arguments['name'],
            type: 'pdf',
            bodyFormat: 'html',
            body: $this->contentHtml($arguments),
            description: $arguments['description'],
            locale: $arguments['locale'],
        );

        return ['id' => $template->id, 'label' => $arguments['name'], 'link' => "/templates/{$template->id}/edit"];
    }
}
