<?php

namespace App\Domain\CustomFields\Types;

use App\Domain\CustomFields\ColumnSpec;
use App\Domain\CustomFields\FieldTypeInterface;

/**
 * One choice from a list the tenant wrote.
 *
 * VARCHAR(64) holding the option's **key**, never an auto-increment id. A
 * stored integer would mean the options list could never be reordered or an
 * option removed without silently changing what existing rows say — and the
 * list is a tenant-editable JSON column, so reordering is a thing people do.
 * A key survives it.
 *
 * 64 characters, not 190: a key is a handle, and the readable form lives in
 * the options list beside it, per locale.
 *
 * **The options come from the tenant's own `items`, never from a table name.**
 * `docs/06-tenant-defined-fields.md` §1 refuses `items: {"source": "table"}` outright — a tenant-typed SQL
 * identifier reaching the query builder is the read-side twin of naming the
 * table the reconciler will ALTER.
 */
final class SelectType implements FieldTypeInterface
{
    private const KEY_LENGTH = 64;

    public function key(): string
    {
        return 'select';
    }

    public function columnSpec(bool $isFilterable): ColumnSpec
    {
        // Always VARCHAR: a choice is short by construction, so there is no
        // TEXT variant to fall back to when it is not filterable — only the
        // index differs.
        return new ColumnSpec(type: 'varchar', length: self::KEY_LENGTH, indexable: $isFilterable);
    }

    public function canFilter(): bool
    {
        return true;
    }

    public function toMachineValue(mixed $stored): mixed
    {
        return $stored === null || $stored === '' ? null : (string) $stored;
    }

    /**
     * @param  array<string, mixed>  $options  the definition ROW, per the
     *         interface — the option list is under its `items` key.
     *
     * This docblock used to say "the definition's `items`" while
     * ProjectCustomFieldsUseCase passed the whole row, as
     * FieldTypeInterface::toText specifies. The loop then iterated the row's
     * own keys (`num`, `column`, `labels`, …), matched nothing, and fell
     * through to the "this option was deleted" arm — so EVERY select value
     * rendered as its raw stored key, on the agenda card, in the assistant's
     * answers and in any future export. Two docblocks disagreeing about one
     * argument is why nobody saw it.
     */
    public function toText(mixed $stored, string $locale, array $options = []): string
    {
        $key = $this->toMachineValue($stored);

        if ($key === null) {
            return '';
        }

        // Accepts the row (what the projector sends), an `items` payload, or a
        // bare option list — the last two because a caller holding only the
        // options should not have to fabricate a row around them.
        $items = $options['items'] ?? $options;

        foreach (($items['options'] ?? $items) as $option) {
            if (! is_array($option) || ($option['key'] ?? null) !== $key) {
                continue;
            }

            $labels = $option['labels'] ?? [];

            // The reader's language, then anything authored. Showing a label in
            // the wrong language beats showing a raw key, which means nothing
            // to anyone.
            return (string) ($labels[$locale] ?? reset($labels) ?: $key);
        }

        // A key whose option was deleted. The key is shown rather than a blank,
        // because a row quietly losing its value is worse than one showing a
        // handle somebody can look up.
        return $key;
    }

    public function validationRules(bool $isFilterable, array $field = []): array
    {
        // Off the spec, so the rule follows the column rather than tracking it.
        $rules = ['nullable', 'string', 'max:'.$this->columnSpec($isFilterable)->length];

        // Bounded by the tenant's own option list when there is one. An empty
        // list is deliberately NOT an empty allow-list: a field whose options
        // have not been authored yet would then reject every value including
        // the one already stored, so it falls back to the length rule and the
        // dropdown simply has nothing to offer.
        $keys = array_values(array_filter(array_map(
            fn ($option) => is_array($option) ? ($option['key'] ?? null) : null,
            ($field['items']['options'] ?? []),
        )));

        if ($keys !== []) {
            $rules[] = 'in:'.implode(',', $keys);
        }

        return $rules;
    }
}
