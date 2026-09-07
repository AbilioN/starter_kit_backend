<?php

namespace App\Application\UseCases\CustomField;

use App\Application\CustomFields\FieldViewer;
use App\Application\DTOs\CustomField\FieldDescriptorDto;
use App\Application\DTOs\CustomField\FieldValueDto;
use App\Domain\CustomFields\CustomFieldHostRegistry;
use App\Domain\CustomFields\FieldTypeRegistry;
use App\Infrastructure\CustomFields\CatalogueLoader;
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
