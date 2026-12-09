<?php

namespace App\Application\UseCases\Crm;

use App\Application\Crm\CrmRows;
use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\FilterByCustomFieldsUseCase;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Deal;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deals as a list, and the filtered query the board is built from.
 *
 * The same filter rule as the contact list: content filters (search, custom
 * fields) match only readable rows; structural ones (pipeline, stage,
 * outcome, assignee, contact) leave masked rows in place.
 */
class ListDealsUseCase
{
    public const SORTABLE = ['created_at', 'updated_at', 'title', 'value', 'stage_changed_at'];

    public function __construct(
        private ProjectCustomFieldsUseCase $customFields,
        private FilterByCustomFieldsUseCase $customFieldFilter,
        private CrmRows $rows,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, int|null>}
     */
    public function execute(FieldViewer $viewer, array $filters, ListQuery $list, int $page, int $perPage): array
    {
        $column = in_array($list->sort, self::SORTABLE, true) ? $list->sort : 'created_at';

        $paginator = $this->query($viewer, $filters, $list)
            ->with(['stage', 'contact'])
            ->tap(fn (Builder $q) => $this->customFields->orderReadable('deals', $q, $viewer, $column, $list->direction === ListQuery::ASC ? 'asc' : 'desc'))
            ->orderBy('deals.id')
            ->paginate($perPage, ['deals.*'], 'page', $page);

        $records = $paginator->getCollection();
        $names = $this->rows->assigneeNames($records);

        return [
            'data' => $records->map(fn (Deal $d) => $this->rows->deal($d, $viewer, $names))->values()->all(),
            'pagination' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ];
    }

    /**
     * @param  array{pipeline_id?: ?string, stage_id?: ?string, contact_id?: ?string, outcome?: ?string, assigned?: ?string, custom?: array<int, mixed>}  $filters
     */
    public function query(FieldViewer $viewer, array $filters, ListQuery $list): Builder
    {
        $pattern = $list->containsPattern();
        $custom = (array) ($filters['custom'] ?? []);

        $query = Deal::query()
            ->when($filters['pipeline_id'] ?? null, fn (Builder $q, string $id) => $q->where('deals.pipeline_id', $id))
            ->when($filters['stage_id'] ?? null, fn (Builder $q, string $id) => $q->where('deals.stage_id', $id))
            ->when($filters['contact_id'] ?? null, fn (Builder $q, string $id) => $q->where('deals.contact_id', $id))
            ->when($filters['outcome'] ?? null, function (Builder $q, string $outcome) {
                match ($outcome) {
                    'won' => $q->whereNotNull('deals.won_at'),
                    'lost' => $q->whereNotNull('deals.lost_at'),
                    default => $q->whereNull('deals.won_at')->whereNull('deals.lost_at'),
                };
            })
            ->when($filters['assigned'] ?? null, function (Builder $q, string $assigned) use ($viewer) {
                match ($assigned) {
                    'me' => $q->where('deals.assigned_admin_id', $viewer->adminId),
                    'none' => $q->whereNull('deals.assigned_admin_id'),
                    default => $q->where('deals.assigned_admin_id', $assigned),
                };
            })
            ->when($pattern, fn (Builder $q, string $pattern) => $q->where(fn (Builder $w) => $w
                ->whereRaw(ListQuery::likeClause('deals.title'), [$pattern])
                ->orWhereHas('contact', fn (Builder $c) => $c->whereRaw(ListQuery::likeClause('contacts.name'), [$pattern]))))
            ->tap(fn (Builder $q) => $this->customFieldFilter->apply($q, $custom));

        if ($pattern !== null || $custom !== []) {
            $this->customFields->scopeReadable('deals', $query, $viewer);
        }

        return $query;
    }
}
