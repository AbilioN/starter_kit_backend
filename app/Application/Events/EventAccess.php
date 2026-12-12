<?php

namespace App\Application\Events;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\CheckAdminPermissionUseCase;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Domain\Exceptions\EventConflictException;
use App\Models\Admin;
use App\Models\Deal;
use App\Models\ResourceBooking;

/**
 * Who may see, change and sell an event (root docs/28 §10 and §14).
 *
 * - An event booked for a deal follows the deal: `deal-read` on a readable
 *   deal to see it, `deal-update` on a readable deal to change it. The row
 *   rule is the deal's (ProjectCustomFieldsUseCase), never a second copy.
 * - The tenant's own event (no deal) needs `event-read` to see it and
 *   `event-manage` to change it.
 * - Selling needs `seat-sell` on an event the person may see.
 *
 * The overlap check never goes through here: a date taken by a deal you may
 * not read is still taken (§3.2).
 */
class EventAccess
{
    public function __construct(
        private CheckAdminPermissionUseCase $permissions,
        private FieldViewerFactory $viewers,
        private ProjectCustomFieldsUseCase $fields,
    ) {}

    public function canView(Admin $admin, ResourceBooking $booking): bool
    {
        if ($booking->deal_id === null) {
            return $this->any($admin, ['event-read', 'event-manage', 'seat-sell']);
        }

        return $this->has($admin, 'deal-read') && $this->dealReadable($admin, $booking->deal);
    }

    public function canEdit(Admin $admin, ResourceBooking $booking): bool
    {
        if ($booking->deal_id === null) {
            return $this->has($admin, 'event-manage');
        }

        return $this->has($admin, 'deal-update') && $this->dealReadable($admin, $booking->deal);
    }

    public function canSell(Admin $admin, ResourceBooking $booking): bool
    {
        return $this->has($admin, 'seat-sell') && $this->canView($admin, $booking);
    }

    /** May this person book a date for this deal, or (null) for the tenant itself? */
    public function canBookFor(Admin $admin, ?Deal $deal): bool
    {
        return $deal === null
            ? $this->has($admin, 'event-manage')
            : $this->has($admin, 'deal-update') && $this->dealReadable($admin, $deal);
    }

    public function assertView(Admin $admin, ResourceBooking $booking): void
    {
        $this->canView($admin, $booking) || throw new AuthorizationException(__('events.not_readable'));
    }

    public function assertEdit(Admin $admin, ResourceBooking $booking): void
    {
        $this->canEdit($admin, $booking) || throw new AuthorizationException(__('events.not_editable'));
    }

    /**
     * A released booking (released on purpose, or a hold past its expiry,
     * whether or not bookings:expire-holds has caught up) is history: its
     * plan, guests and prices are read, never changed. Existing sales can
     * still be marked paid or cancelled, so none is ever trapped.
     */
    public function assertOpen(ResourceBooking $booking): void
    {
        if ($booking->effectiveState() === ResourceBooking::RELEASED) {
            throw new EventConflictException(__('events.booking_released'), 'released');
        }
    }

    public function assertSell(Admin $admin, ResourceBooking $booking): void
    {
        $this->canSell($admin, $booking) || throw new AuthorizationException(__('events.not_sellable'));
    }

    public function dealReadable(Admin $admin, ?Deal $deal): bool
    {
        return $deal !== null && $this->fields->readable('deals', $deal, $this->viewers->forAdmin($admin));
    }

    public function has(Admin $admin, string $slug): bool
    {
        return $this->permissions->execute(AdminFactory::createFromModel($admin), $slug);
    }

    /** @param array<int, string> $slugs */
    public function any(Admin $admin, array $slugs): bool
    {
        return $this->permissions->executeAny(AdminFactory::createFromModel($admin), $slugs);
    }
}
