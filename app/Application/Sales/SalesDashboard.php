<?php

namespace App\Application\Sales;

use App\Application\CustomFields\FieldViewer;
use App\Application\Services\TenantClock;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\CustomFields\Types\SelectType;
use App\Models\Deal;
use App\Models\LeadForm;
use App\Models\PipelineStage;
use App\Models\Resource;
use App\Models\ResourceBooking;
use App\Helpers\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The sales dashboard (root docs/34): where inquiries come from, how deals
 * convert stage by stage, the value in the pipeline, and how the spaces are
 * taken in the months ahead.
 *
 * Every deal figure is over the deals the viewer can read, through the same
 * `scopeReadable` the lists and the board use (§1.2). The dashboard crosses
 * dimensions — source by stage by month by person — and each cross is one
 * more filter over what a masked deal hides, so it never counts one.
 *
 * Money is summed in cents and never across currencies (§1.6). Months are
 * bucketed here, in the tenant's zone, rather than by the database, whose
 * time zone functions differ between MySQL and SQLite (§4).
 */
final class SalesDashboard
{
    /** How many lost reasons the funnel lists. */
    public const REASONS = 5;

    /** A booking longer than this is counted for this many days only. */
    private const MAX_BOOKING_DAYS = 400;

    private string $currency = 'EUR';

    public function __construct(
        private ProjectCustomFieldsUseCase $customFields,
        private TenantClock $clock,
    ) {}

    /**
     * What "group by" may be for this viewer: the source, then each select
     * field on deals they may see.
     *
     * @return array<int, array{key: string, label: ?string, field?: array<string, mixed>}>
     */
    public function groupOptions(FieldViewer $viewer): array
    {
        $options = [['key' => SalesFilters::SOURCE, 'label' => null]];

        // Once the tenant has had a website form (root docs/35 §1.10).
        if (LeadForm::withTrashed()->exists()) {
            $options[] = ['key' => SalesFilters::FORM, 'label' => null];
        }

        foreach ($this->customFields->visibleFieldsOfType('deals', $viewer, 'select') as $field) {
            $options[] = ['key' => 'field:'.$field['num'], 'label' => (string) $field['label'], 'field' => $field];
        }

        return $options;
    }

    /**
     * @param  bool  $occupancy  whether the viewer may see the spaces' dates
     * @return array<string, mixed>
     */
    public function build(FieldViewer $viewer, SalesFilters $filters, string $scope, bool $occupancy): array
    {
        $this->currency = strtoupper((string) Settings::get('crm.currency', 'EUR')) ?: 'EUR';

        $options = $this->groupOptions($viewer);
        $group = collect($options)->firstWhere('key', $filters->groupBy)
            ?? throw new InvalidArgumentException("Unknown group: {$filters->groupBy}");
        $groupKey = match (true) {
            isset($group['field']) => 'deals.'.$this->fieldColumn($group['field']).' as group_key',
            $group['key'] === SalesFilters::FORM => DB::raw('(select lead_submissions.lead_form_id from lead_submissions where lead_submissions.deal_id = deals.id limit 1) as group_key'),
            default => 'deals.source as group_key',
        };

        $cohort = $this->deals($viewer, $filters)
            ->where('deals.created_at', '>=', $filters->from)
            ->where('deals.created_at', '<', $filters->until)
            ->toBase()
            ->get([
                'deals.id', 'deals.created_at', 'deals.won_at', 'deals.lost_at', 'deals.lost_reason',
                'deals.value', 'deals.currency', 'deals.stage_id', $groupKey,
            ]);

        $won = $this->deals($viewer, $filters)
            ->where('deals.won_at', '>=', $filters->from)
            ->where('deals.won_at', '<', $filters->until)
            ->toBase()
            ->get(['deals.created_at', 'deals.won_at', 'deals.value', 'deals.currency']);

        return [
            'period' => ['from' => $filters->firstDay(), 'to' => $filters->lastDay(), 'zone' => $filters->zone],
            'currency' => $this->currency,
            'scope' => $scope,
            'pipeline' => $filters->pipeline ? ['id' => (string) $filters->pipeline->id, 'name' => $filters->pipeline->name] : null,
            'headline' => $this->headline($viewer, $filters, $cohort, $won),
            'sources' => [
                'group_by' => $filters->groupBy,
                'options' => array_map(fn (array $o) => ['key' => $o['key'], 'label' => $o['label']], $options),
                'rows' => $this->sources($cohort, $group['field'] ?? null, $group['key'] === SalesFilters::FORM ? $this->formNames() : null),
            ],
            'funnel' => $filters->pipeline ? $this->funnel($viewer, $filters, $cohort) : null,
            'months' => $this->months($filters, $cohort, $won),
            'occupancy' => $occupancy ? $this->occupancy() : null,
        ];
    }

    /** The deals this viewer reads, narrowed to one person and one pipeline when asked. */
    private function deals(FieldViewer $viewer, SalesFilters $filters, bool $inPipeline = true): Builder
    {
        $query = Deal::query();
        $this->customFields->scopeReadable('deals', $query, $viewer);

        if ($filters->personId !== null) {
            // One person's figures are what that person would read as their
            // own: assigned to them, or unassigned and created by them.
            $this->customFields->scopeReadable('deals', $query, new FieldViewer(adminId: $filters->personId));
        }

        if ($inPipeline && $filters->pipeline !== null) {
            $query->where('deals.pipeline_id', $filters->pipeline->id);
        }

        return $query;
    }

    /** @param array<string, mixed> $field a catalogue row */
    private function fieldColumn(array $field): string
    {
        $column = (string) ($field['column'] ?? '');

        // The catalogue only ever names cf_<n>; refuse anything else rather
        // than let it reach the query.
        if (preg_match('/^cf_\d+$/', $column) !== 1) {
            throw new InvalidArgumentException("Not a tenant field column: {$column}");
        }

        return $column;
    }

    /** @return array<string, mixed> */
    private function headline(FieldViewer $viewer, SalesFilters $filters, Collection $cohort, Collection $won): array
    {
        $lost = $this->deals($viewer, $filters)
            ->where('deals.lost_at', '>=', $filters->from)
            ->where('deals.lost_at', '<', $filters->until)
            ->count();

        $open = $this->deals($viewer, $filters)
            ->whereNull('deals.won_at')
            ->whereNull('deals.lost_at')
            ->toBase()
            ->get(['deals.value', 'deals.currency']);

        $days = $won
            ->map(fn ($d) => intdiv(max(0, CarbonImmutable::parse($d->won_at, 'UTC')->getTimestamp() - CarbonImmutable::parse($d->created_at, 'UTC')->getTimestamp()), 86400))
            ->sort()
            ->values();

        return [
            'inquiries' => $cohort->count(),
            'won' => ['count' => $won->count(), 'totals' => $this->totals($won)],
            'lost' => $lost,
            'win_rate' => $this->rate($won->count(), $won->count() + $lost),
            'open' => ['count' => $open->count(), 'totals' => $this->totals($open)],
            'median_days_to_win' => $this->median($days),
        ];
    }

    /**
     * One row per group, the most inquiries first and "Not set" last.
     *
     * @param  array<string, mixed>|null  $field
     * @return array<int, array<string, mixed>>
     */
    private function sources(Collection $cohort, ?array $field, ?array $formNames = null): array
    {
        $locale = app()->getLocale();
        $select = new SelectType;

        return $cohort
            ->groupBy(fn ($d) => $d->group_key === null || $d->group_key === '' ? '' : (string) $d->group_key)
            ->map(function (Collection $deals, string $key) use ($field, $select, $locale, $formNames) {
                $won = $deals->whereNotNull('won_at');
                $lost = $deals->whereNotNull('lost_at')->count();

                return [
                    'key' => $key === '' ? null : $key,
                    'label' => match (true) {
                        $key === '' => null,
                        $formNames !== null => $formNames[$key] ?? null,
                        $field !== null => $select->toText($key, $locale, $field),
                        default => null,
                    },
                    'inquiries' => $deals->count(),
                    'won' => $won->count(),
                    'lost' => $lost,
                    'win_rate' => $this->rate($won->count(), $won->count() + $lost),
                    'won_totals' => $this->totals($won),
                ];
            })
            ->sort(fn (array $a, array $b) => [$a['key'] === null, -$a['inquiries'], (string) $a['key']] <=> [$b['key'] === null, -$b['inquiries'], (string) $b['key']])
            ->values()
            ->all();
    }

    /**
     * Every form's name, deleted ones included: a lead keeps saying where it
     * came from after its form is gone.
     *
     * @return array<string, string>
     */
    private function formNames(): array
    {
        return LeadForm::withTrashed()->pluck('name', 'id')->map(fn ($name) => (string) $name)->all();
    }

    /**
     * Conversion by stage for one pipeline (§1.5): what each deal of the
     * period REACHED, read from its history, so a skipped stage counts as
     * passed; what sits in each open stage now; and where deals were lost.
     *
     * @return array<string, mixed>
     */
    private function funnel(FieldViewer $viewer, SalesFilters $filters, Collection $cohort): array
    {
        $stages = PipelineStage::query()
            ->where('pipeline_id', $filters->pipeline->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $position = [];
        $lostStages = [];
        foreach ($stages as $stage) {
            if ($stage->outcome === PipelineStage::LOST) {
                $lostStages[(string) $stage->id] = true;
            } else {
                $position[(string) $stage->id] = (int) $stage->position;
            }
        }

        $history = DB::table('deal_stage_history')
            ->whereIn('deal_id', $this->deals($viewer, $filters)
                ->where('deals.created_at', '>=', $filters->from)
                ->where('deals.created_at', '<', $filters->until)
                ->select('deals.id')
                ->toBase())
            ->orderBy('created_at')
            ->get(['deal_id', 'from_stage_id', 'to_stage_id'])
            ->groupBy('deal_id');

        // The furthest stage each deal entered, and the stage a lost deal
        // left for the last time it was lost.
        $furthest = [];
        $lostFrom = [];
        foreach ($cohort as $deal) {
            $id = (string) $deal->id;
            $max = $position[(string) $deal->stage_id] ?? null;

            foreach ($history->get($id, collect()) as $move) {
                $to = (string) $move->to_stage_id;
                if (isset($position[$to])) {
                    $max = max($max ?? PHP_INT_MIN, $position[$to]);
                }
                if (isset($lostStages[$to])) {
                    $lostFrom[$id] = $move->from_stage_id === null ? null : (string) $move->from_stage_id;
                }
            }

            $furthest[$id] = $max;
        }

        $now = $this->deals($viewer, $filters)
            ->whereNull('deals.won_at')
            ->whereNull('deals.lost_at')
            ->toBase()
            ->get(['deals.stage_id', 'deals.value', 'deals.currency'])
            ->groupBy('stage_id');

        $rows = [];
        $first = null;
        $previous = null;
        foreach ($stages as $stage) {
            if ($stage->outcome === PipelineStage::LOST || ! $stage->is_active) {
                continue;
            }

            $reached = count(array_filter($furthest, fn (?int $max) => $max !== null && $max >= (int) $stage->position));
            $first ??= $reached;
            $here = $stage->outcome === PipelineStage::OPEN ? $now->get((string) $stage->id, collect()) : null;

            $rows[] = [
                'id' => (string) $stage->id,
                'name' => $stage->name,
                'outcome' => $stage->outcome,
                'reached' => $reached,
                'from_previous' => $previous === null ? null : $this->rate($reached, $previous),
                'from_first' => $this->rate($reached, $first),
                'now' => $here?->count(),
                'now_totals' => $here === null ? null : $this->totals($here),
            ];
            $previous = $reached;
        }

        $lostDeals = $cohort->whereNotNull('lost_at');
        $names = $stages->mapWithKeys(fn (PipelineStage $s) => [(string) $s->id => $s->name]);

        return [
            'stages' => $rows,
            'lost' => [
                'count' => $lostDeals->count(),
                'by_stage' => $lostDeals
                    ->groupBy(fn ($d) => $lostFrom[(string) $d->id] ?? '')
                    ->map(fn (Collection $deals, string $stageId) => [
                        'stage_id' => $stageId === '' ? null : $stageId,
                        'name' => $stageId === '' ? null : ($names[$stageId] ?? null),
                        'count' => $deals->count(),
                    ])
                    ->sortByDesc('count')
                    ->values()
                    ->all(),
                'reasons' => $this->reasons($lostDeals),
            ],
        ];
    }

    /** @return array<int, array{reason: string, count: int}> the commonest, compared without case */
    private function reasons(Collection $lost): array
    {
        $counts = [];
        foreach ($lost as $deal) {
            $reason = trim((string) $deal->lost_reason);
            if ($reason === '') {
                continue;
            }
            $key = mb_strtolower($reason);
            $counts[$key] ??= ['reason' => $reason, 'count' => 0];
            $counts[$key]['count']++;
        }

        usort($counts, fn (array $a, array $b) => [$b['count'], $a['reason']] <=> [$a['count'], $b['reason']]);

        return array_slice($counts, 0, self::REASONS);
    }

    /** @return array<int, array<string, mixed>> one entry per local month of the period */
    private function months(SalesFilters $filters, Collection $cohort, Collection $won): array
    {
        $inquiries = $cohort->countBy(fn ($d) => $filters->monthOf($d->created_at));
        $wonByMonth = $won->groupBy(fn ($d) => $filters->monthOf($d->won_at));

        return array_map(fn (string $month) => [
            'month' => $month,
            'inquiries' => $inquiries[$month] ?? 0,
            'won' => $wonByMonth->get($month, collect())->count(),
            'won_totals' => $this->totals($wonByMonth->get($month, collect())),
        ], $filters->months());
    }

    /**
     * Confirmed and held dates per space, this month and the next eleven
     * (§1.8). Every booking, whoever's deal it is: a date taken is what the
     * availability check already tells everyone. No names, no values.
     *
     * @return array<string, mixed>
     */
    private function occupancy(): array
    {
        $start = $this->clock->now()->startOfMonth();
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $months[] = $start->addMonths($i)->format('Y-m');
        }
        $windowStart = $start->toDateString();
        $windowEnd = $start->addMonths(12)->toDateString();

        $spaces = Resource::query()
            ->where('kind', Resource::SPACE)
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('name')
            ->get(['id', 'name']);

        $cells = [];
        ResourceBooking::query()
            ->blocking()
            ->whereIn('resource_id', $spaces->pluck('id'))
            ->where('starts_at', '<', $windowEnd)
            ->where('ends_at', '>', $windowStart)
            ->get(['resource_id', 'starts_at', 'ends_at', 'state'])
            ->each(function (ResourceBooking $booking) use (&$cells, $windowStart, $windowEnd) {
                // Booking days are UTC midnights read as calendar dates; the
                // last day is the one before `ends_at`.
                $day = CarbonImmutable::parse($booking->starts_at->format('Y-m-d'));
                $last = CarbonImmutable::parse($booking->ends_at->copy()->subSecond()->format('Y-m-d'));
                $state = $booking->state === ResourceBooking::CONFIRMED ? 'confirmed' : 'held';

                for ($n = 0; $day <= $last && $n < self::MAX_BOOKING_DAYS; $n++, $day = $day->addDay()) {
                    $date = $day->toDateString();
                    if ($date < $windowStart || $date >= $windowEnd) {
                        continue;
                    }
                    $cells[(string) $booking->resource_id][$day->format('Y-m')][$state] =
                        ($cells[(string) $booking->resource_id][$day->format('Y-m')][$state] ?? 0) + 1;
                }
            });

        return [
            'months' => $months,
            'spaces' => $spaces->map(fn (Resource $space) => [
                'id' => (string) $space->id,
                'name' => $space->name,
                'cells' => array_map(fn (string $month) => [
                    'confirmed' => $cells[(string) $space->id][$month]['confirmed'] ?? 0,
                    'held' => $cells[(string) $space->id][$month]['held'] ?? 0,
                ], $months),
            ])->values()->all(),
        ];
    }

    /**
     * Values per currency, the tenant's own first; a deal without a currency
     * is in the tenant's. Summed in cents, so no float drift.
     *
     * @return array<int, array{currency: string, value: string}>
     */
    private function totals(Collection $deals): array
    {
        $cents = [];
        foreach ($deals as $deal) {
            if ($deal->value === null) {
                continue;
            }
            $currency = strtoupper(trim((string) $deal->currency)) ?: $this->currency;
            $cents[$currency] = ($cents[$currency] ?? 0) + (int) round(((float) $deal->value) * 100);
        }

        uksort($cents, fn (string $a, string $b) => [$a !== $this->currency, $a] <=> [$b !== $this->currency, $b]);

        $out = [];
        foreach ($cents as $currency => $sum) {
            $out[] = ['currency' => $currency, 'value' => number_format($sum / 100, 2, '.', '')];
        }

        return $out;
    }

    /** A share, or null when there is nothing to divide. */
    private function rate(int $part, int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole, 4) : null;
    }

    private function median(Collection $sorted): ?int
    {
        $n = $sorted->count();
        if ($n === 0) {
            return null;
        }

        return $n % 2 === 1
            ? (int) $sorted[intdiv($n, 2)]
            : (int) round(($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2);
    }
}
