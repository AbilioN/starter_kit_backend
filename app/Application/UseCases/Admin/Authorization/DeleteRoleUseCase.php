<?php

namespace App\Application\UseCases\Admin\Authorization;

use App\Domain\Exceptions\ProtectedRecordException;
use App\Domain\Repositories\RoleRepositoryInterface;

class DeleteRoleUseCase
{
    /** The role the product grants every permission to, and finds by this slug. */
    public const SUPER_ADMIN_SLUG = 'super-admin';

    public function __construct(
        private RoleRepositoryInterface $roleRepository
    ) {}

    /**
     * Deleting the super-admin role would leave everyone who holds only that
     * role with no access at all, and the seeders that keep it holding every
     * permission would have nothing to update.
     */
    public function execute(string $id): void
    {
        if ($this->roleRepository->findById($id)?->slug === self::SUPER_ADMIN_SLUG) {
            throw new ProtectedRecordException(__('protected_records.super_admin_role_delete'));
        }

        $this->roleRepository->delete($id);
    }
}
