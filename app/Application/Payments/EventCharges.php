<?php

namespace App\Application\Payments;

use App\Application\Reminders\ReminderLedger;
use App\Domain\Plans\PlanSummaryCalculator;
use App\Helpers\Settings;
use App\Models\Admin;
use App\Models\PaymentAttempt;
use App\Models\PaymentCharge;
use App\Models\ResourceBooking;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * An event's charges as the screens read them (root docs/31 §4.4, §4.5).
 *
 * - **Amounts are strings** with two decimals, summed in cents.
 * - **Overdue** = pending with a due date before today in the tenant's time
 *   zone (`app.timezone`), computed on read, never stored.
 * - **Totals** count every charge that is not cancelled: `total`, `paid`,
 *   `outstanding` (total − paid) and `overdue` (the overdue part of it).
 * - **The portal never sees a cancelled charge**; staff see every one.
 * - `simulated: true` rides on every answer: no money moves here, and every
 *   screen that shows a payment says so.
 */
class EventCharges
{
    private ?CarbonImmutable $today = null;

    public function __construct(private ReminderLedger $reminders) {}

    /** @return Collection<int, PaymentCharge> every charge of the event, in order */
    public function of(ResourceBooking $booking, bool $withCancelled = false, bool $withAttempts = false): Collection
    {
        return PaymentCharge::query()
            ->where('booking_id', $booking->id)
            ->when(! $withCancelled, fn ($q) => $q->where('state', '!=', PaymentCharge::CANCELLED))
            ->when($withAttempts, fn ($q) => $q->with('attempts'))
            ->orderBy('position')
            ->orderBy('due_on')
            ->orderBy('created_at')
            ->get();
    }

    /** The portal's answer for one event. @return array<string, mixed> */
    public function forClient(ResourceBooking $booking): array
    {
        $charges = $this->of($booking);

        return [
            'simulated' => true,
            'currency' => $this->currency($charges),
            'charges' => $charges->map(fn (PaymentCharge $c) => $this->charge($c))->values()->all(),
            'totals' => $this->totals($charges),
        ];
    }

    /**
     * The panel's answer: the portal's, with cancelled charges, each
     * charge's attempts and author, what the person may do, and the figures
     * the plan builder starts from.
     *
     * @param  array<string, bool>  $can
     * @param  array{menu_estimate: string, extras_total: string, sum: string}  $suggested
     * @return array<string, mixed>
     */
    public function forStaff(ResourceBooking $booking, array $can, array $suggested): array
    {
        $charges = $this->of($booking, withCancelled: true, withAttempts: true);
        $names = $this->actorNames($charges);
        $reminders = $this->reminders->forSubjects($charges->map(fn (PaymentCharge $c) => (string) $c->id)->all());

        return [
            'simulated' => true,
            'currency' => $this->currency($charges),
            'charges' => $charges->map(fn (PaymentCharge $c) => $this->staffCharge($c, $names, $reminders[(string) $c->id] ?? []))->values()->all(),
            'totals' => $this->totals($charges),
            'suggested_total' => $suggested,
            'can' => $can,
        ];
    }

    /** @return array<string, mixed> */
    public function charge(PaymentCharge $charge): array
    {
        return [
            'id' => (string) $charge->id,
            'description' => $charge->description,
            'amount' => PlanSummaryCalculator::money(PlanSummaryCalculator::cents($charge->amount)),
            'currency' => $charge->currency,
            'due_on' => $charge->due_on?->toDateString(),
            'state' => $charge->state,
            'overdue' => $this->overdue($charge),
            'paid_at' => $charge->paid_at?->toIso8601String(),
            'paid_via' => $charge->paid_via,
            'reference' => $charge->reference,
        ];
    }

    /**
     * @param  array<string, array<string, string>>|null  $names  'admin'/'client' => id => name
     * @param  array<int, array{kind: string, sent_at: string}>|null  $reminders  the reminders sent about it (root docs/33 §7), newest first
     * @return array<string, mixed>
     */
    public function staffCharge(PaymentCharge $charge, ?array $names = null, ?array $reminders = null): array
    {
        $charge->loadMissing('attempts');
        $names ??= $this->actorNames(collect([$charge]));
        $reminders ??= $this->reminders->forSubjects([(string) $charge->id])[(string) $charge->id] ?? [];

        return $this->charge($charge) + [
            'position' => (int) $charge->position,
            'cancelled_at' => $charge->cancelled_at?->toIso8601String(),
            'created_by' => $charge->created_by_admin_id === null ? null : [
                'id' => (string) $charge->created_by_admin_id,
                'name' => $names['admin'][(string) $charge->created_by_admin_id] ?? null,
            ],
            'attempts' => $charge->attempts->map(fn (PaymentAttempt $a) => [
                'outcome' => $a->outcome,
                'reference' => $a->reference,
                'by' => $a->by,
                'actor_name' => $a->actor_id === null ? null : ($names[$a->by === PaymentAttempt::BY_ADMIN ? 'admin' : 'client'][(string) $a->actor_id] ?? null),
                'created_at' => $a->created_at?->toIso8601String(),
                'provider' => $a->provider,
                'amount' => PlanSummaryCalculator::money(PlanSummaryCalculator::cents($a->amount)),
            ])->values()->all(),
            'reminders' => $reminders,
        ];
    }

    /**
     * @param  Collection<int, PaymentCharge>  $charges
     * @return array{total: string, paid: string, outstanding: string, overdue: string}
     */
    public function totals(Collection $charges): array
    {
        $total = $paid = $overdue = 0;

        foreach ($charges as $charge) {
            if ($charge->state === PaymentCharge::CANCELLED) {
                continue;
            }

            $cents = PlanSummaryCalculator::cents($charge->amount);
            $total += $cents;

            if ($charge->state === PaymentCharge::PAID) {
                $paid += $cents;
            } elseif ($this->overdue($charge)) {
                $overdue += $cents;
            }
        }

        return [
            'total' => PlanSummaryCalculator::money($total),
            'paid' => PlanSummaryCalculator::money($paid),
            'outstanding' => PlanSummaryCalculator::money($total - $paid),
            'overdue' => PlanSummaryCalculator::money($overdue),
        ];
    }

    public function overdue(PaymentCharge $charge): bool
    {
        return $charge->state === PaymentCharge::PENDING
            && $charge->due_on !== null
            && $charge->due_on->toDateString() < $this->today()->toDateString();
    }

    /** Today in the tenant's time zone. */
    public function today(): CarbonImmutable
    {
        if ($this->today === null) {
            $zone = (string) (Settings::get('app.timezone') ?: config('app.timezone', 'UTC'));

            try {
                $this->today = CarbonImmutable::now($zone)->startOfDay();
            } catch (\Throwable) {
                $this->today = CarbonImmutable::now('UTC')->startOfDay();
            }
        }

        return $this->today;
    }

    /**
     * The event's currency: its charges' (each keeps the one it was created
     * in), else the tenant's `crm.currency`.
     *
     * @param  Collection<int, PaymentCharge>  $charges
     */
    public function currency(Collection $charges): string
    {
        $charge = $charges->first(fn (PaymentCharge $c) => $c->state !== PaymentCharge::CANCELLED) ?? $charges->first();

        return $charge?->currency ?? self::tenantCurrency();
    }

    public static function tenantCurrency(): string
    {
        return strtoupper((string) Settings::get('crm.currency', 'EUR')) ?: 'EUR';
    }

    /**
     * Who created the charges and who made each attempt, by id.
     *
     * @param  Collection<int, PaymentCharge>  $charges
     * @return array{admin: array<string, string>, client: array<string, string>}
     */
    private function actorNames(Collection $charges): array
    {
        $admins = $clients = [];

        foreach ($charges as $charge) {
            if ($charge->created_by_admin_id !== null) {
                $admins[] = (string) $charge->created_by_admin_id;
            }

            foreach ($charge->attempts as $attempt) {
                if ($attempt->actor_id !== null) {
                    $attempt->by === PaymentAttempt::BY_ADMIN ? $admins[] = (string) $attempt->actor_id : $clients[] = (string) $attempt->actor_id;
                }
            }
        }

        return [
            'admin' => $admins === [] ? [] : Admin::query()->whereIn('id', array_unique($admins))->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all(),
            'client' => $clients === [] ? [] : User::query()->whereIn('id', array_unique($clients))->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all(),
        ];
    }
}
