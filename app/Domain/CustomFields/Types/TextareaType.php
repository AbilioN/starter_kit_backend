<?php

namespace App\Domain\CustomFields\Types;

use App\Domain\CustomFields\ColumnSpec;
use App\Domain\CustomFields\FieldTypeInterface;

/**
 * Several lines of prose — notes, an address, a description.
 *
 * MEDIUMTEXT and **never filterable**, which is the one interesting decision
 * here. MySQL refuses an index on a MEDIUMTEXT without a prefix length (error
 * 1170) and SQLite has no equivalent, so a planner that offered filtering on
 * this would stay green on the fast gate and fail in production — the
 * SQLite-vs-MySQL trap this codebase has been bitten by before. Refusing at the
 * type level means the planner never gets the chance.
 *
 * It also costs the row only 12 bytes because TEXT-family columns live
 * off-page, which is what makes a dozen note fields affordable where a dozen
 * VARCHAR(190)s would not be.
 */
final class TextareaType implements FieldTypeInterface
{
    public function key(): string
    {
        return 'textarea';
    }

    public function columnSpec(bool $isFilterable): ColumnSpec
    {
        // $isFilterable is ignored on purpose — canFilter() below refuses it,
        // and honouring it here would be the one place the refusal leaks.
        return new ColumnSpec(type: 'mediumtext', indexable: false);
    }

    public function canFilter(): bool
    {
        return false;
    }

    public function toMachineValue(mixed $stored): mixed
    {
        return $stored === null ? null : (string) $stored;
    }

    public function toText(mixed $stored, string $locale, array $options = []): string
    {
        return $stored === null ? '' : trim((string) $stored);
    }

    public function validationRules(bool $isFilterable, array $field = []): array
    {
        // MEDIUMTEXT is 16,777,215 BYTES; utf8mb4 spends up to four per
        // character. Nobody reaches this in a form — it is here so the rule
        // exists rather than being assumed unnecessary.
        return ['nullable', 'string', 'max:'.intdiv(16777215, 4)];
    }
}
