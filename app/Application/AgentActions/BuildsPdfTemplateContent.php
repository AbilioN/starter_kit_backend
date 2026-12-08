<?php

namespace App\Application\AgentActions;

use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Models\File;
use App\Models\Tenant;
use Illuminate\Support\Facades\Storage;

/**
 * The content of a PDF template the helper writes: plain text the model sends,
 * HTML only this code builds (PdfTemplateDocument escapes everything). Shared
 * by the tools that create a template and replace one's content.
 *
 * The using class provides `$mergeContext` (MergeContextInterface), `$resolver`
 * (PlaceholderResolverService) and `$pdf` (PdfRenderServiceInterface).
 */
trait BuildsPdfTemplateContent
{
    private static array $logoTypes = ['image/png', 'image/jpeg', 'image/gif'];

    private static int $logoMaxBytes = 512 * 1024;

    /** How to write the content, for a tool description. */
    protected function contentFormatHelp(): string
    {
        return 'Write `body` as plain text: "## " starts a section heading, "- " a list item, **bold** for '
            .'emphasis, blank lines between paragraphs. Never write HTML. Fields the document fills in are '
            .'written in braces: '.$this->fieldList().'. `logo`: "none", "tenant_logo" (the organisation\'s '
            .'logo) or "attached_image" (an image the person attached in this chat; pass its file id as '
            .'`logo_file_id`).';
    }

    /**
     * @return array{title: string, body: string, footer: ?string, logo: string, logo_file_id: ?string, logo_name: ?string}
     */
    protected function pdfContent(array $arguments, AgentToolContext $context): array
    {
        $title = trim((string) ($arguments['title'] ?? ''));
        $body = trim((string) ($arguments['body'] ?? ''));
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
            if (! $file || ! in_array($file->mime_type, self::$logoTypes, true)) {
                throw AgentToolFailure::validation(
                    'logo_file_id must be the id of a PNG, JPEG or GIF the person attached in this chat. '
                    .'If they have not attached one yet, ask them to use the paperclip button.'
                );
            }
            if ($file->size > self::$logoMaxBytes) {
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
            'title' => $title,
            'body' => $body,
            'footer' => $footer === '' ? null : $footer,
            'logo' => $logo,
            'logo_file_id' => $logoFileId,
            'logo_name' => $logoName,
        ];
    }

    /** @return list<array{label: string, value: string}> */
    protected function contentLines(array $content): array
    {
        $headings = PdfTemplateDocument::headings($content['body']);
        $fields = PdfTemplateDocument::placeholders($content['title'], $content['body'], (string) $content['footer']);

        return [
            ['label' => __('agent_actions.title'), 'value' => $content['title']],
            [
                'label' => __('agent_actions.content'),
                'value' => __('agent_actions.sections', ['count' => count($headings)])
                    .($headings === [] ? '' : ': '.implode(', ', $headings)),
            ],
            ['label' => __('agent_actions.logo'), 'value' => match ($content['logo']) {
                'tenant_logo' => __('agent_actions.logo_tenant'),
                'attached_image' => __('agent_actions.logo_attached', ['name' => $content['logo_name']]),
                default => __('agent_actions.logo_none'),
            }],
            ['label' => __('agent_actions.fields_used'), 'value' => $fields === [] ? __('agent_actions.none') : '{'.implode('}, {', $fields).'}'],
        ];
    }

    protected function contentHtml(array $content): string
    {
        return PdfTemplateDocument::html($content['title'], $content['body'], $content['footer'], $this->logoDataUri($content));
    }

    /** The PDF this content prints, with sample values in place of the fields. */
    protected function renderContent(array $content): string
    {
        return $this->pdf->renderDocument($this->resolver->resolve($this->contentHtml($content), null, [], true));
    }

    /** Read at render time, from this tenant only: the card is confirmed inside its own request. */
    private function logoDataUri(array $content): ?string
    {
        [$disk, $path, $mime] = match ($content['logo']) {
            'attached_image' => (function () use ($content) {
                $file = File::find($content['logo_file_id']);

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
