<?php

namespace App\Application\Proposals;

use App\Application\Services\PlaceholderResolverService;
use App\Application\Templates\MergeContextRegistry;
use App\Application\UseCases\Template\RenderTemplateUseCase;
use App\Application\UseCases\Template\ResolveTemplateLocaleUseCase;
use App\Domain\Entities\Template;
use App\Domain\Repositories\TemplateRepositoryInterface;
use App\Domain\Services\PdfRenderServiceInterface;
use App\Helpers\Settings;
use App\Models\Admin;
use App\Models\File;
use App\Models\Proposal;
use App\Models\ProposalAcceptance;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A proposal's PDF (root docs/32 §3): rendered from the tenant's
 * `proposal_document` template in the proposal's language, stored once when
 * it is sent, and signed when it is accepted.
 *
 * - **The snapshot** is the exact file the person reads and signs: stored on
 *   the private disk through this tenant's `files` table, its SHA-256 kept
 *   on the proposal. A later template edit never changes a sent proposal.
 * - **The signed copy** is the snapshot, untouched, plus one page:
 *   "Electronic acceptance", the evidence. Built by code around escaped
 *   text; made again on demand if it is missing.
 * - **A file is reached only through its proposal**, found in this tenant's
 *   `files` table (root CLAUDE.md: a local file's owner is the `files`
 *   table, never its path).
 */
class ProposalDocument
{
    private const DISK = 'local';

    private const FOLDER = 'proposals';

    public function __construct(
        private TemplateRepositoryInterface $templates,
        private ResolveTemplateLocaleUseCase $resolveLocale,
        private RenderTemplateUseCase $render,
        private PlaceholderResolverService $resolver,
        private MergeContextRegistry $contexts,
        private PdfRenderServiceInterface $pdf,
        private ProposalLanguage $language,
    ) {}

    /** The PDF as it would be sent now. */
    public function render(Proposal $proposal): string
    {
        $locale = $this->language->of($proposal);
        $template = $this->template($locale);

        if ($template !== null) {
            return $this->render->execute($template->id, (string) $proposal->id)['content'];
        }

        // No active template in the tenant (deleted or switched off): the
        // product's own text, through the same resolver and context.
        $html = $this->resolver
            ->withContext($this->contexts->for(ProposalTemplates::DOCUMENT))
            ->resolve(ProposalTemplates::document($locale)['body'], (string) $proposal->id);

        return $this->pdf->renderDocument($html);
    }

    /**
     * Renders and stores the snapshot.
     *
     * @return array{0: File, 1: string} the file and its SHA-256
     */
    public function snapshot(Proposal $proposal): array
    {
        $bytes = $this->render($proposal);
        $sha = hash('sha256', $bytes);

        return [$this->store($proposal, $bytes, 'proposal', $sha), $sha];
    }

    /** The signed copy, made now if it is missing; null until accepted. */
    public function signed(Proposal $proposal): ?File
    {
        $existing = $this->file($proposal, 'signed');

        if ($existing !== null) {
            return $existing;
        }

        $acceptance = $proposal->acceptance()->first();
        $snapshot = $this->file($proposal, 'pdf');

        if ($proposal->state !== Proposal::ACCEPTED || $acceptance === null || $snapshot === null) {
            return null;
        }

        $bytes = $this->pdf->appendPage(Storage::disk($snapshot->disk)->get($snapshot->path), $this->acceptancePage($proposal, $acceptance));
        $file = $this->store($proposal, $bytes, 'signed', hash('sha256', $bytes));

        $proposal->signed_pdf_file_id = (string) $file->id;
        $proposal->save();

        return $file;
    }

    /**
     * The proposal's stored PDF (`pdf`) or signed copy (`signed`), found in
     * this tenant's `files` table under this proposal — or null.
     */
    public function file(Proposal $proposal, string $which): ?File
    {
        $id = $which === 'signed' ? $proposal->signed_pdf_file_id : $proposal->pdf_file_id;

        if ($id === null) {
            return null;
        }

        return File::query()
            ->whereKey($id)
            ->where('uploadable_type', Proposal::class)
            ->where('uploadable_id', (string) $proposal->id)
            ->first();
    }

    public function stream(File $file, string $name): Response
    {
        return response(Storage::disk($file->disk)->get($file->path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.str_replace('"', '', $name).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function fileName(Proposal $proposal, bool $signed = false): string
    {
        return Str::slug($proposal->number.'-v'.$proposal->version.($signed ? '-signed' : '')).'.pdf';
    }

    /** Deletes a stored file that its transaction did not keep. */
    public function discard(?File $file): void
    {
        if ($file === null) {
            return;
        }

        Storage::disk($file->disk)->delete($file->path);
    }

    private function store(Proposal $proposal, string $bytes, string $kind, string $sha): File
    {
        $stored = Str::uuid().'.pdf';
        $path = self::FOLDER.'/'.$stored;
        Storage::disk(self::DISK)->put($path, $bytes);

        return File::create([
            'original_name' => $this->fileName($proposal, $kind === 'signed'),
            'stored_name' => $stored,
            'disk' => self::DISK,
            'path' => $path,
            'mime_type' => 'application/pdf',
            'size' => strlen($bytes),
            'uploadable_type' => Proposal::class,
            'uploadable_id' => (string) $proposal->id,
            'folder' => self::FOLDER,
            'is_public' => false,
            'meta' => ['kind' => $kind, 'sha256' => $sha],
        ]);
    }

    private function template(string $locale): ?Template
    {
        $active = array_values(array_filter(
            $this->templates->findAllByKey(ProposalTemplates::DOCUMENT),
            fn (Template $t) => $t->isActive && $t->type === 'pdf' && $t->bodyFormat === 'html',
        ));

        if ($active === []) {
            return null;
        }

        $chosen = $this->resolveLocale->execute(array_map(fn (Template $t) => $t->locale, $active), $locale);

        foreach ($active as $template) {
            if ($template->locale === $chosen) {
                return $template;
            }
        }

        return $active[0];
    }

    /** The "Electronic acceptance" page: the evidence, in the proposal's language. */
    private function acceptancePage(Proposal $proposal, ProposalAcceptance $acceptance): string
    {
        $locale = $this->language->of($proposal);
        $zone = (string) (Settings::get('app.timezone') ?: config('app.timezone', 'UTC'));
        $e = fn (?string $v) => ProposalMergeContext::e($v);
        $t = fn (string $key, array $replace = []) => __('proposals.document.'.$key, $replace, $locale);

        try {
            $at = $acceptance->created_at->copy()->setTimezone($zone);
        } catch (\Throwable) {
            $at = $acceptance->created_at->copy();
        }

        $rows = [
            [$t('signer'), $acceptance->signer_name],
            [$t('accepted_at'), ProposalFormat::dateTime($at, $locale).' ('.$at->getTimezone()->getName().')'],
            [$t('via'), $t($acceptance->via === ProposalAcceptance::VIA_STAFF ? 'via_staff' : 'via_portal')],
        ];

        if ($acceptance->via === ProposalAcceptance::VIA_STAFF) {
            $rows[] = [$t('recorded_by'), Admin::query()->find($acceptance->admin_id)?->name ?? '—'];
            $rows[] = [$t('note'), $acceptance->note ?? '—'];
        } else {
            $rows[] = [$t('ip'), $acceptance->ip ?? '—'];
            $rows[] = [$t('user_agent'), $acceptance->user_agent ?? '—'];
        }

        $rows[] = [$t('email'), $proposal->deal?->contact?->email ?? '—'];
        $rows[] = [$t('sha256'), $acceptance->document_sha256];

        $body = '';

        foreach ($rows as [$label, $value]) {
            $body .= '<tr><td style="padding:2mm; border-bottom:0.2mm solid #d1d5db; width:35%; color:#4b5563;">'.$e($label).'</td>'
                .'<td style="padding:2mm; border-bottom:0.2mm solid #d1d5db; font-family:monospace;">'.$e($value).'</td></tr>';
        }

        return '<h1 style="font-size:18pt;">'.$e($t('acceptance_title')).'</h1>'
            .'<p>'.$e($t('acceptance_intro', ['number' => $proposal->number, 'version' => $proposal->version])).'</p>'
            .'<table style="width:100%; border-collapse:collapse;">'.$body.'</table>'
            .'<p style="margin-top:6mm; font-size:9pt; color:#6b7280;">'.$e($t('acceptance_footer')).'</p>';
    }
}
