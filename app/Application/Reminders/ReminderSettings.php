<?php

namespace App\Application\Reminders;

use App\Helpers\Settings;

/**
 * The tenant's reminder settings (root docs/33 §4), Settings > Reminders:
 * one JSON object, `reminders`.
 *
 * - A "before" reminder has a lead time; 0 switches it off.
 * - An "after" reminder is a switch.
 * - `staff.email` also sends staff notices by e-mail.
 *
 * A missing or unknown key reads as its default, and a stored value outside
 * its range is clamped, so a hand-edited row can never stop the run.
 */
class ReminderSettings
{
    public const KEY = 'reminders';

    public const DEFAULTS = [
        'customer' => [
            'proposal_expiring_days' => 3,
            'menu_closing_days' => 7,
            'charge_due_days' => 7,
            'charge_overdue' => true,
        ],
        'staff' => [
            'hold_expiring_hours' => 48,
            'hold_lapsed' => true,
            'proposal_expired' => true,
            'charge_overdue' => true,
            'email' => true,
        ],
    ];

    /** The upper bound of each lead time; the lower one is 0 (off). */
    public const MAX = [
        'customer.proposal_expiring_days' => 30,
        'customer.menu_closing_days' => 60,
        'customer.charge_due_days' => 60,
        'staff.hold_expiring_hours' => 720,
    ];

    /** @var array{customer: array<string, int|bool>, staff: array<string, int|bool>}|null */
    private ?array $values = null;

    /** @return array{customer: array<string, int|bool>, staff: array<string, int|bool>} */
    public function all(): array
    {
        return $this->values ??= self::clean(Settings::get(self::KEY, []));
    }

    /** A lead time in days or hours; 0 = off. */
    public function lead(string $key): int
    {
        [$audience, $name] = explode('.', $key, 2);

        return (int) ($this->all()[$audience][$name] ?? 0);
    }

    public function on(string $key): bool
    {
        [$audience, $name] = explode('.', $key, 2);

        return (bool) ($this->all()[$audience][$name] ?? false);
    }

    /**
     * Every known key with its type and range; anything else dropped.
     *
     * @param  mixed  $stored  the decoded setting, or a request's subset
     * @param  array{customer: array<string, int|bool>, staff: array<string, int|bool>}|null  $base  what a missing key keeps (default: DEFAULTS)
     * @return array{customer: array<string, int|bool>, staff: array<string, int|bool>}
     */
    public static function clean(mixed $stored, ?array $base = null): array
    {
        $stored = is_array($stored) ? $stored : [];
        $clean = $base ?? self::DEFAULTS;

        foreach (self::DEFAULTS as $audience => $keys) {
            $given = is_array($stored[$audience] ?? null) ? $stored[$audience] : [];

            foreach ($keys as $name => $default) {
                if (! array_key_exists($name, $given)) {
                    continue;
                }

                $value = $given[$name];

                if (is_bool($default)) {
                    $clean[$audience][$name] = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
                } elseif (is_numeric($value)) {
                    $clean[$audience][$name] = max(0, min(self::MAX["{$audience}.{$name}"], (int) $value));
                }
            }
        }

        return $clean;
    }

    /** The validation rules of a request carrying any subset. @return array<string, array<int, string>> */
    public static function rules(): array
    {
        $rules = ['customer' => ['sometimes', 'array'], 'staff' => ['sometimes', 'array']];

        foreach (self::DEFAULTS as $audience => $keys) {
            foreach ($keys as $name => $default) {
                $rules["{$audience}.{$name}"] = is_bool($default)
                    ? ['sometimes', 'boolean']
                    : ['sometimes', 'integer', 'min:0', 'max:'.self::MAX["{$audience}.{$name}"]];
            }
        }

        return $rules;
    }

    /** @param array<string, mixed> $data validated: any subset */
    public function save(array $data): void
    {
        Settings::set(self::KEY, self::clean($data, $this->all()));
        $this->values = null;
    }
}
