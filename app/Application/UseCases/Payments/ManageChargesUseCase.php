<?php

namespace App\Application\UseCases\Payments;

use App\Application\Events\EventAccess;
use App\Application\Payments\EventCharges;
use App\Application\Payments\PaymentPlanBuilder;
use App\Domain\Exceptions\EventConflictException;
use App\Domain\Payments\PaymentResult;
use App\Models\Admin;
use App\Models\PaymentAttempt;
use App\Models\PaymentCharge;
use App\Models\ResourceBooking;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff's side of an event's charges (root docs/31 §4.5). Who may is the
 * controller's question (`payment-manage` and edit rights on the event);
 * this answers what the charges' states allow.
 *
 * - **A released event** refuses new charges, plans and edits (409
 *   `released`); its existing charges can still be marked paid, unpaid or
 *   cancelled, as seat sales can.
 * - **Pending only** for edit, cancel and mark-paid (409 `charge_closed`
 *   otherwise); **paid only** for mark-unpaid (409 `charge_not_paid`).
 * - Every change locks the charge's row (or the event's, to add), so a
 *   client paying and staff cancelling at the same moment cannot both win.
 * - Each row is saved on its own, never in bulk, so the audit log sees it.
 *   Marking paid by hand records an attempt (`manual`); marking unpaid
 *   records none — the audit log has it, and the attempts stay.
 */
class ManageChargesUseCase
{
    public function __construct(
        private EventAccess $access,
        private PaymentPlanBuilder $builder,
    ) {}

    /** @param array{description: string, amount: mixed, due_on?: ?string} $data */
    public function create(ResourceBooking $booking, array $data, Admin $admin): PaymentCharge
    {
        return DB::transaction(function () use ($booking, $data, $admin) {
            $this->lockOpen($booking);

            return $this->insert($booking, $data['description'], (string) $data['amount'], $data['due_on'] ?? null, $admin);
        });
    }

    /** @param array{description?: string, amount?: mixed, due_on?: ?string} $data */
    public function update(PaymentCharge $charge, array $data): PaymentCharge
    {
        return DB::transaction(function () use ($charge, $data) {
            $charge = $this->lock($charge);
            $this->access->assertOpen($charge->booking);
            $this->assertPending($charge);

            if (array_key_exists('description', $data)) {
                $charge->description = trim((string) $data['description']);
            }

            if (array_key_exists('amount', $data)) {
                $charge->amount = (string) $data['amount'];
            }

            if (array_key_exists('due_on', $data)) {
                $charge->due_on = $data['due_on'];
            }

            $charge->save();

            return $charge;
        });
    }

    public function cancel(PaymentCharge $charge): PaymentCharge
    {
        return DB::transaction(function () use ($charge) {
            $charge = $this->lock($charge);
            $this->assertPending($charge);

            $charge->state = PaymentCharge::CANCELLED;
            $charge->cancelled_at = now();
            $charge->save();

            return $charge;
        });
    }

    /** Paid by hand: a bank transfer, cash. Recorded as a `manual` attempt by this admin. */
    public function markPaid(PaymentCharge $charge, ?string $reference, ?CarbonInterface $paidAt, Admin $admin): PaymentCharge
    {
        return DB::transaction(function () use ($charge, $reference, $paidAt, $admin) {
            $charge = $this->lock($charge);
            $this->assertPending($charge);

            $reference = $reference === null || trim($reference) === '' ? null : trim($reference);

            $charge->state = PaymentCharge::PAID;
            $charge->paid_at = $paidAt ?? now();
            $charge->paid_via = PaymentCharge::VIA_MANUAL;
            $charge->reference = $reference;
            $charge->save();

            PaymentAttempt::create([
                'charge_id' => $charge->id,
                'provider' => PaymentAttempt::MANUAL,
                'outcome' => PaymentResult::SUCCEEDED,
                'reference' => $reference,
                'amount' => $charge->amount,
                'by' => PaymentAttempt::BY_ADMIN,
                'actor_id' => $admin->id,
            ]);

            return $charge;
        });
    }

    /** A mistake undone: back to pending, how and when it was paid forgotten; its attempts stay. */
    public function markUnpaid(PaymentCharge $charge): PaymentCharge
    {
        return DB::transaction(function () use ($charge) {
            $charge = $this->lock($charge);

            if ($charge->state !== PaymentCharge::PAID) {
                throw new EventConflictException(__('payments.errors.charge_not_paid'), 'charge_not_paid');
            }

            $charge->state = PaymentCharge::PENDING;
            $charge->paid_at = null;
            $charge->paid_via = null;
            $charge->reference = null;
            $charge->save();

            return $charge;
        });
    }

    /**
     * The charges named first, in that order, then the rest as they were.
     *
     * @param  array<int, string>  $ids
     */
    public function reorder(ResourceBooking $booking, array $ids): void
    {
        DB::transaction(function () use ($booking, $ids) {
            ResourceBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            $charges = PaymentCharge::query()->where('booking_id', $booking->id)
                ->orderBy('position')->orderBy('due_on')->orderBy('created_at')
                ->get()
                ->keyBy(fn (PaymentCharge $c) => (string) $c->id);
            $ids = array_values(array_unique(array_map('strval', $ids)));

            if (array_diff($ids, $charges->keys()->all()) !== []) {
                throw ValidationException::withMessages(['ids' => __('payments.validation.unknown_charge')]);
            }

            $ordered = [...array_map(fn (string $id) => $charges->get($id), $ids), ...$charges->except($ids)->values()->all()];

            foreach ($ordered as $position => $charge) {
                if ($charge->position !== $position) {
                    $charge->position = $position;
                    $charge->save();
                }
            }
        });
    }

    /**
     * Builds a payment plan's lines, and creates them unless previewing.
     * Refused on a released event, and on one that already has a charge
     * that is not cancelled (409 `plan_exists`). Without an admin when a
     * client accepting a proposal builds it (root docs/32 §4.2).
     *
     * @param  array<string, mixed>  $input
     * @return array<int, array{description: string, amount: string, due_on: string}>
     */
    public function plan(ResourceBooking $booking, array $input, ?Admin $admin, bool $preview = false): array
    {
        return DB::transaction(function () use ($booking, $input, $admin, $preview) {
            $this->lockOpen($booking);

            if (PaymentCharge::query()->where('booking_id', $booking->id)->where('state', '!=', PaymentCharge::CANCELLED)->exists()) {
                throw new EventConflictException(__('payments.errors.plan_exists'), 'plan_exists');
            }

            $lines = $this->builder->lines($input);

            if (! $preview) {
                foreach ($lines as $line) {
                    $this->insert($booking, $line['description'], $line['amount'], $line['due_on'], $admin);
                }
            }

            return $lines;
        });
    }

    private function insert(ResourceBooking $booking, string $description, string $amount, ?string $dueOn, ?Admin $admin): PaymentCharge
    {
        $position = PaymentCharge::query()->where('booking_id', $booking->id)->max('position');

        return PaymentCharge::create([
            'booking_id' => $booking->id,
            'description' => trim($description),
            'amount' => $amount,
            'currency' => EventCharges::tenantCurrency(),
            'due_on' => $dueOn,
            'state' => PaymentCharge::PENDING,
            'position' => $position === null ? 0 : (int) $position + 1,
            'created_by_admin_id' => $admin?->id,
        ]);
    }

    /** The event's row, locked: two staff adding at once get consecutive positions, and one plan. */
    private function lockOpen(ResourceBooking $booking): void
    {
        ResourceBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
        $this->access->assertOpen($booking);
    }

    private function lock(PaymentCharge $charge): PaymentCharge
    {
        return PaymentCharge::query()->with('booking')->whereKey($charge->id)->lockForUpdate()->firstOrFail();
    }

    private function assertPending(PaymentCharge $charge): void
    {
        if ($charge->state !== PaymentCharge::PENDING) {
            throw new EventConflictException(__('payments.errors.charge_closed'), 'charge_closed', ['state' => $charge->state]);
        }
    }
}
