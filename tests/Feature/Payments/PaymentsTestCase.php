<?php

namespace Tests\Feature\Payments;

use App\Models\Admin;
use App\Models\Deal;
use App\Models\ResourceBooking;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Menus\MenusTestCase;

/**
 * Simulated payments (root docs/31 §4): a client's event with the payments
 * module on, and staff who may change its charges.
 */
abstract class PaymentsTestCase extends MenusTestCase
{
    /** Staff who may change a deal's event and its charges. */
    protected function cashier(string $role = 'cashier'): Admin
    {
        $admin = $this->adminWith([
            'deal-read', 'deal-read-all', 'deal-update', 'event-read', 'event-manage',
            'payment-manage', 'contact-read', 'contact-read-all',
        ], $role);
        Sanctum::actingAs($admin);

        return $admin;
    }

    protected function paymentsOn(Deal $deal, bool $on = true): void
    {
        $pipeline = $deal->pipeline->refresh();
        $pipeline->update(['portal_modules' => [...\App\Application\Portal\PortalModules::ofPipeline($pipeline), 'payments' => $on]]);
    }

    /**
     * A client, their event, the payments module on.
     *
     * @return array{0: \App\Models\Contact, 1: Deal, 2: string, 3: ResourceBooking}
     */
    protected function payingClient(string $name = 'Ana Lima', string $date = '2027-06-12'): array
    {
        [$contact, $deal, $account, $event] = $this->clientEvent($name, $date);
        $this->paymentsOn($deal);

        return [$contact, $deal, $account, $event];
    }

    /** A charge added through the API, as a cashier. @return array<string, mixed> */
    protected function addCharge(ResourceBooking $event, string $amount, ?string $dueOn = null, string $description = 'Deposit'): array
    {
        $before = auth()->guard('sanctum')->user();
        $this->cashier('cashier-'.uniqid());
        $charge = $this->postJson("/api/admin/events/{$event->id}/charges", ['description' => $description, 'amount' => $amount, 'due_on' => $dueOn])
            ->assertCreated()->json('data');

        if ($before !== null) {
            Sanctum::actingAs($before);
        }

        return $charge;
    }
}
