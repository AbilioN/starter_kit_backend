<?php

namespace App\Application\Proposals;

use Carbon\CarbonInterface;

/**
 * Money and dates the way a proposal's reader writes them (root docs/32
 * §3): in the proposal's language and currency. A small table rather than
 * intl, which is not a required extension here.
 */
final class ProposalFormat
{
    private const SYMBOLS = ['EUR' => '€', 'USD' => '$', 'GBP' => '£', 'BRL' => 'R$', 'CHF' => 'CHF', 'AOA' => 'Kz', 'MZN' => 'MT', 'CVE' => 'CVE'];

    /** 1234.5, EUR, pt → "1 234,50 €"; en → "€1,234.50". */
    public static function money(string|int|float $amount, string $currency, ?string $locale): string
    {
        $currency = strtoupper($currency);
        $symbol = self::SYMBOLS[$currency] ?? $currency;
        $value = (float) $amount;
        $negative = $value < 0;
        $language = self::language($locale);

        $number = match ($language) {
            'en' => number_format(abs($value), 2, '.', ','),
            'fr', 'pt' => number_format(abs($value), 2, ',', "\u{00A0}"),
            default => number_format(abs($value), 2, ',', '.'),
        };

        $text = $language === 'en' ? $symbol.$number : $number."\u{00A0}".$symbol;

        return ($negative ? '−' : '').$text;
    }

    /** A percentage with the language's decimal mark: 23 → "23%", 6.5 → "6,5%". */
    public static function percent(string|int|float|null $rate, ?string $locale): string
    {
        $value = (float) ($rate ?? 0);
        $text = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');

        if (self::language($locale) !== 'en') {
            $text = str_replace('.', ',', $text);
        }

        return $text.(self::language($locale) === 'fr' ? "\u{00A0}%" : '%');
    }

    /** A quantity without trailing zeros: 80.00 → "80", 2.50 → "2,5". */
    public static function quantity(string|int|float $quantity, ?string $locale): string
    {
        $text = rtrim(rtrim(number_format((float) $quantity, 2, '.', ''), '0'), '.');

        return self::language($locale) === 'en' ? $text : str_replace('.', ',', $text);
    }

    /** A long date in the language: "17 de abril de 2027", "April 17, 2027". */
    public static function date(?CarbonInterface $date, ?string $locale): string
    {
        return $date === null ? '' : $date->copy()->locale(self::language($locale))->isoFormat('LL');
    }

    /** A date and time: "17 de abril de 2027 15:04". */
    public static function dateTime(?CarbonInterface $date, ?string $locale): string
    {
        return $date === null ? '' : $date->copy()->locale(self::language($locale))->isoFormat('LL HH:mm');
    }

    /** One day, or "first – last". */
    public static function dateRange(?CarbonInterface $from, ?CarbonInterface $to, ?string $locale): string
    {
        if ($from === null) {
            return '';
        }

        if ($to === null || $to->toDateString() === $from->toDateString()) {
            return self::date($from, $locale);
        }

        return self::date($from, $locale).' – '.self::date($to, $locale);
    }

    private static function language(?string $locale): string
    {
        return strtolower(substr((string) ($locale ?: 'en'), 0, 2));
    }
}
