<?php

namespace App\Application\Proposals;

use App\Models\ProposalLine;

/**
 * A proposal's arithmetic (root docs/32 §2), in cents and half up:
 *
 * - a line's total is quantity × unit price; a `per_guest` line takes the
 *   estimate of guests as its quantity; a discount's total is negative;
 * - `subtotal` is the sum of the other lines, `discount_total` the sum of
 *   the discounts as a positive number;
 * - `tax_total` = (subtotal − discount) × rate / 100, and `total` =
 *   subtotal − discount + tax.
 *
 * Integers throughout: quantities and rates in hundredths, money in cents,
 * so nothing is lost to floating point (the validation keeps the products
 * well inside 64 bits).
 */
final class ProposalTotals
{
    /**
     * A line as stored: its quantity (the estimate when per guest) and total.
     *
     * @param  array<string, mixed>  $line  kind, quantity, per_guest, unit_price
     * @return array{quantity: string, total: string}
     */
    public static function line(array $line, ?int $guests): array
    {
        $perGuest = (bool) ($line['per_guest'] ?? false);
        $quantity = $perGuest ? (string) ($guests ?? 0) : (string) ($line['quantity'] ?? 1);

        $cents = self::halfUp(self::hundredths($quantity) * self::cents((string) ($line['unit_price'] ?? 0)), 100);

        if (($line['kind'] ?? null) === ProposalLine::DISCOUNT) {
            $cents = -abs($cents);
        }

        return ['quantity' => self::fixed(self::hundredths($quantity)), 'total' => self::fixed($cents)];
    }

    /**
     * @param  iterable<array<string, mixed>|ProposalLine>  $lines  with their totals computed
     * @return array{subtotal: string, discount_total: string, tax_total: string, total: string}
     */
    public static function totals(iterable $lines, string|float|int|null $taxRate): array
    {
        $subtotal = 0;
        $discount = 0;

        foreach ($lines as $line) {
            $kind = $line instanceof ProposalLine ? $line->kind : ($line['kind'] ?? null);
            $total = self::cents((string) ($line instanceof ProposalLine ? $line->total : ($line['total'] ?? 0)));

            if ($kind === ProposalLine::DISCOUNT) {
                $discount += abs($total);
            } else {
                $subtotal += $total;
            }
        }

        $base = $subtotal - $discount;
        $tax = $taxRate === null ? 0 : self::halfUp($base * self::hundredths((string) $taxRate), 10000);

        return [
            'subtotal' => self::fixed($subtotal),
            'discount_total' => self::fixed($discount),
            'tax_total' => self::fixed($tax),
            'total' => self::fixed($base + $tax),
        ];
    }

    /** "12.345" → 1235 (half up), in cents. */
    public static function cents(string $amount): int
    {
        return self::hundredths($amount);
    }

    /** A decimal string in hundredths, rounded half up away from zero. */
    private static function hundredths(string $value): int
    {
        $value = trim($value) === '' ? '0' : trim($value);
        $negative = str_starts_with($value, '-');
        $rounded = bcadd(ltrim($value, '-+'), '0.005', 2);
        $int = (int) bcmul($rounded, '100', 0);

        return $negative ? -$int : $int;
    }

    /** n / divisor rounded half up, away from zero. */
    private static function halfUp(int $n, int $divisor): int
    {
        $q = intdiv(abs($n) + intdiv($divisor, 2), $divisor);

        return $n < 0 ? -$q : $q;
    }

    private static function fixed(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return $sign.intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
