<?php

namespace App\Domain\CustomFields\Types;

use App\Domain\CustomFields\ColumnSpec;
use App\Domain\CustomFields\FieldTypeInterface;

/**
 * A number with a fractional part — money, an area, a weight.
 *
 * DECIMAL(14,4), not a float. Four decimal places carry a unit price and a tax
 * rate without the rounding a float introduces, and 14 digits reach into the
 * billions.
 *
 * **`toMachineValue()` returns a STRING, and that is the point of the type.**
 * MySQL hands back DECIMAL as a string precisely so nothing rounds it; casting
 * to float here would throw away the precision the column exists for, and the
 * export path — which reads the machine value — would ship a number that no
 * longer matches the invoice. The formatted, localised form lives in
 * `toText()`, which is what a person reads.
 */
final class DecimalType implements FieldTypeInterface
{
    private const PRECISION = 14;

    private const SCALE = 4;

    public function key(): string
    {
        return 'decimal';
    }

    public function columnSpec(bool $isFilterable): ColumnSpec
    {
        return new ColumnSpec(
            type: 'decimal',
            precision: self::PRECISION,
            scale: self::SCALE,
            indexable: $isFilterable,
        );
    }

    public function canFilter(): bool
    {
        return true;
    }

    public function toMachineValue(mixed $stored): mixed
    {
        return $stored === null || $stored === '' ? null : (string) $stored;
    }

    public function toText(mixed $stored, string $locale, array $options = []): string
    {
        if ($stored === null || $stored === '') {
            return '';
        }

        [$point, $thousands] = str_starts_with(strtolower($locale), 'en') ? ['.', ','] : [',', '.'];

        // Trailing zeros trimmed: 12,5000 reads as noise, 12,5 reads as a
        // number. The stored value keeps all four places regardless.
        $text = number_format((float) $stored, self::SCALE, $point, $thousands);
        $text = rtrim(rtrim($text, '0'), $point);

        return $text === '' || $text === '-' ? '0' : $text;
    }

    public function validationRules(bool $isFilterable, array $field = []): array
    {
        // Read off the spec rather than the constants, so a change to the
        // column cannot leave the rule behind: DECIMAL(p,s) allows p-s digits
        // before the point and s after. `decimal:0,s` bounds the fractional
        // half — MySQL ROUNDS a fifth decimal away in silence, and silent
        // rounding is the one thing a money column must not do.
        $spec = $this->columnSpec($isFilterable);
        $scale = $spec->scale ?? self::SCALE;
        $whole = ($spec->precision ?? self::PRECISION) - $scale;
        $limit = bcsub(bcpow('10', (string) $whole), bcdiv('1', bcpow('10', (string) $scale), $scale), $scale);

        return ['nullable', 'numeric', 'decimal:0,'.$scale, 'between:-'.$limit.','.$limit];
    }
}
