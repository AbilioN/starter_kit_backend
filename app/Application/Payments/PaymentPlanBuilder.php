<?php

namespace App\Application\Payments;

use App\Application\Services\TenantLocales;
use App\Domain\Plans\PlanSummaryCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * A payment plan's lines (root docs/31 §4.5), computed and never stored by
 * itself: a deposit (when the percentage is above 0), then the
 * instalments, then the balance.
 *
 * - **Amounts in cents.** The deposit is the percentage of the total,
 *   rounded half up to the cent. The remainder is divided by
 *   `instalments + 1`; each instalment is that share rounded half up to the
 *   cent, and the balance is whatever is left — so the lines always add up
 *   to the total exactly (200.00, 30 %, 2 instalments → 60.00, 46.67,
 *   46.67, 46.66). The panel's preview uses the same rule.
 * - **Dates.** The deposit is due on `deposit_due_on`, the balance on
 *   `balance_due_on`, and instalment i of n on the day i/(n+1) of the way
 *   between them, rounded to a whole day. Without a deposit date (no
 *   deposit), the spread starts today in the tenant's time zone.
 * - **Descriptions** come from `payments.plan.*` in the tenant's default
 *   language, the language the business writes its own records in.
 * - Every line is above zero, or the plan is refused (422): a 100 % deposit
 *   leaves nothing for instalments, and a tiny total cannot be cut in
 *   twelve.
 */
class PaymentPlanBuilder
{
    public const MAX_INSTALMENTS = 12;

    public function __construct(
        private TenantLocales $locales,
        private EventCharges $charges,
    ) {}

    /**
     * @param  array{total: mixed, deposit_percent: mixed, deposit_due_on?: ?string, instalments: mixed, balance_due_on: string}  $input
     * @param  string|null  $locale  the descriptions' language; the tenant's default when null (a proposal shows its schedule in the client's)
     * @return array<int, array{description: string, amount: string, due_on: string}>
     */
    public function lines(array $input, ?string $locale = null): array
    {
        $total = PlanSummaryCalculator::cents((string) $input['total']);
        $percent = (float) $input['deposit_percent'];
        $instalments = (int) $input['instalments'];
        $locale ??= $this->locales->default();

        $depositOn = isset($input['deposit_due_on']) && $input['deposit_due_on'] !== null && $input['deposit_due_on'] !== ''
            ? CarbonImmutable::parse($input['deposit_due_on'])->startOfDay()
            : null;
        $balanceOn = CarbonImmutable::parse($input['balance_due_on'])->startOfDay();

        if ($percent > 0 && $depositOn === null) {
            throw ValidationException::withMessages(['deposit_due_on' => __('payments.validation.deposit_date_required')]);
        }

        $start = $depositOn ?? $this->charges->today();

        if ($balanceOn->lessThan($start)) {
            throw ValidationException::withMessages(['balance_due_on' => __('payments.validation.balance_before_deposit')]);
        }

        $deposit = $percent > 0 ? (int) round($total * $percent / 100) : 0;
        $remainder = $total - $deposit;
        $parts = $instalments + 1;

        if ($percent > 0 && $deposit <= 0) {
            throw ValidationException::withMessages(['total' => __('payments.validation.plan_too_small')]);
        }

        if ($remainder === 0 && $instalments > 0) {
            throw ValidationException::withMessages(['instalments' => __('payments.validation.nothing_to_spread')]);
        }

        $each = (int) round($remainder / $parts);

        if ($remainder > 0 && ($each <= 0 || $remainder - $each * $instalments <= 0)) {
            throw ValidationException::withMessages(['instalments' => __('payments.validation.plan_too_small')]);
        }

        $lines = [];

        if ($deposit > 0) {
            $lines[] = $this->line(__('payments.plan.deposit', [], $locale), $deposit, $depositOn);
        }

        if ($remainder > 0) {
            $days = (int) $start->diffInDays($balanceOn);

            for ($i = 1; $i <= $instalments; $i++) {
                $lines[] = $this->line(
                    __('payments.plan.instalment', ['n' => $i, 'count' => $instalments], $locale),
                    $each,
                    $start->addDays((int) round($i * $days / $parts)),
                );
            }

            $lines[] = $this->line(__('payments.plan.balance', [], $locale), $remainder - $each * $instalments, $balanceOn);
        }

        return $lines;
    }

    /** @return array{description: string, amount: string, due_on: string} */
    private function line(string $description, int $cents, CarbonImmutable $due): array
    {
        return [
            'description' => $description,
            'amount' => PlanSummaryCalculator::money($cents),
            'due_on' => $due->toDateString(),
        ];
    }
}
