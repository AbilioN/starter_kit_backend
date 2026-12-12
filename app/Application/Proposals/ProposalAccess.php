<?php

namespace App\Application\Proposals;

use App\Application\Events\EventAccess;
use App\Domain\Exceptions\AuthorizationException;
use App\Models\Admin;
use App\Models\Deal;

/**
 * Who may read and change a deal's proposals (root docs/32 §5.3). Reading
 * follows the deal: `deal-read` on a readable deal. Changing needs
 * `proposal-manage` AND edit rights on the deal — `deal-update` on a
 * readable deal, the row rule being the deal's (EventAccess), never a
 * second copy.
 */
class ProposalAccess
{
    public function __construct(private EventAccess $access) {}

    public function canRead(Admin $admin, ?Deal $deal): bool
    {
        return $this->access->has($admin, 'deal-read') && $this->access->dealReadable($admin, $deal);
    }

    public function canManage(Admin $admin, ?Deal $deal): bool
    {
        return $this->access->has($admin, 'proposal-manage')
            && $this->access->has($admin, 'deal-update')
            && $this->access->dealReadable($admin, $deal);
    }

    public function assertRead(Admin $admin, ?Deal $deal): void
    {
        $this->canRead($admin, $deal) || throw new AuthorizationException(__('proposals.errors.not_readable'));
    }

    public function assertManage(Admin $admin, ?Deal $deal): void
    {
        $this->assertRead($admin, $deal);
        $this->canManage($admin, $deal) || throw new AuthorizationException(__('proposals.errors.not_allowed'));
    }

    public function mayList(Admin $admin): bool
    {
        return $this->access->has($admin, 'deal-read');
    }
}
