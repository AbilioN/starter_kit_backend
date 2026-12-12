<?php

namespace App\Application\Proposals;

/**
 * A proposal's payment terms (root docs/32 §2.2): the deposit (a percentage,
 * due some days after acceptance), the instalments, and when the balance is
 * due (days before the event's first day).
 */
final class PaymentTerms
{
    public const DEFAULTS = ['deposit_percent' => 30, 'deposit_due_days' => 7, 'instalments' => 0, 'balance_due_days_before' => 30];

    private const BOUNDS = [
        'deposit_percent' => [0, 100],
        'deposit_due_days' => [0, 60],
        'instalments' => [0, 12],
        'balance_due_days_before' => [0, 365],
    ];

    /** @return array<string, array<int, string>> validation rules, keys prefixed */
    public static function rules(string $prefix): array
    {
        return [
            $prefix.'deposit_percent' => ['sometimes', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            $prefix.'deposit_due_days' => ['sometimes', 'integer', 'min:0', 'max:60'],
            $prefix.'instalments' => ['sometimes', 'integer', 'min:0', 'max:12'],
            $prefix.'balance_due_days_before' => ['sometimes', 'integer', 'min:0', 'max:365'],
        ];
    }

    /**
     * Every key filled and inside its bounds: what is sent over `$base`,
     * `$base` over the defaults.
     *
     * @param  array<string, mixed>|null  $sent
     * @param  array<string, mixed>|null  $base
     * @return array{deposit_percent: float|int, deposit_due_days: int, instalments: int, balance_due_days_before: int}
     */
    public static function clean(?array $sent, ?array $base = null): array
    {
        $out = [];

        foreach (self::BOUNDS as $key => [$min, $max]) {
            $value = $sent[$key] ?? $base[$key] ?? self::DEFAULTS[$key];
            $value = is_numeric($value) ? $value + 0 : self::DEFAULTS[$key];
            $value = max($min, min($max, $value));

            $out[$key] = $key === 'deposit_percent'
                ? (floor($value) == $value ? (int) $value : round((float) $value, 2))
                : (int) $value;
        }

        return $out;
    }
}
