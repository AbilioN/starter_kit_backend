<?php

namespace App\Application\AgentActions;

use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Models\Permission;
use Illuminate\Support\Collection;

/** Permission slugs as the model sends them, checked against the ones that exist. */
trait ResolvesPermissions
{
    /**
     * @return Collection<int, Permission> ordered by slug
     */
    protected function permissionsFor(mixed $slugs): Collection
    {
        $wanted = array_values(array_unique(array_filter(
            array_map(fn ($slug) => is_string($slug) ? trim($slug) : '', (array) ($slugs ?? [])),
        )));
        $permissions = Permission::whereIn('slug', $wanted)->orderBy('slug')->get();
        $unknown = array_diff($wanted, $permissions->pluck('slug')->all());

        if ($unknown !== []) {
            throw AgentToolFailure::validation(
                'Unknown permission slugs: '.implode(', ', $unknown).'. Call list_permissions for the valid ones.'
            );
        }

        return $permissions;
    }

    protected static function permissionLabel(Permission $permission): string
    {
        return $permission->name ?: $permission->slug;
    }
}
