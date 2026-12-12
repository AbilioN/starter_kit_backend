<?php

namespace App\Application\Proposals;

use App\Application\Payments\PaymentPlanBuilder;
use App\Models\Proposal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * The payment schedule a proposal promises (root docs/32 §2.2), computed
 * with the plan builder's rule (docs/31 §9): the deposit `deposit_due_days`
 * after acceptance, the balance `balance_due_days_before` days before the
 * event's first day — or that many days after the deposit when the proposal
 * names no date — and the instalments spread between them.
 *
 * Before acceptance the schedule is shown as if accepted today. The same
 * input builds the event's charges when it is accepted.
 */
class ProposalSchedule
{
    public function __construct(private PaymentPlanBuilder $builder) {}

    /**
     * @return array{total: string, deposit_percent: float|int, deposit_due_on: string, instalments: int, balance_due_on: string}
     */
    public function input(Proposal $proposal, ?CarbonImmutable $acceptedOn = null, ?CarbonImmutable $eventStart = null): array
    {
        $terms = PaymentTerms::clean($proposal->payment_terms);
        $acceptedOn ??= Proposal::today();
        $depositOn = $acceptedOn->addDays($terms['deposit_due_days']);
        $start = $eventStart ?? ($proposal->starts_on === null ? null : CarbonImmutable::parse($proposal->starts_on->toDateString()));

        $balanceOn = $start !== null
            ? $start->subDays($terms['balance_due_days_before'])
            : $depositOn->addDays($terms['balance_due_days_before']);

        // An event closer than the terms allow: the balance falls due with
        // the deposit rather than before it.
        if ($balanceOn->lessThan($depositOn)) {
            $balanceOn = $depositOn;
        }

        return [
            'total' => (string) $proposal->total,
            'deposit_percent' => $terms['deposit_percent'],
            'deposit_due_on' => $depositOn->toDateString(),
            'instalments' => $terms['instalments'],
            'balance_due_on' => $balanceOn->toDateString(),
        ];
    }

    /**
     * The lines, in the proposal's language; none when there is nothing to
     * pay or the terms cannot cut the total (a tiny total in twelve parts).
     *
     * @return array<int, array{description: string, amount: string, due_on: string}>
     */
    public function lines(Proposal $proposal, ?string $locale = null): array
    {
        if ((float) $proposal->total <= 0) {
            return [];
        }

        try {
            return $this->builder->lines($this->input($proposal), $locale ?? $proposal->locale);
        } catch (ValidationException) {
            return [];
        }
    }
}
