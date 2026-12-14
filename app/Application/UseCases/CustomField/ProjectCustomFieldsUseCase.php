<?php

namespace App\Application\UseCases\CustomField;

use App\Application\CustomFields\FieldViewer;
use App\Application\DTOs\CustomField\FieldDescriptorDto;
use App\Application\DTOs\CustomField\FieldValueDto;
use App\Domain\CustomFields\CustomFieldHostRegistry;
use App\Domain\CustomFields\FieldTypeRegistry;
use App\Domain\CustomFields\RowScopedHostInterface;
use App\Infrastructure\CustomFields\CatalogueLoader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The ONLY thing that turns stored custom values into something a client sees.
 *
 * Every other path is closed by construction: HasTenantFields hides every
 * `cf_*` attribute from serialisation, derived by regex from the attribute
 * keys rather than from the catalogue, so it holds even when the catalogue is
 * missing, inside Horizon, and on a tenant whose migrations have not run.
 *
 * The viewer is a REQUIRED argument on both methods. That is the enforcement
 * design: a caller who forgets to think about who is asking does not compile,
 * rather than quietly returning everything. The study's third pitfall — "the
 * permission that was only a hidden input" — is a permission enforced in the
 * renderer, and this is the class that keeps the renderer from being where
 * the decision lives.
 *
 * ## Two methods, and why the split matters
 *
 * `context()` answers "what fields exist for this reader" and is sent ONCE per
 * response. `values()` answers "what does this record hold" and is sent per
 * row. A week view carries around a hundred appointments; merging the two
 * would repeat every label, icon and colour pair a hundred times.
 *
 * The context is also what lets a form draw an empty record: the controls
 * exist because the descriptors do.
 *
 * ## Rows, not only columns (CRM roadmap 2.1)
 *
 * `docs/19` named this class as the one place a future row scope had to be
 * applied, so that it could not become the bypass. It now is: `readable()`,
 * `mask()` and `scopeReadable()` answer for any host implementing
 * RowScopedHostInterface, and `values()` returns nothing for a row its viewer
 * may not read — so a caller that forgets to mask still cannot leak a
 * tenant-defined value.
 */
class ProjectCustomFieldsUseCase
{
    /**
     * Every slotted field, rather than one named slot.
     *
     * The agenda used to hardcode `card.badges` in two places, so the second
     * slot each host declares — `card.subtitle` on appointments,
     * `row.secondary` on users — was offered in the configuration dialog and
     * drawn by nothing. Picking it looked exactly like a save that failed.
     */
    public const ANY_SLOT = '*';

    public function __construct(
        private CatalogueLoader $catalogues,
        private FieldTypeRegistry $types,
        private CustomFieldHostRegistry $hosts,
    ) {}

    /**
     * The fields this reader may see, already resolved for their language.
     *
     * @param  string|null  $slot  when given, only fields placed in that slot
     * @return array<int, array<string, mixed>>
     */
    public function context(string $hostKey, FieldViewer $viewer, ?string $slot = null): array
    {
        $sections = $this->hosts->get($hostKey)?->sections() ?? [];

        return array_map(
            fn (array $field) => $this->describe($field, $viewer, $sections)->toArray(),
            $this->visibleFields($hostKey, $viewer, $slot),
        );
    }

    /**
     * One record's values, compact, joined to the context by `field`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function values(string $hostKey, Model $record, FieldViewer $viewer, ?string $slot = null): array
    {
        // A colleague's row carries none of its tenant-defined values. Checked
        // here as well as in mask(), so that the one method every projection
        // already calls is safe on its own.
        if (! $this->readable($hostKey, $record, $viewer)) {
            return [];
        }

        // Read off the raw attributes rather than through an accessor, because
        // getHidden() deliberately hides them from every normal path —
        // including toArray(), which is what makes the leak impossible
        // everywhere else.
        $stored = method_exists($record, 'tenantFieldValues') ? $record->tenantFieldValues() : [];
        $locale = app()->getLocale();

        $values = [];

        foreach ($this->visibleFields($hostKey, $viewer, $slot) as $field) {
            $raw = $stored[$field['column']] ?? null;
            $type = $this->types->require($field['type']);

            $values[] = (new FieldValueDto(
                field: $field['num'],
                key: $field['column'],
                value: $type->toMachineValue($raw),
                text: $type->toText($raw, $locale, $field),
            ))->toArray();
        }

        return $values;
    }

    /**
     * Whether this viewer may read this record at all.
     *
     * True for any host without a row scope, and for a viewer holding the
     * host's read-all permission; otherwise the host's own ownership rule.
     * A viewer with no admin behind it and no bypass owns nothing.
     */
    public function readable(string $hostKey, Model $record, FieldViewer $viewer): bool
    {
        $host = $this->hosts->get($hostKey);

        if (! $host instanceof RowScopedHostInterface || $viewer->readsEveryRow($hostKey)) {
            return true;
        }

        return $viewer->adminId !== null && $host->ownsRow($record, $viewer->adminId);
    }

    /**
     * One projected row, with what this viewer may not read replaced.
     *
     * Keys the host lists in `keysVisibleWhenMasked()` survive; every other
     * key becomes null, or `[]` where it held a list or a map — so a client
     * iterating a card's menu or its values iterates nothing rather than
     * crashing on a null. Every row gains `masked`, true or false, so the
     * client draws the dots because the server said so rather than by
     * guessing from a missing title.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function mask(string $hostKey, Model $record, FieldViewer $viewer, array $row): array
    {
        if ($this->readable($hostKey, $record, $viewer)) {
            return $row + ['masked' => false];
        }

        /** @var RowScopedHostInterface $host — readable() is true for any other */
        $host = $this->hosts->get($hostKey);
        $keep = array_flip($host->keysVisibleWhenMasked());

        foreach ($row as $key => $value) {
            if (! isset($keep[$key])) {
                $row[$key] = is_array($value) ? [] : null;
            }
        }

        $row['masked'] = true;

        return $row;
    }

    /**
     * Restricts a query to the rows this viewer may read.
     *
     * NOT for drawing a list — a masked row stays in the list, which is the
     * whole design. This is for CONTENT filters: a free-text search or a
     * tenant-field filter that narrowed a colleague's rows would tell the
     * searcher what those rows contain ("Smith" matches one; "Jones" none)
     * without ever putting it in a response — the same oracle
     * FilterByCustomFieldsUseCase refuses for a hidden field. So when the
     * filter reads content, the rows it may match are the readable ones.
     */
    public function scopeReadable(string $hostKey, Builder $query, FieldViewer $viewer): void
    {
        $host = $this->hosts->get($hostKey);

        if (! $host instanceof RowScopedHostInterface || $viewer->readsEveryRow($hostKey)) {
            return;
        }

        if ($viewer->adminId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $host->scopeOwnedRows($query, $viewer->adminId);
    }

    /**
     * Orders `$query` by `$column`, without letting the order read what a
     * masked row hides.
     *
     * A sort is a content filter's quieter twin. Sorting deals by value puts
     * a colleague's masked deal between your 400 and your 900, and its value
     * is then known to within that range — never sent, merely implied. So
     * when the column is not one a masked row keeps
     * (`keysVisibleWhenMasked()`), the readable rows come first, sorted by it,
     * and the masked ones after, in an order the column does not touch (the
     * caller's tie-breaker). A column a masked row shows anyway (a date, a
     * stage) sorts every row, as does a viewer who reads every row.
     *
     * The readable rows are named by the host's own SQL scope, run as a
     * subquery, so the rule still lives in one place.
     */
    public function orderReadable(string $hostKey, Builder $query, FieldViewer $viewer, string $column, string $direction): void
    {
        $host = $this->hosts->get($hostKey);
        $table = $query->getModel()->getTable();
        $direction = strtolower($direction) === 'asc' ? 'asc' : 'desc';

        if (! $host instanceof RowScopedHostInterface
            || $viewer->readsEveryRow($hostKey)
            || in_array($column, $host->keysVisibleWhenMasked(), true)) {
            $query->orderBy("{$table}.{$column}", $direction);

            return;
        }

        if ($viewer->adminId === null) {
            // Nothing is readable: nothing may be ordered by the column.
            return;
        }

        $owned = $query->getModel()->newQuery()->select("{$table}.{$query->getModel()->getKeyName()}");
        $host->scopeOwnedRows($owned, $viewer->adminId);
        $readable = "{$table}.{$query->getModel()->getKeyName()} IN ({$owned->toSql()})";
        $bindings = $owned->getBindings();

        $query
            ->orderByRaw("CASE WHEN {$readable} THEN 0 ELSE 1 END", $bindings)
            ->orderByRaw("CASE WHEN {$readable} THEN {$table}.{$column} END {$direction}", $bindings);
    }

    /**
     * The fields of one type this viewer may see, as catalogue rows.
     *
     * For a reader that groups records by a field (the sales dashboard,
     * root docs/34 §1.3): the column it names in SQL comes from these rows,
     * never from the request, and a field hidden from the viewer is not
     * offered at all.
     *
     * @return array<int, array<string, mixed>>
     */
    public function visibleFieldsOfType(string $hostKey, FieldViewer $viewer, string $type): array
    {
        return array_values(array_filter(
            $this->visibleFields($hostKey, $viewer),
            fn (array $field) => ($field['type'] ?? null) === $type,
        ));
    }

    /**
     * The fields this viewer may see AND may filter on.
     *
     * Both halves are needed. `is_filterable` is the tenant asking for an
     * index; `canFilter()` is the type saying one is possible at all — a
     * `textarea` is `MEDIUMTEXT` and MySQL answers error 1170 to an index on
     * it, so a query against one would scan a table the tenant was told was
     * indexed.
     *
     * @return array<int, array<string, mixed>>
     */
    public function visibleFilterableFields(string $hostKey, FieldViewer $viewer): array
    {
        return array_values(array_filter(
            $this->visibleFields($hostKey, $viewer),
            fn (array $field) => ($field['is_filterable'] ?? false)
                && ($this->types->get($field['type'])?->canFilter() ?? false),
        ));
    }

    /**
     * The columns this viewer may WRITE.
     *
     * Hidden and readonly both drop out, so a submitted value for either is
     * discarded rather than stored. The caller reports what it dropped — a
     * stale form must not be unsubmittable, and a silent drop is the "looked
     * like it worked" class this feature refuses everywhere else.
     *
     * @return array<int, string>
     */
    public function writableColumns(string $hostKey, FieldViewer $viewer): array
    {
        return array_column($this->writableFields($hostKey, $viewer), 'column');
    }

    /**
     * The same set, as whole rows.
     *
     * The validator needs more than the names: the type, whether the column is
     * the indexed VARCHAR or the off-page TEXT, the tenant's option list, the
     * pattern, and the label to say which field is wrong in the reader's own
     * language. `writableColumns()` is this narrowed, so the two answers can
     * never disagree about who may write what.
     *
     * @return array<int, array<string, mixed>>
     */
    public function writableFields(string $hostKey, FieldViewer $viewer): array
    {
        $fields = [];

        foreach ($this->visibleFields($hostKey, $viewer) as $field) {
            if (! $viewer->bypass && $viewer->matches($field['readonly_role_ids'])) {
                continue;
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * Fields this reader may see at all.
     *
     * A hidden field is OMITTED, not nulled. A null still says the field
     * exists, which is information a hidden field is not supposed to leak —
     * and it is what would make a filter on one an oracle.
     *
     * @return array<int, array<string, mixed>>
     */
    private function visibleFields(string $hostKey, FieldViewer $viewer, ?string $slot = null): array
    {
        $fields = $this->catalogues->load()->fields($hostKey, app()->getLocale());

        return array_values(array_filter($fields, function (array $field) use ($viewer, $slot) {
            if ($slot === self::ANY_SLOT) {
                // Every field the tenant placed somewhere, whichever slot.
                // A field with no slot is form-only and must never ride on a
                // list payload — ten display-only MEDIUMTEXT fields per row
                // per week view is what an unqualified read would haul.
                if (($field['slot'] ?? null) === null) {
                    return false;
                }
            } elseif ($slot !== null && ($field['slot'] ?? null) !== $slot) {
                return false;
            }

            return $viewer->bypass || ! $viewer->matches($field['hidden_role_ids']);
        }));
    }

    /** @param array<string, string> $sections */
    private function describe(array $field, FieldViewer $viewer, array $sections = []): FieldDescriptorDto
    {
        return new FieldDescriptorDto(
            field: $field['num'],
            key: $field['column'],
            type: $field['type'],
            label: $field['label'],
            helpText: $field['help_text'],
            icon: $field['icon'],
            colour: $field['colour'],
            colourDark: $field['colour_dark'],
            size: $field['size'],
            slot: $field['slot'],
            section: $field['section'],
            sectionLabel: $field['section'] === null ? null : ($sections[$field['section']] ?? null),
            position: $field['position'],
            // Required for everyone, OR required for one of this reader's
            // roles. Deny-wins applies to obligations the same way it applies
            // to denials: they are the same operator on a differently-signed
            // list.
            required: $field['is_required'] || (! $viewer->bypass && $viewer->matches($field['required_role_ids'])),
            editable: $viewer->bypass || ! $viewer->matches($field['readonly_role_ids']),
            items: $field['items'],
            // Both halves, exactly as the filter endpoint checks them: the
            // tenant asked for an index AND the type can carry one.
            filterable: (bool) ($field['is_filterable'] ?? false)
                && ($this->types->get($field['type'])?->canFilter() ?? false),
        );
    }
}
