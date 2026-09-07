<?php

namespace App\Domain\CustomFields\Types;

use App\Domain\CustomFields\ColumnSpec;
use App\Domain\CustomFields\FieldTypeInterface;

/**
 * A yes or a no — signed, paid, requires a permit.
 *
 * TINYINT(1), one byte, indexable. Worth noting what it is NOT: a checkbox is
 * not a three-state field. A NULL here means "nobody has answered", which is
 * different from "no", and both the machine value and the text keep that
 * difference rather than collapsing it — a required checkbox that reads unset
 * as `false` would report every unfilled record as a deliberate negative.
 */
final class CheckboxType implements FieldTypeInterface
{
    public function key(): string
    {
        return 'checkbox';
    }

    public function columnSpec(bool $isFilterable): ColumnSpec
    {
        return new ColumnSpec(type: 'tinyint', indexable: $isFilterable);
    }

    public function canFilter(): bool
    {
        return true;
    }

    public function toMachineValue(mixed $stored): mixed
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        return (bool) (int) $stored;
    }

    public function toText(mixed $stored, string $locale, array $options = []): string
    {
        $value = $this->toMachineValue($stored);

        if ($value === null) {
            return '';
        }

        // Translated with the locale passed in rather than the app's ambient
        // one: a template rendered by a queue worker for a French recipient
        // must not pick up whatever locale the last job left behind.
        return trans('custom-fields.'.($value ? 'yes' : 'no'), [], $locale);
    }

    public function validationRules(bool $isFilterable, array $field = []): array
    {
        // `boolean` accepts true/false/1/0/"1"/"0" and nothing else. Null
        // stays a third state — "never answered" is not "no", which is the
        // whole reason this type does not default to false.
        return ['nullable', 'boolean'];
    }
}
