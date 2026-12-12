<?php

namespace App\Application\UseCases\Proposals;

use App\Application\Payments\EventCharges;
use App\Application\Proposals\PaymentTerms;
use App\Application\Proposals\ProposalLanguage;
use App\Application\Proposals\ProposalNumbers;
use App\Application\Proposals\ProposalSettings;
use App\Application\Proposals\ProposalTotals;
use App\Domain\Exceptions\EventConflictException;
use App\Models\Admin;
use App\Models\Deal;
use App\Models\Proposal;
use App\Models\ProposalLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Building a proposal (root docs/32 §2, §5.3): a new draft, its edits, a new
 * version of a sent one, and withdrawing one.
 *
 * - **Only a draft is edited** (409 `proposal_closed` otherwise). Its lines
 *   are the whole list on every save, as menus' are: with `id` updated,
 *   without created, left out deleted — nothing refers to a draft's lines.
 * - **Totals are computed on every save**, per-guest lines following the
 *   estimate of guests (ProposalTotals).
 * - **A new version** is a draft copy with the same number and `version +
 *   1`, from a sent, accepted, declined or expired one — one draft per
 *   number at a time (409 `draft_exists`).
 */
class ManageProposalsUseCase
{
    private const HEADER = ['title', 'valid_until', 'resource_id', 'starts_on', 'ends_on', 'guests_estimate', 'tax_rate', 'terms'];

    public function __construct(
        private ProposalNumbers $numbers,
        private ProposalSettings $settings,
        private ProposalLanguage $language,
    ) {}

    /** @param array<string, mixed> $data validated */
    public function create(Deal $deal, array $data, Admin $admin): Proposal
    {
        $locale = $this->language->forContact($deal->contact);

        return DB::transaction(function () use ($deal, $data, $admin, $locale) {
            $proposal = new Proposal([
                'deal_id' => $deal->id,
                'number' => $this->numbers->next(),
                'version' => 1,
                'title' => mb_substr(trim((string) ($data['title'] ?? '')) ?: (string) $deal->title, 0, 160),
                'state' => Proposal::DRAFT,
                'currency' => strtoupper((string) ($deal->currency ?: EventCharges::tenantCurrency())),
                'valid_until' => $data['valid_until'] ?? Proposal::today()->addDays($this->settings->validityDays())->toDateString(),
                'resource_id' => $data['resource_id'] ?? null,
                'starts_on' => $data['starts_on'] ?? null,
                'ends_on' => $data['ends_on'] ?? ($data['starts_on'] ?? null),
                'guests_estimate' => $data['guests_estimate'] ?? null,
                'payment_terms' => $this->settings->paymentTerms(),
                'terms' => $this->settings->terms($locale),
                'created_by_admin_id' => $admin->id,
            ]);

            $this->assertDates($proposal);
            $proposal->save();

            return $proposal->fresh('lines');
        });
    }

    /** @param array<string, mixed> $data validated */
    public function update(Proposal $proposal, array $data): Proposal
    {
        return DB::transaction(function () use ($proposal, $data) {
            $locked = $this->lockDraft($proposal);

            foreach (self::HEADER as $field) {
                if (array_key_exists($field, $data)) {
                    $locked->{$field} = $field === 'title' ? mb_substr(trim((string) $data[$field]), 0, 160) : $data[$field];
                }
            }

            if (array_key_exists('payment_terms', $data)) {
                $locked->payment_terms = PaymentTerms::clean((array) $data['payment_terms'], (array) $locked->payment_terms);
            }

            // One day unless said otherwise.
            if ($locked->starts_on !== null && $locked->ends_on === null) {
                $locked->ends_on = $locked->starts_on;
            }

            $this->assertDates($locked);

            if (array_key_exists('lines', $data)) {
                $this->replaceLines($locked, (array) $data['lines']);
            }

            $this->recompute($locked);

            return $locked->fresh('lines');
        });
    }

    /** A draft copy of a sent, accepted, declined or expired proposal, under the same number. */
    public function newVersion(Proposal $proposal, Admin $admin): Proposal
    {
        if (! in_array($proposal->state, [Proposal::SENT, Proposal::ACCEPTED, Proposal::DECLINED], true)) {
            throw new EventConflictException(__('proposals.errors.not_versionable'), 'proposal_closed', ['state' => $proposal->effectiveState()]);
        }

        return DB::transaction(function () use ($proposal, $admin) {
            $siblings = Proposal::query()->where('number', $proposal->number)->lockForUpdate()->get();
            $draft = $siblings->firstWhere('state', Proposal::DRAFT);

            if ($draft !== null) {
                throw new EventConflictException(__('proposals.errors.draft_exists'), 'draft_exists', ['id' => (string) $draft->id, 'version' => $draft->version]);
            }

            $copy = $proposal->replicate([
                'state', 'locale', 'booking_id', 'pdf_file_id', 'pdf_sha256', 'signed_pdf_file_id',
                'sent_at', 'accepted_at', 'declined_at', 'decline_reason', 'withdrawn_at',
            ]);
            $copy->version = (int) $siblings->max('version') + 1;
            $copy->state = Proposal::DRAFT;
            $copy->created_by_admin_id = $admin->id;

            if ($copy->valid_until === null || $copy->valid_until->toDateString() < Proposal::today()->toDateString()) {
                $copy->valid_until = Proposal::today()->addDays($this->settings->validityDays())->toDateString();
            }

            $copy->save();

            foreach ($proposal->lines()->get() as $line) {
                $copy->lines()->create($line->only(['position', 'kind', 'ref', 'description', 'quantity', 'per_guest', 'unit_price', 'total']));
            }

            return $copy->fresh('lines');
        });
    }

    /** A sent proposal taken back (§4.3). Its hold, if any, is left to lapse. */
    public function withdraw(Proposal $proposal): Proposal
    {
        return DB::transaction(function () use ($proposal) {
            $locked = Proposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();

            if ($locked->state !== Proposal::SENT) {
                throw new EventConflictException(__('proposals.errors.closed'), 'proposal_closed', ['state' => $locked->effectiveState()]);
            }

            $locked->state = Proposal::WITHDRAWN;
            $locked->withdrawn_at = now();
            $locked->save();

            return $locked;
        });
    }

    /** The totals again, from the lines as stored; per-guest lines follow the estimate. */
    public function recompute(Proposal $proposal): void
    {
        $lines = $proposal->lines()->get();

        foreach ($lines as $line) {
            $computed = ProposalTotals::line($line->only(['kind', 'quantity', 'per_guest', 'unit_price']), $proposal->guests_estimate);

            if ((string) $line->quantity !== $computed['quantity'] || (string) $line->total !== $computed['total']) {
                $line->update($computed);
            }
        }

        $proposal->fill(ProposalTotals::totals($lines, $proposal->tax_rate));
        $proposal->save();
    }

    private function lockDraft(Proposal $proposal): Proposal
    {
        $locked = Proposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();

        if ($locked->state !== Proposal::DRAFT) {
            throw new EventConflictException(__('proposals.errors.closed'), 'proposal_closed', ['state' => $locked->effectiveState()]);
        }

        return $locked;
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function replaceLines(Proposal $proposal, array $lines): void
    {
        $existing = $proposal->lines()->get()->keyBy(fn (ProposalLine $l) => (string) $l->id);
        $kept = [];

        foreach (array_values($lines) as $i => $data) {
            $id = isset($data['id']) && $data['id'] !== '' ? (string) $data['id'] : null;
            $line = $id === null ? new ProposalLine(['proposal_id' => $proposal->id]) : ($existing->get($id)
                ?? throw ValidationException::withMessages(["lines.{$i}.id" => __('proposals.validation.line_not_found')]));

            $line->fill([
                'position' => $i,
                'kind' => $data['kind'],
                'ref' => $data['ref'] ?? null,
                'description' => trim((string) $data['description']),
                'quantity' => $data['quantity'] ?? 1,
                'per_guest' => (bool) ($data['per_guest'] ?? false),
                'unit_price' => $data['unit_price'] ?? 0,
            ]);
            $line->fill(ProposalTotals::line($line->only(['kind', 'quantity', 'per_guest', 'unit_price']), $proposal->guests_estimate));
            $line->save();
            $kept[] = (string) $line->id;
        }

        foreach ($existing as $id => $line) {
            if (! in_array($id, $kept, true)) {
                $line->delete();
            }
        }
    }

    private function assertDates(Proposal $proposal): void
    {
        if ($proposal->starts_on !== null && $proposal->ends_on !== null && $proposal->ends_on->lessThan($proposal->starts_on)) {
            throw ValidationException::withMessages(['ends_on' => __('proposals.validation.ends_before_starts')]);
        }

        if ($proposal->ends_on !== null && $proposal->starts_on === null) {
            throw ValidationException::withMessages(['starts_on' => __('proposals.validation.starts_required')]);
        }
    }
}
