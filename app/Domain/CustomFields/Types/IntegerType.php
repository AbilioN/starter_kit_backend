<?php

namespace App\Domain\CustomFields\Types;

use App\Domain\CustomFields\ColumnSpec;
use App\Domain\CustomFields\FieldTypeInterface;

/**
 * A whole number — a quantity, a capacity, a count of anything.
 *
 * Four bytes in the row and cheap to index, so unlike `text` this one takes
 * the same column whether it is filterable or not; only the index differs.
 */
final class IntegerType implements FieldTypeInterface
{
    public function key(): string
    {
        return 'integer';
    }

    public function columnSpec(bool $isFilterable): ColumnSpec
    {
        return new ColumnSpec(type: 'int', indexable: $isFilterable);
    }

    public function canFilter(): bool
    {
        return true;
    }

    public function toMachineValue(mixed $stored): mixed
    {
        return $stored === null || $stored === '' ? null : (int) $stored;
    }

    public function toText(mixed $stored, string $locale, array $options = []): string
    {
        $value = $this->toMachineValue($stored);

        // Grouped for reading — 12.000 rather than 12000 — using the reader's
        // own separator, because a capacity is read by a person.
        return $value === null ? '' : number_format($value, 0, ...$this->separatorsFor($locale));
    }

    /** @return array{0: string, 1: string} decimal point, thousands separator */
    private function separatorsFor(string $locale): array
    {
        // pt, es and fr all group with a dot or space and decimalise with a
        // comma; en is the exception. Deliberately a small table rather than
        // intl, which is not a required extension here.
        return str_starts_with(strtolower($locale), 'en') ? ['.', ','] : [',', '.'];
    }

    public function validationRules(bool $isFilterable, array $field = []): array
    {
        // Signed INT, both ends. Out of range is MySQL error 1264 and a
        // silent clamp on a non-strict server — worse than a refusal, because
        // the tenant reads back a different number than they typed.
        return ['nullable', 'integer', 'min:-2147483648', 'max:2147483647'];
    }
}
