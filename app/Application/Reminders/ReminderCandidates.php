<?php

namespace App\Application\Reminders;

use App\Application\Portal\PortalModules;
use App\Application\Services\TenantClock;
use App\Domain\Services\PaymentProviderInterface;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\EventMenu;
use App\Models\PaymentCharge;
use App\Models\Proposal;
use App\Models\ResourceBooking;
use Carbon\CarbonImmutable;

/**
 * Every reminder whose window is open or about to be (root docs/33 §2),
 * with each kind's conditions already checked. Whether one goes out now
 * (the window, the hours, the grace, the ledger) is SendRemindersUseCase's
 * call.
 *
 * Each query is bounded by its window, so a run reads what is near, never
 * the tenant's whole history.
 */
class ReminderCandidates
{
    public function __construct(
        private TenantClock $clock,
        private PaymentProviderInterface $payments,
    ) {}

    /** @return array<int, DueReminder> */
    public function all(ReminderSettings $settings): array
    {
        $now = CarbonImmutable::now('UTC');
        $stale = max(1, (int) config('reminders.stale_after_days', 7));

        return [
            ...$this->proposalsExpiring($settings->lead('customer.proposal_expiring_days')),
            ...$this->menusClosing($settings->lead('customer.menu_closing_days'), $now),
            ...$this->chargesDue($settings->lead('customer.charge_due_days')),
            ...($settings->on('customer.charge_overdue') ? $this->chargesOverdue(ReminderKinds::CUSTOMER_CHARGE_OVERDUE, $stale) : []),
            ...$this->holdsExpiring($settings->lead('staff.hold_expiring_hours'), $now),
            ...($settings->on('staff.hold_lapsed') ? $this->holdsLapsed($stale, $now, $settings->on('staff.proposal_expired')) : []),
            ...($settings->on('staff.proposal_expired') ? $this->proposalsExpired($stale) : []),
            ...($settings->on('staff.charge_overdue') ? $this->chargesOverdue(ReminderKinds::STAFF_CHARGE_OVERDUE, $stale) : []),
        ];
    }

    /** @return array<int, DueReminder> */
    private function proposalsExpiring(int $days): array
    {
        if ($days <= 0) {
            return [];
        }

        $today = $this->clock->now()->startOfDay();

        return Proposal::query()
            ->with('deal.contact')
            ->where('state', Proposal::SENT)
            ->whereDate('valid_until', '>=', $today->toDateString())
            ->whereDate('valid_until', '<=', $today->addDays($days)->toDateString())
            ->get()
            ->filter(fn (Proposal $p) => $this->mailable($p->deal) !== null)
            ->map(fn (Proposal $p) => new DueReminder(
                ReminderKinds::CUSTOMER_PROPOSAL_EXPIRING,
                $p,
                $p->valid_until->toDateString(),
                $this->clock->startOfDay($p->valid_until, -$days)->utc(),
                $this->clock->startOfDay($p->valid_until, 1)->utc(),
                CarbonImmutable::instance($p->sent_at ?? $p->created_at)->utc(),
            ))
            ->values()
            ->all();
    }

    /** @return array<int, DueReminder> */
    private function proposalsExpired(int $stale): array
    {
        $today = $this->clock->now()->startOfDay();

        return Proposal::query()
            ->with('deal.contact')
            ->where('state', Proposal::SENT)
            ->whereDate('valid_until', '<', $today->toDateString())
            ->whereDate('valid_until', '>=', $today->subDays($stale + 1)->toDateString())
            ->get()
            ->map(function (Proposal $p) use ($stale) {
                $from = $this->clock->startOfDay($p->valid_until, 1)->utc();

                return new DueReminder(
                    ReminderKinds::STAFF_PROPOSAL_EXPIRED,
                    $p,
                    $p->valid_until->toDateString(),
                    $from,
                    $from->addDays($stale),
                    CarbonImmutable::instance($p->sent_at ?? $p->created_at)->utc(),
                );
            })
            ->values()
            ->all();
    }

    /** @return array<int, DueReminder> */
    private function holdsExpiring(int $hours, CarbonImmutable $now): array
    {
        if ($hours <= 0) {
            return [];
        }

        return ResourceBooking::query()
            ->with(['resource', 'deal.contact'])
            ->where('state', ResourceBooking::HELD)
            ->where('hold_expires_at', '>', $now)
            ->where('hold_expires_at', '<=', $now->addHours($hours))
            ->get()
            ->map(fn (ResourceBooking $b) => new DueReminder(
                ReminderKinds::STAFF_HOLD_EXPIRING,
                $b,
                self::minute($b->hold_expires_at),
                CarbonImmutable::instance($b->hold_expires_at)->utc()->subHours($hours),
                CarbonImmutable::instance($b->hold_expires_at)->utc(),
                CarbonImmutable::instance($b->created_at)->utc(),
            ))
            ->values()
            ->all();
    }

    /**
     * Holds that lapsed: still `held` past their expiry, or released by the
     * tidying command (reason `expired`). A hold staff released by hand did
     * not lapse. A sent proposal's hold is left to `staff.proposal_expired`
     * while that is on: its notice says the date is free again.
     *
     * @return array<int, DueReminder>
     */
    private function holdsLapsed(int $stale, CarbonImmutable $now, bool $proposalsReport): array
    {
        $bookings = ResourceBooking::query()
            ->with(['resource', 'deal.contact'])
            ->where('hold_expires_at', '<=', $now)
            ->where('hold_expires_at', '>', $now->subDays($stale))
            ->where(fn ($q) => $q->where('state', ResourceBooking::HELD)
                ->orWhere(fn ($released) => $released->where('state', ResourceBooking::RELEASED)->where('release_reason', 'expired')))
            ->get();

        $covered = $proposalsReport && $bookings->isNotEmpty()
            ? Proposal::query()->where('state', Proposal::SENT)->whereIn('booking_id', $bookings->modelKeys())->pluck('booking_id')->map(fn ($id) => (string) $id)->all()
            : [];

        return $bookings
            ->reject(fn (ResourceBooking $b) => in_array((string) $b->id, $covered, true))
            ->map(fn (ResourceBooking $b) => new DueReminder(
                ReminderKinds::STAFF_HOLD_LAPSED,
                $b,
                self::minute($b->hold_expires_at),
                CarbonImmutable::instance($b->hold_expires_at)->utc(),
                CarbonImmutable::instance($b->hold_expires_at)->utc()->addDays($stale),
                CarbonImmutable::instance($b->created_at)->utc(),
            ))
            ->values()
            ->all();
    }

    /**
     * Confirmed events whose menu choice closes within the lead time, with
     * the menu module on, nothing sent for approval yet, and a client who
     * can open the portal.
     *
     * @return array<int, DueReminder>
     */
    private function menusClosing(int $days, CarbonImmutable $now): array
    {
        if ($days <= 0) {
            return [];
        }

        $reminders = [];

        $bookings = ResourceBooking::query()
            ->with(['deal.pipeline', 'deal.contact', 'menu'])
            ->where('state', ResourceBooking::CONFIRMED)
            ->whereNotNull('deal_id')
            ->where('starts_at', '>', $now)
            // The deadline is at most MAX_CLOSE_DAYS before the start, or a
            // stated `closes_at`, which the filter below reads.
            ->where('starts_at', '<=', $now->addDays(PortalModules::MAX_CLOSE_DAYS + $days))
            ->get();

        foreach ($bookings as $booking) {
            $modules = PortalModules::for($booking);
            $menu = $booking->menu;

            if (! $modules->menu || ($menu !== null && $menu->state !== EventMenu::DRAFT) || $this->linked($booking->deal) === null) {
                continue;
            }

            $closes = CarbonImmutable::instance($menu?->closes_at ?? $booking->starts_at->copy()->subDays($modules->menuCloseDays))->utc();

            if ($closes->lessThanOrEqualTo($now) || $closes->subDays($days)->greaterThan($now)) {
                continue;
            }

            $reminders[] = new DueReminder(
                ReminderKinds::CUSTOMER_MENU_CLOSING,
                $booking,
                self::minute($closes),
                $closes->subDays($days),
                $closes,
                CarbonImmutable::instance($booking->created_at)->utc(),
            );
        }

        return $reminders;
    }

    /** @return array<int, DueReminder> */
    private function chargesDue(int $days): array
    {
        if ($days <= 0) {
            return [];
        }

        $today = $this->clock->now()->startOfDay();

        return $this->pendingCharges($today->toDateString(), $today->addDays($days)->toDateString())
            ->filter(fn (PaymentCharge $c) => $this->customerMayPay($c))
            ->map(fn (PaymentCharge $c) => new DueReminder(
                ReminderKinds::CUSTOMER_CHARGE_DUE,
                $c,
                $c->due_on->toDateString(),
                $this->clock->startOfDay($c->due_on, -$days)->utc(),
                $this->clock->startOfDay($c->due_on, 1)->utc(),
                CarbonImmutable::instance($c->created_at)->utc(),
            ))
            ->values()
            ->all();
    }

    /** The customer's (`customer.charge_overdue`) or staff's (`staff.charge_overdue`). @return array<int, DueReminder> */
    private function chargesOverdue(string $kind, int $stale): array
    {
        $today = $this->clock->now()->startOfDay();
        $charges = $this->pendingCharges($today->subDays($stale + 1)->toDateString(), $today->subDay()->toDateString());

        if ($kind === ReminderKinds::CUSTOMER_CHARGE_OVERDUE) {
            $charges = $charges->filter(fn (PaymentCharge $c) => $this->customerMayPay($c));
        }

        return $charges
            ->map(function (PaymentCharge $c) use ($kind, $stale) {
                $from = $this->clock->startOfDay($c->due_on, 1)->utc();

                return new DueReminder($kind, $c, $c->due_on->toDateString(), $from, $from->addDays($stale), CarbonImmutable::instance($c->created_at)->utc());
            })
            ->values()
            ->all();
    }

    /** Pending charges due between two days, on events not released. */
    private function pendingCharges(string $fromDay, string $toDay): \Illuminate\Support\Collection
    {
        return PaymentCharge::query()
            ->with(['booking.deal.pipeline', 'booking.deal.contact', 'booking.resource'])
            ->where('state', PaymentCharge::PENDING)
            ->whereNotNull('due_on')
            ->whereDate('due_on', '>=', $fromDay)
            ->whereDate('due_on', '<=', $toDay)
            ->get()
            ->filter(fn (PaymentCharge $c) => $c->booking !== null && $c->booking->effectiveState() !== ResourceBooking::RELEASED)
            ->values();
    }

    /**
     * A customer is reminded of a charge only when they can pay it in the
     * portal (root docs/33 §1.6): the module is on, payments are available,
     * and they can open the portal.
     */
    private function customerMayPay(PaymentCharge $charge): bool
    {
        return PortalModules::for($charge->booking)->payments
            && $this->payments->isAvailable()
            && $this->linked($charge->booking->deal) !== null;
    }

    /** The deal's contact when an e-mail can reach them. */
    private function mailable(?Deal $deal): ?Contact
    {
        if ($deal === null || $deal->trashed()) {
            return null;
        }

        $contact = $deal->contact;

        return $contact !== null && is_string($contact->email) && $contact->email !== '' ? $contact : null;
    }

    /** The deal's contact when they can also open the portal. */
    private function linked(?Deal $deal): ?Contact
    {
        $contact = $this->mailable($deal);

        return $contact !== null && is_string($contact->platform_account_id) && $contact->platform_account_id !== '' ? $contact : null;
    }

    /** An instant as the ledger stores it: UTC, to the minute. */
    public static function minute(\DateTimeInterface $instant): string
    {
        return CarbonImmutable::instance($instant)->utc()->format('Y-m-d\TH:i\Z');
    }
}
