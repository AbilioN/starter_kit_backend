<?php

namespace App\Application\AgentActions;

use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Models\Role;

/** A role by slug or by name, case-insensitively; a miss lists the roles that exist. */
trait FindsRoles
{
    protected function findRole(string $wanted): Role
    {
        $role = Role::where('slug', $wanted)->first()
            ?? Role::whereRaw('lower(name) = ?', [mb_strtolower($wanted)])->first();

        if ($role === null) {
            $known = Role::orderBy('name')->limit(30)->pluck('slug')->implode(', ');
            throw AgentToolFailure::validation(
                "There is no role \"{$wanted}\". Existing roles: {$known}. "
                .'If you just proposed it, the person has to confirm that card first.'
            );
        }

        return $role;
    }
}
