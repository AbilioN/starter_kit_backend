<?php

namespace App\Application\DataTransfer;

use Carbon\CarbonImmutable;

/**
 * Turns one spreadsheet cell into a value a column will take.
 *
 * ## Why the person has to say how they write dates and numbers
 *
 * "03/04/2026" is the 3rd of April in Brazil and the 4th of March in the
 * United States, and "1.234" is a thousand in one and one-and-a-bit in the
 * other. No amount of cleverness tells them apart from the cell alone, and a
 * guess that is right for most rows is wrong silently for the rest. So the
 * order and the separator are options of the import, defaulted from the
 * tenant's language, shown on the mapping screen, and applied to every row
 * the same way.
 *
 * Typed cells skip all of that. An XLSX date arrives as an ISO string and a
 * number as a number (the reader keeps them typed), so only text that LOOKS
 * like a date or a number is parsed by the options.
 *
 * Every method answers null for a blank cell and throws InvalidCell for one
 * it cannot read. Nothing is coerced into something it did not say.
 */
final class CellParser
{
    public const DMY = 'dmy';
    public const MDY = 'mdy';
    public const YMD = 'ymd';

    public const COMMA = 'comma';
    public const DOT = 'dot';

    private const TRUE_WORDS = ['1', 'true', 'yes', 'y', 'sim', 's', 'si', 'sí', 'oui', 'o', 'x', 'verdadeiro', 'vrai', 'verdadero', 'on'];
    private const FALSE_WORDS = ['0', 'false', 'no', 'n', 'não', 'nao', 'non', 'falso', 'faux', 'off'];

    public function __construct(
        public readonly string $dateOrder = self::DMY,
        public readonly string $decimal = self::COMMA,
    ) {}

    /** The defaults a tenant speaking this language most likely uses. */
    public static function forLocale(string $locale): self
    {
        return str_starts_with(strtolower($locale), 'en')
            ? new self(self::MDY, self::DOT)
            : new self(self::DMY, self::COMMA);
    }

    public static function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    public function text(mixed $value): ?string
    {
        if (self::isBlank($value)) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_float($value)) {
            // A phone number typed into Excel comes back as 5511999999999.0;
            // "5.511999999999E+12" is not what anybody meant to import.
            return floor($value) === $value && abs($value) < 1e15
                ? sprintf('%.0f', $value)
                : rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }

        // Non-breaking spaces survive copy-paste from web pages and would make
        // "Maria" and "Maria " two different people.
        return trim(str_replace("\u{00A0}", ' ', (string) $value));
    }

    public function integer(mixed $value): ?int
    {
        if (self::isBlank($value)) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            if (floor($value) !== $value) {
                throw new InvalidCell('integer');
            }

            return (int) $value;
        }

        try {
            $normalised = $this->decimal($value);
        } catch (InvalidCell) {
            // Reported as what the column wanted, not as what was tried.
            throw new InvalidCell('integer');
        }

        if ($normalised === null || ! preg_match('/^-?\d+$/', $normalised)) {
            throw new InvalidCell('integer');
        }

        return (int) $normalised;
    }

    /** A plain decimal string with a dot and no grouping, e.g. "1234.5". */
    public function decimal(mixed $value): ?string
    {
        if (self::isBlank($value)) {
            return null;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }

        // Currency symbols and spaces are decoration; the separators are not.
        $text = preg_replace('/[\s\x{00A0}]|R\$|US\$|\$|€|£/u', '', (string) $value);

        [$point, $group] = $this->decimal === self::COMMA ? [',', '.'] : ['.', ','];

        if (! preg_match('/^-?[\d'.preg_quote($group, '/').']*('.preg_quote($point, '/').'\d+)?$/', $text) || $text === '' || $text === '-') {
            throw new InvalidCell('decimal');
        }

        $text = str_replace($group, '', $text);
        $text = str_replace($point, '.', $text);

        return str_starts_with($text, '.') ? '0'.$text : $text;
    }

    public function boolean(mixed $value): ?bool
    {
        if (self::isBlank($value)) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        $word = mb_strtolower($this->text($value) ?? '');

        if (in_array($word, self::TRUE_WORDS, true)) {
            return true;
        }

        if (in_array($word, self::FALSE_WORDS, true)) {
            return false;
        }

        throw new InvalidCell('boolean');
    }

    /** A calendar date as `Y-m-d`; a time part, if any, is ignored. */
    public function date(mixed $value): ?string
    {
        return $this->dateTime($value)?->moment->format('Y-m-d');
    }

    /**
     * A date with or without a time of day.
     *
     * Whether the cell carried a time is part of the answer, because "15/03"
     * and "15/03 00:00" mean different things to an agenda: the first is a
     * whole day, the second a meeting at midnight.
     */
    public function dateTime(mixed $value): ?ParsedMoment
    {
        if (self::isBlank($value)) {
            return null;
        }

        // A date cell whose format was lost (or set to "General") arrives as
        // Excel's serial number: days since 1899-12-30, the time of day as
        // the fraction.
        if ((is_int($value) || is_float($value)) && $value >= 1 && $value < 2958466) {
            $seconds = (int) round(($value - floor($value)) * 86400);
            $moment = CarbonImmutable::create(1899, 12, 30)->addDays((int) floor($value))->addSeconds($seconds);

            return new ParsedMoment($moment, $seconds > 0);
        }

        $text = $this->text($value);

        // ISO first, whatever the options say: that is what the reader turns
        // a typed XLSX date into, and nobody writes 2026-03-04 meaning April.
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T ](\d{1,2}):(\d{2})(?::(\d{2}))?)?/', $text, $m)) {
            return $this->moment((int) $m[1], (int) $m[2], (int) $m[3], $m[4] ?? null, $m[5] ?? null, $m[6] ?? null, null);
        }

        $pattern = '/^(\d{1,4})[\/.\-](\d{1,2})[\/.\-](\d{1,4})(?:[ T,]+(\d{1,2})[:h](\d{2})(?::(\d{2}))?\s*([ap]\.?m\.?)?)?$/i';

        if (! preg_match($pattern, $text, $m)) {
            throw new InvalidCell('date');
        }

        [$a, $b, $c] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        [$year, $month, $day] = match ($this->dateOrder) {
            self::MDY => [$c, $a, $b],
            self::YMD => [$a, $b, $c],
            default => [$c, $b, $a],
        };

        return $this->moment($year, $month, $day, $m[4] ?? null, $m[5] ?? null, $m[6] ?? null, $m[7] ?? null);
    }

    /** A time of day as `H:i`. */
    public function time(mixed $value): ?string
    {
        if (self::isBlank($value)) {
            return null;
        }

        // Excel keeps a time as the fraction of a day it is.
        if (is_float($value) || is_int($value)) {
            if ($value < 0 || $value >= 1) {
                throw new InvalidCell('time');
            }

            $minutes = (int) round($value * 24 * 60);

            return sprintf('%02d:%02d', intdiv($minutes, 60) % 24, $minutes % 60);
        }

        $text = $this->text($value);

        // An ISO date-time whose time is what was meant (a typed XLSX time
        // cell is read as one on 1899-12-30).
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ](\d{2}):(\d{2})/', $text, $m)) {
            return "{$m[1]}:{$m[2]}";
        }

        if (! preg_match('/^(\d{1,2})[:h](\d{2})(?::\d{2})?\s*([ap]\.?m\.?)?$/i', $text, $m)) {
            throw new InvalidCell('time');
        }

        $hour = $this->hour((int) $m[1], $m[3] ?? null);
        $minute = (int) $m[2];

        if ($hour > 23 || $minute > 59) {
            throw new InvalidCell('time');
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    private function moment(int $year, int $month, int $day, ?string $hour, ?string $minute, ?string $second, ?string $meridiem): ParsedMoment
    {
        if ($year < 100) {
            // Two-digit years: the same pivot spreadsheets use.
            $year += $year < 70 ? 2000 : 1900;
        }

        if (! checkdate($month, $day, $year) || $year < 1900 || $year > 2200) {
            throw new InvalidCell('date');
        }

        $hasTime = $hour !== null && $hour !== '';
        $h = $hasTime ? $this->hour((int) $hour, $meridiem) : 0;
        $i = $hasTime ? (int) $minute : 0;
        $s = $hasTime && $second !== null && $second !== '' ? (int) $second : 0;

        if ($h > 23 || $i > 59 || $s > 59) {
            throw new InvalidCell('date');
        }

        return new ParsedMoment(
            CarbonImmutable::create($year, $month, $day, $h, $i, $s),
            $hasTime,
        );
    }

    private function hour(int $hour, ?string $meridiem): int
    {
        if ($meridiem === null || $meridiem === '') {
            return $hour;
        }

        $pm = str_starts_with(strtolower($meridiem), 'p');

        if ($hour === 12) {
            return $pm ? 12 : 0;
        }

        return $pm ? $hour + 12 : $hour;
    }
}
