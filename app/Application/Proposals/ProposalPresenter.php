<?php

namespace App\Application\Proposals;

use App\Application\Platform\ConnectedTenant;
use App\Application\Platform\PlatformUrls;
use App\Application\Reminders\ReminderLedger;
use App\Models\Admin;
use App\Models\File;
use App\Models\Proposal;
use App\Models\ProposalAcceptance;
use App\Models\ProposalLine;
use App\Models\ResourceBooking;

/**
 * Proposals in the shapes root docs/32 §5 lists: the panel's (everything,
 * with the evidence) and the portal's (what the person reads and signs).
 * `state` is always the effective one: a sent proposal past its date reads
 * as `expired`.
 */
class ProposalPresenter
{
    public function __construct(
        private ProposalSchedule $schedule,
        private ProposalDocument $document,
        private PlatformUrls $urls,
        private ConnectedTenant $tenants,
        private ReminderLedger $reminders,
    ) {}

    /** @return array<string, mixed> one row of the panel's lists */
    public function adminRow(Proposal $proposal): array
    {
        return [
            'id' => (string) $proposal->id,
            'number' => $proposal->number,
            'version' => $proposal->version,
            'title' => $proposal->title,
            'state' => $proposal->effectiveState(),
            'total' => (string) $proposal->total,
            'currency' => $proposal->currency,
            'valid_until' => $proposal->valid_until?->toDateString(),
            'sent_at' => $proposal->sent_at?->toIso8601String(),
            'accepted_at' => $proposal->accepted_at?->toIso8601String(),
            'deal' => $proposal->deal === null ? null : ['id' => (string) $proposal->deal->id, 'title' => $proposal->deal->title],
            'contact' => $proposal->deal?->contact === null ? null : ['id' => (string) $proposal->deal->contact->id, 'name' => $proposal->deal->contact->name],
            'created_at' => $proposal->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, bool>  $can
     * @return array<string, mixed> the panel's editor
     */
    public function admin(Proposal $proposal, array $can): array
    {
        $proposal->loadMissing(['deal.contact', 'resource', 'booking', 'lines', 'acceptance']);
        $contact = $proposal->deal?->contact;
        $acceptance = $proposal->acceptance;
        $admins = Admin::query()->whereIn('id', array_filter([$proposal->created_by_admin_id, $acceptance?->admin_id]))->pluck('name', 'id');

        return [
            ...$this->adminRow($proposal),
            'stored_state' => $proposal->state,
            'contact' => $contact === null ? null : [
                'id' => (string) $contact->id,
                'name' => $contact->name,
                'email' => $contact->email,
                'has_account' => $contact->platform_account_id !== null,
                'is_client' => $contact->hasPortalAccess(),
            ],
            'locale' => $proposal->locale,
            'resource' => $proposal->resource === null ? null : ['id' => (string) $proposal->resource->id, 'name' => $proposal->resource->name, 'kind' => $proposal->resource->kind],
            'starts_on' => $proposal->starts_on?->toDateString(),
            'ends_on' => $proposal->ends_on?->toDateString(),
            'booking' => $proposal->booking === null ? null : [
                'id' => (string) $proposal->booking->id,
                'state' => $proposal->booking->effectiveState(),
                'hold_expires_at' => $proposal->booking->state === ResourceBooking::HELD ? $proposal->booking->hold_expires_at?->toIso8601String() : null,
            ],
            'guests_estimate' => $proposal->guests_estimate,
            'lines' => $proposal->lines->map(fn (ProposalLine $l) => [
                'id' => (string) $l->id,
                'position' => $l->position,
                'kind' => $l->kind,
                'ref' => $l->ref,
                'description' => $l->description,
                'quantity' => (string) $l->quantity,
                'per_guest' => $l->per_guest,
                'unit_price' => (string) $l->unit_price,
                'total' => (string) $l->total,
            ])->values()->all(),
            ...$this->totals($proposal),
            'payment_terms' => PaymentTerms::clean($proposal->payment_terms),
            'schedule' => $this->schedule->lines($proposal),
            'terms' => $proposal->terms,
            'pdf_sha256' => $proposal->pdf_sha256,
            'files' => [
                'pdf' => $this->fileInfo($this->document->file($proposal, 'pdf')),
                'signed_pdf' => $this->fileInfo($this->document->file($proposal, 'signed')),
            ],
            'declined_at' => $proposal->declined_at?->toIso8601String(),
            'decline_reason' => $proposal->decline_reason,
            'withdrawn_at' => $proposal->withdrawn_at?->toIso8601String(),
            'created_by' => $proposal->created_by_admin_id === null ? null : ['id' => (string) $proposal->created_by_admin_id, 'name' => $admins[$proposal->created_by_admin_id] ?? null],
            'updated_at' => $proposal->updated_at?->toIso8601String(),
            'acceptance' => $acceptance === null ? null : [
                'signer_name' => $acceptance->signer_name,
                'via' => $acceptance->via,
                'accepted_at' => $acceptance->created_at?->toIso8601String(),
                'platform_account_id' => $acceptance->platform_account_id,
                // The address the CRM knows the person by; the platform's
                // token carries no e-mail.
                'account_email' => $acceptance->via === ProposalAcceptance::VIA_PORTAL ? $contact?->email : null,
                'recorded_by' => $acceptance->admin_id === null ? null : ['id' => (string) $acceptance->admin_id, 'name' => $admins[$acceptance->admin_id] ?? null],
                'note' => $acceptance->note,
                'ip' => $acceptance->ip,
                'user_agent' => $acceptance->user_agent,
                'document_sha256' => $acceptance->document_sha256,
            ],
            // The reminders sent about it (root docs/33 §7), newest first.
            'reminders' => $this->reminders->forSubjects([(string) $proposal->id])[(string) $proposal->id] ?? [],
            'can' => $can,
        ];
    }

    /** @return array<string, mixed> one row of the portal's list */
    public function portalRow(Proposal $proposal): array
    {
        return [
            'id' => (string) $proposal->id,
            'number' => $proposal->number,
            'version' => $proposal->version,
            'title' => $proposal->title,
            'state' => $proposal->effectiveState(),
            'total' => (string) $proposal->total,
            'currency' => $proposal->currency,
            'valid_until' => $proposal->valid_until?->toDateString(),
            'sent_at' => $proposal->sent_at?->toIso8601String(),
            'accepted_at' => $proposal->accepted_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> what the person reads and signs */
    public function portal(Proposal $proposal): array
    {
        $proposal->loadMissing(['resource', 'lines', 'acceptance']);
        $acceptance = $proposal->acceptance;
        $open = $proposal->effectiveState() === Proposal::SENT;
        $subdomain = $this->tenants->get()?->subdomain ?? '';

        return [
            ...$this->portalRow($proposal),
            'lines' => $proposal->lines->map(fn (ProposalLine $l) => [
                'kind' => $l->kind,
                'description' => $l->description,
                'quantity' => (string) $l->quantity,
                'unit_price' => (string) $l->unit_price,
                'total' => (string) $l->total,
            ])->values()->all(),
            ...$this->totals($proposal),
            'event' => $proposal->resource_id === null && $proposal->starts_on === null ? null : [
                'space' => $proposal->resource?->name,
                'starts_on' => $proposal->starts_on?->toDateString(),
                'ends_on' => $proposal->ends_on?->toDateString(),
                'guests_estimate' => $proposal->guests_estimate,
            ],
            'schedule' => $this->schedule->lines($proposal),
            'terms' => $proposal->terms,
            'pdf_url' => $proposal->pdf_file_id === null ? null : $this->urls->portalApi($subdomain, 'proposals/'.$proposal->id.'/pdf'),
            'pdf_sha256' => $proposal->pdf_sha256,
            'signed_pdf_url' => $proposal->state === Proposal::ACCEPTED ? $this->urls->portalApi($subdomain, 'proposals/'.$proposal->id.'/signed-pdf') : null,
            'acceptance' => $acceptance === null ? null : [
                'signer_name' => $acceptance->signer_name,
                'via' => $acceptance->via === ProposalAcceptance::VIA_STAFF ? ProposalAcceptance::VIA_STAFF : ProposalAcceptance::VIA_PORTAL,
                'accepted_at' => $acceptance->created_at?->toIso8601String(),
            ],
            'can' => ['accept' => $open, 'decline' => $open],
            'decline_reason' => $proposal->decline_reason,
        ];
    }

    /** @return array{subtotal: string, discount_total: string, tax_rate: ?string, tax_total: string, total: string} */
    private function totals(Proposal $proposal): array
    {
        return [
            'subtotal' => (string) $proposal->subtotal,
            'discount_total' => (string) $proposal->discount_total,
            'tax_rate' => $proposal->tax_rate === null ? null : (string) $proposal->tax_rate,
            'tax_total' => (string) $proposal->tax_total,
            'total' => (string) $proposal->total,
        ];
    }

    /** @return array{name: string, size: int, sha256: ?string}|null */
    private function fileInfo(?File $file): ?array
    {
        return $file === null ? null : [
            'name' => $file->original_name,
            'size' => (int) $file->size,
            'sha256' => $file->meta['sha256'] ?? null,
        ];
    }
}
