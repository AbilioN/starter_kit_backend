<?php

namespace App\Application\UseCases\Admin\Authorization;

use App\Domain\Entities\Role;
use App\Domain\Exceptions\ProtectedRecordException;
use App\Domain\Repositories\RoleRepositoryInterface;
use Illuminate\Support\Str;

class UpdateRoleUseCase
{
    public function __construct(
        private RoleRepositoryInterface $roleRepository
    ) {}

    /**
     * The slug follows the name. For the super-admin role that would change
     * the slug the product finds it by, and a renamed super-admin role could
     * then be deleted: so its name stays, and its description can change.
     */
    public function execute(string $id, string $name, string $description): Role
    {
        $slug = Str::slug($name);
        $current = $this->roleRepository->findById($id);

        if ($current?->slug === DeleteRoleUseCase::SUPER_ADMIN_SLUG && $slug !== $current->slug) {
            throw new ProtectedRecordException(__('protected_records.super_admin_role_rename'));
        }

        return $this->roleRepository->update($id, $slug, $name, $description);
    }
}
