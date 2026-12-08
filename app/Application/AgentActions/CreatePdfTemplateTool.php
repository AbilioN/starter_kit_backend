<?php

namespace App\Application\AgentActions;

use App\Application\Services\PlaceholderResolverService;
use App\Application\UseCases\Template\CreateTemplateUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Domain\Services\MergeContextInterface;
use App\Domain\Services\PdfRenderServiceInterface;
use App\Models\File;
use App\Models\Tenant;
use Illuminate\Support\Facades\Storage;

/**
 * Proposes a PDF template written in conversation with the person.
 *
 * The card can show the real PDF before anything is saved (`preview()`), and
 * the saved template is an ordinary HTML-bodied PDF template: it opens in the
 * template editor and can be edited by hand afterwards.
 */
class CreatePdfTemplateTool extends ProposingTool
{
    private const LOGO_TYPES = ['image/png', 'image/jpeg', 'image/gif'];
    private const LOGO_MAX_BYTES = 512 * 1024;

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
            .'the person confirms it on a card, where they can also preview the PDF. Write `body` as plain text: '
            .'"## " starts a section heading, "- " a list item, **bold** for emphasis, blank lines between '
            .'paragraphs. Never write HTML. Fields the document fills in are written in braces: '
            .$this->fieldList().'. `logo`: "none", "tenant_logo" (the organisation\'s logo) or "attached_image" '
            .'(an image the person attached in this chat; pass its file id as `logo_file_id`).';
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
        $title = trim($arguments['title']);
        $body = trim($arguments['body']);
        $footer = trim((string) ($arguments['footer'] ?? ''));

        if ($title === '' || $body === '') {
            throw AgentToolFailure::validation('title and body cannot be empty.');
        }
        if (preg_match('/<\s*[a-z!\/]/i', $title.$body.$footer) === 1) {
            throw AgentToolFailure::validation('Write plain text, not HTML: "## " for headings, "- " for list items.');
        }

        $known = array_column($this->mergeContext->fields(), 'key');
        $unknown = array_diff(PdfTemplateDocument::placeholders($title, $body, $footer), $known);
        if ($unknown !== []) {
            throw AgentToolFailure::validation(
                'Unknown fields: {'.implode('}, {', $unknown).'}. Only these exist: '.$this->fieldList()
                .'. Write anything else as plain text, or leave a blank line for it (e.g. "Name: ________").'
            );
        }

        $logo = $arguments['logo'] ?? 'none';
        $logoName = null;
        $logoFileId = null;

        if ($logo === 'attached_image') {
            $file = File::find($arguments['logo_file_id'] ?? '');
            if (! $file || ! in_array($file->mime_type, self::LOGO_TYPES, true)) {
                throw AgentToolFailure::validation(
                    'logo_file_id must be the id of a PNG, JPEG or GIF the person attached in this chat. '
                    .'If they have not attached one yet, ask them to use the paperclip button.'
                );
            }
            if ($file->size > self::LOGO_MAX_BYTES) {
                throw AgentToolFailure::validation('That image is larger than 512 KB. Ask for a smaller one.');
            }
            $logoFileId = $file->id;
            $logoName = $file->original_name;
        } elseif ($logo === 'tenant_logo' && ! Tenant::find($context->tenantId)?->logo_path) {
            throw AgentToolFailure::validation(
                'This organisation has no logo uploaded (Settings). Use "none" or ask the person to attach an image.'
            );
        }

        return [
            'name' => trim($arguments['name']),
            'title' => $title,
            'body' => $body,
            'footer' => $footer === '' ? null : $footer,
            'logo' => $logo,
            'logo_file_id' => $logoFileId,
            'logo_name' => $logoName,
            'locale' => $arguments['locale'] ?? app()->getLocale(),
            'description' => trim((string) ($arguments['description'] ?? '')) ?: null,
        ];
    }

    public function summarize(array $arguments): array
    {
        $headings = PdfTemplateDocument::headings($arguments['body']);
        $fields = PdfTemplateDocument::placeholders($arguments['title'], $arguments['body'], (string) $arguments['footer']);

        return [
            ['label' => __('agent_actions.name'), 'value' => $arguments['name']],
            ['label' => __('agent_actions.title'), 'value' => $arguments['title']],
            [
                'label' => __('agent_actions.content'),
                'value' => __('agent_actions.sections', ['count' => count($headings)])
                    .($headings === [] ? '' : ': '.implode(', ', $headings)),
            ],
            ['label' => __('agent_actions.logo'), 'value' => match ($arguments['logo']) {
                'tenant_logo' => __('agent_actions.logo_tenant'),
                'attached_image' => __('agent_actions.logo_attached', ['name' => $arguments['logo_name']]),
                default => __('agent_actions.logo_none'),
            }],
            ['label' => __('agent_actions.fields_used'), 'value' => $fields === [] ? __('agent_actions.none') : '{'.implode('}, {', $fields).'}'],
            ['label' => __('agent_actions.language'), 'value' => strtoupper($arguments['locale'])],
        ];
    }

    public function supportsPreview(): bool
    {
        return true;
    }

    public function preview(array $arguments): ?string
    {
        $html = $this->resolver->resolve($this->html($arguments), null, [], true);

        return $this->pdf->renderDocument($html);
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $template = $this->createTemplate->execute(
            name: $arguments['name'],
            type: 'pdf',
            bodyFormat: 'html',
            body: $this->html($arguments),
            description: $arguments['description'],
            locale: $arguments['locale'],
        );

        return ['id' => $template->id, 'label' => $arguments['name'], 'link' => "/templates/{$template->id}/edit"];
    }

    private function html(array $arguments): string
    {
        return PdfTemplateDocument::html($arguments['title'], $arguments['body'], $arguments['footer'], $this->logo($arguments));
    }

    /** Read at render time, from this tenant only: the card is confirmed inside its own request. */
    private function logo(array $arguments): ?string
    {
        [$disk, $path, $mime] = match ($arguments['logo']) {
            'attached_image' => (function () use ($arguments) {
                $file = File::find($arguments['logo_file_id']);

                return $file ? [$file->disk, $file->path, $file->mime_type] : [null, null, null];
            })(),
            'tenant_logo' => (function () {
                $path = app()->bound('currentTenant') ? app('currentTenant')->logo_path : null;

                return $path ? ['public', $path, null] : [null, null, null];
            })(),
            default => [null, null, null],
        };

        if ($disk === null || ! Storage::disk($disk)->exists($path)) {
            return null;
        }

        $bytes = Storage::disk($disk)->get($path);
        $mime ??= (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    private function fieldList(): string
    {
        return implode(', ', array_map(fn (array $f) => '{'.$f['key'].'}', $this->mergeContext->fields()));
    }
}
