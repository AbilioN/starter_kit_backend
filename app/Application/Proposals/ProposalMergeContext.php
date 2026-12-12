<?php

namespace App\Application\Proposals;

use App\Domain\Services\MergeContextInterface;
use App\Models\Proposal;
use App\Models\ProposalLine;

/**
 * What the `proposal_document` template can say (root docs/32 §3): the
 * proposal, its contact and event, its lines and totals, the payment
 * schedule and the terms.
 *
 * **Every value is escaped here**, because the resolver substitutes values
 * as they are and the result goes to mPDF: a contact called
 * `<img src=…>` must print as text. Only the two tables and the terms'
 * paragraphs are HTML, and that HTML is built by this class around escaped
 * text — no stored or typed string ever reaches the PDF as markup.
 *
 * Money and dates are written in the proposal's language and currency.
 */
class ProposalMergeContext implements MergeContextInterface
{
    public function __construct(
        private ProposalLanguage $language,
        private ProposalSchedule $schedule,
    ) {}

    public function fields(): array
    {
        return [
            ['key' => 'proposal.number', 'label' => 'Proposal number'],
            ['key' => 'proposal.version', 'label' => 'Version'],
            ['key' => 'proposal.title', 'label' => 'Title'],
            ['key' => 'proposal.date', 'label' => 'Date sent'],
            ['key' => 'proposal.valid_until', 'label' => 'Valid until'],
            ['key' => 'contact.name', 'label' => 'Contact name'],
            ['key' => 'contact.email', 'label' => 'Contact e-mail'],
            ['key' => 'contact.phone', 'label' => 'Contact phone'],
            ['key' => 'event.space', 'label' => 'Space'],
            ['key' => 'event.date', 'label' => 'Event date'],
            ['key' => 'event.guests', 'label' => 'Estimated guests'],
            ['key' => 'proposal.lines', 'label' => 'Lines (table)'],
            ['key' => 'proposal.subtotal', 'label' => 'Subtotal'],
            ['key' => 'proposal.discount', 'label' => 'Discount'],
            ['key' => 'proposal.tax_rate', 'label' => 'Tax rate'],
            ['key' => 'proposal.tax', 'label' => 'Tax'],
            ['key' => 'proposal.total', 'label' => 'Total'],
            ['key' => 'proposal.schedule', 'label' => 'Payment schedule (table)'],
            ['key' => 'proposal.terms', 'label' => 'Terms'],
        ];
    }

    public function values(int|string $recordId): array
    {
        $proposal = Proposal::query()->with(['deal.contact', 'resource', 'lines'])->find($recordId);

        return $proposal === null ? [] : $this->of($proposal);
    }

    /** @return array<string, string> */
    public function of(Proposal $proposal): array
    {
        $locale = $this->language->of($proposal);
        $contact = $proposal->deal?->contact;
        $money = fn ($amount) => ProposalFormat::money($amount ?? 0, $proposal->currency, $locale);

        $tenant = app()->bound('currentTenant') ? app('currentTenant') : null;

        return [
            // The resolver would put the name in raw; in this document every
            // value is escaped, the business's own name included.
            '{company}' => self::e($tenant?->name),
            '{proposal.number}' => self::e($proposal->number),
            '{proposal.version}' => self::e((string) $proposal->version),
            '{proposal.title}' => self::e($proposal->title),
            '{proposal.date}' => self::e(ProposalFormat::date($proposal->sent_at ?? Proposal::today(), $locale)),
            '{proposal.valid_until}' => self::e(ProposalFormat::date($proposal->valid_until, $locale)),
            '{contact.name}' => self::e($contact?->name),
            '{contact.email}' => self::e($contact?->email),
            '{contact.phone}' => self::e($contact?->phone),
            '{event.space}' => self::e($proposal->resource?->name),
            '{event.date}' => self::e(ProposalFormat::dateRange($proposal->starts_on, $proposal->ends_on, $locale)),
            '{event.guests}' => self::e($proposal->guests_estimate === null ? '' : (string) $proposal->guests_estimate),
            '{proposal.lines}' => $this->linesTable($proposal, $locale),
            '{proposal.subtotal}' => self::e($money($proposal->subtotal)),
            '{proposal.discount}' => self::e($money($proposal->discount_total)),
            '{proposal.tax_rate}' => self::e(ProposalFormat::percent($proposal->tax_rate, $locale)),
            '{proposal.tax}' => self::e($money($proposal->tax_total)),
            '{proposal.total}' => self::e($money($proposal->total)),
            '{proposal.schedule}' => $this->scheduleTable($proposal, $locale),
            '{proposal.terms}' => self::paragraphs($proposal->terms),
        ];
    }

    private function linesTable(Proposal $proposal, string $locale): string
    {
        $head = fn (string $key, bool $num = false) => '<th style="text-align:'.($num ? 'right' : 'left').'; border-bottom:0.3mm solid #374151; padding:1.5mm;">'
            .self::e(__('proposals.document.'.$key, [], $locale)).'</th>';
        $cell = fn (string $text, bool $num = false) => '<td style="text-align:'.($num ? 'right' : 'left').'; border-bottom:0.2mm solid #d1d5db; padding:1.5mm;">'.self::e($text).'</td>';

        $rows = $proposal->lines->map(fn (ProposalLine $line) => '<tr>'
            .$cell($line->description)
            .$cell(ProposalFormat::quantity($line->quantity, $locale), true)
            .$cell(ProposalFormat::money($line->kind === ProposalLine::DISCOUNT ? -abs((float) $line->unit_price) : $line->unit_price, $proposal->currency, $locale), true)
            .$cell(ProposalFormat::money($line->total, $proposal->currency, $locale), true)
            .'</tr>')->implode('');

        return '<table style="width:100%; border-collapse:collapse;"><thead><tr>'
            .$head('description').$head('quantity', true).$head('unit_price', true).$head('line_total', true)
            .'</tr></thead><tbody>'.$rows.'</tbody></table>';
    }

    private function scheduleTable(Proposal $proposal, string $locale): string
    {
        $lines = $this->schedule->lines($proposal, $locale);

        if ($lines === []) {
            return '';
        }

        $head = fn (string $key, bool $num = false) => '<th style="text-align:'.($num ? 'right' : 'left').'; border-bottom:0.3mm solid #374151; padding:1.5mm;">'
            .self::e(__('proposals.document.'.$key, [], $locale)).'</th>';
        $cell = fn (string $text, bool $num = false) => '<td style="text-align:'.($num ? 'right' : 'left').'; border-bottom:0.2mm solid #d1d5db; padding:1.5mm;">'.self::e($text).'</td>';

        $rows = '';

        foreach ($lines as $line) {
            $rows .= '<tr>'.$cell($line['description'])
                .$cell(ProposalFormat::date(\Carbon\CarbonImmutable::parse($line['due_on']), $locale))
                .$cell(ProposalFormat::money($line['amount'], $proposal->currency, $locale), true).'</tr>';
        }

        $note = '<p style="font-size:8pt; color:#6b7280;">'.self::e(__('proposals.document.schedule_note', [], $locale)).'</p>';

        return '<table style="width:100%; border-collapse:collapse;"><thead><tr>'
            .$head('payment').$head('due_on').$head('amount', true)
            .'</tr></thead><tbody>'.$rows.'</tbody></table>'.$note;
    }

    /** Plain text, escaped, its blank-line-separated blocks as paragraphs and its line breaks kept. */
    public static function paragraphs(?string $text): string
    {
        $text = trim(str_replace("\r\n", "\n", (string) $text));

        if ($text === '') {
            return '';
        }

        $blocks = preg_split('/\n\s*\n/', $text) ?: [];

        return implode('', array_map(fn (string $block) => '<p>'.nl2br(self::e(trim($block)), false).'</p>', $blocks));
    }

    public static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
