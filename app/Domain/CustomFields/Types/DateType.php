<?php

namespace App\Domain\CustomFields\Types;

use App\Domain\CustomFields\ColumnSpec;
use App\Domain\CustomFields\FieldTypeInterface;

/**
 * A calendar day — a due date, a birthday, an expiry.
 *
 * DATE and not DATETIME: a due date has no time of day, and storing one
 * invents a precision the tenant did not enter and a timezone question nobody
 * asked. Three bytes, and it sorts and ranges natively, which is what makes it
 * worth a real type rather than a text field holding "12/09/2026".
 *
 * The stored form is always ISO (`Y-m-d`) — that is what MySQL holds and what
 * an export or a filter needs. The reader's own order is applied in `toText()`
 * only, because a Portuguese admin reading `2026-09-12` is being shown a
 * database, not a date.
 */
final class DateType implements FieldTypeInterface
{
    public function key(): string
    {
        return 'date';
    }

    public function columnSpec(bool $isFilterable): ColumnSpec
    {
        return new ColumnSpec(type: 'date', indexable: $isFilterable);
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

        // MySQL answers 'Y-m-d'; a driver or a cast may hand back a
        // DateTimeInterface. Normalise both to the ISO string, so every
        // consumer sees one shape.
        if ($stored instanceof \DateTimeInterface) {
            return $stored->format('Y-m-d');
        }

        return substr((string) $stored, 0, 10);
    }

    public function toText(mixed $stored, string $locale, array $options = []): string
    {
        $iso = $this->toMachineValue($stored);

        if ($iso === null) {
            return '';
        }

        $parts = explode('-', $iso);

        if (count($parts) !== 3) {
            // Not a date this type wrote. Better to show what is stored than
            // to invent a formatting of something unrecognised.
            return $iso;
        }

        [$y, $m, $d] = $parts;

        // en is month-first; pt, es and fr are all day-first. A small table
        // rather than intl, which is not a required extension here.
        return str_starts_with(strtolower($locale), 'en')
            ? "{$m}/{$d}/{$y}"
            : "{$d}/{$m}/{$y}";
    }

    public function validationRules(bool $isFilterable, array $field = []): array
    {
        // `date_format` rather than `date`, which accepts "tomorrow" and
        // "next tuesday" — strings the control never produces and the column
        // cannot hold.
        return ['nullable', 'date_format:Y-m-d'];
    }
}
