<?php

namespace App\Application\UseCases\Crm;

use App\Application\Crm\CrmRows;
use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\FilterByCustomFieldsUseCase;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Contact;
use Illuminate\Database\Eloquent\Builder;

/**
 * The contact list: one page of rows, masked per reader.
 *
 * The agenda's rule for filters. A filter that reads CONTENT — the search
 * box, a tenant-defined field — matches only rows the reader may read;
 * otherwise "Smith" returning a masked row and "Jones" not would say who it
 * is without ever showing it. Structural filters (assignee, source) read
 * nothing a masked row does not already show, so they leave masked rows in
 * the list and the counts honest.
 */
class ListContactsUseCase
{
    public const SORTABLE = ['name', 'created_at', 'updated_at'];

    public function __construct(
        private ProjectCustomFieldsUseCase $customFields,
        private FilterByCustomFieldsUseCase $customFieldFilter,
        private CrmRows $rows,
    ) {}

    /**
     * @param  array{assigned?: ?string, source?: ?string, is_client?: ?bool, custom?: array<int, mixed>}  $filters
     *         `assigned` is `me`, `none` or an admin id; `custom` is already parsed.
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, int|null>}
     */
    public function execute(FieldViewer $viewer, array $filters, ListQuery $list, int $page, int $perPage): array
    {
        $query = $this->query($viewer, $filters, $list);

        $column = in_array($list->sort, self::SORTABLE, true) ? $list->sort : 'created_at';

        $paginator = $query
            ->withCount(['deals as open_deals_count' => fn (Builder $q) => $q->whereNull('won_at')->whereNull('lost_at')])
            ->withMax('activities as last_activity_at', 'occurred_at')
            ->tap(fn (Builder $q) => $this->customFields->orderReadable('contacts', $q, $viewer, $column, $list->direction === ListQuery::ASC ? 'asc' : 'desc'))
            ->orderBy('contacts.id')
            ->paginate($perPage, ['contacts.*'], 'page', $page);

        $records = $paginator->getCollection();
        $names = $this->rows->assigneeNames($records);

        return [
            'data' => $records->map(fn (Contact $c) => $this->rows->contact($c, $viewer, $names))->values()->all(),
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

    /** The filtered query, shared with the export. */
    public function query(FieldViewer $viewer, array $filters, ListQuery $list): Builder
    {
        $pattern = $list->containsPattern();
        $custom = (array) ($filters['custom'] ?? []);

        $query = Contact::query()
            ->when($filters['assigned'] ?? null, function (Builder $q, string $assigned) use ($viewer) {
                match ($assigned) {
                    'me' => $q->where('contacts.assigned_admin_id', $viewer->adminId),
                    'none' => $q->whereNull('contacts.assigned_admin_id'),
                    default => $q->where('contacts.assigned_admin_id', $assigned),
                };
            })
            ->when($filters['source'] ?? null, fn (Builder $q, string $source) => $q->where('contacts.source', $source))
            ->when(array_key_exists('is_client', $filters) && $filters['is_client'] !== null,
                fn (Builder $q) => $filters['is_client'] ? $q->whereNotNull('contacts.user_id') : $q->whereNull('contacts.user_id'))
            ->when($pattern, function (Builder $q, string $pattern) use ($list) {
                $digits = preg_replace('/\D+/', '', (string) $list->search);

                $q->where(function (Builder $w) use ($pattern, $digits) {
                    $w->whereRaw(ListQuery::likeClause('contacts.name'), [$pattern])
                        ->orWhereRaw(ListQuery::likeClause('contacts.email'), [$pattern])
                        ->orWhereRaw(ListQuery::likeClause('contacts.organization'), [$pattern]);

                    // Phones are stored as digits, so "912 345 678" is
                    // searched as 912345678 — and only when there are enough
                    // digits for the match to mean something.
                    if (strlen((string) $digits) >= 3) {
                        $w->orWhere('contacts.phone', 'like', '%'.$digits.'%');
                    }
                });
            })
            ->tap(fn (Builder $q) => $this->customFieldFilter->apply($q, $custom));

        if ($pattern !== null || $custom !== []) {
            $this->customFields->scopeReadable('contacts', $query, $viewer);
        }

        return $query;
    }
}
