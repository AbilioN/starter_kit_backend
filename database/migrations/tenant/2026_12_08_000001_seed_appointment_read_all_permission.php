<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The permission that lifts the agenda's ethical wall (CRM roadmap 2.1).
 *
 * The rule: each person reads the appointments they are responsible for, and
 * whoever holds `appointment-read-all` reads them all. Everybody else still
 * SEES a colleague's appointment in the list — when, what kind, at which
 * stage — with its contents replaced. See AppointmentsHost::ownsRow().
 *
 * ## Granted to every role that could already read the agenda
 *
 * On a live tenant the alternative is a migration that silently empties every
 * non-owner's agenda overnight, for a rule nobody there has chosen yet. So the
 * upgrade changes nothing anyone can see: the full-access roles and every role
 * holding `appointment-read` keep reading everything, and a tenant restricts a
 * role by unticking this one permission.
 *
 * A role created AFTER this runs starts without it. Restricted is the default
 * for anything new; full visibility is what somebody has to decide to give.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** Mirrors Database\Seeders\PermissionSeeder's shape. */
    private const PERMISSION = [
        'slug' => 'appointment-read-all',
        'name' => 'View Everyone\'s Appointments',
        'description' => 'Allows reading every appointment in full. Without it, an admin reads the appointments they are responsible for, and sees the others in the agenda with their details hidden',
        'resource' => 'appointment',
        'action' => 'read-all',
        'route' => 'appointment/read-all',
    ];

    /** Matches RolePermissionSeeder::FULL_ACCESS_ROLES. */
    private const FULL_ACCESS_ROLES = ['super-admin', 'admin'];

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $now = now();

        $permissionId = $db->table('permissions')->where('slug', self::PERMISSION['slug'])->value('id');

        if ($permissionId === null) {
            $permissionId = (string) Str::uuid();

            $db->table('permissions')->insert([
                'id' => $permissionId,
                ...self::PERMISSION,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $readId = $db->table('permissions')->where('slug', 'appointment-read')->value('id');

        $roleIds = $db->table('roles')
            ->whereIn('slug', self::FULL_ACCESS_ROLES)
            ->pluck('id')
            ->merge($readId === null ? [] : $db->table('role_permissions')
                ->where('permission_id', $readId)
                ->pluck('role_id'))
            ->unique()
            ->values();

        foreach ($roleIds as $roleId) {
            $alreadyGranted = $db->table('role_permissions')
                ->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->exists();

            if ($alreadyGranted) {
                continue;
            }

            // role_permissions uses an auto-increment id() and carries its own
            // is_active flag — it is not shaped like the uuid tables around it.
            $db->table('role_permissions')->insert([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        $ids = $db->table('permissions')->where('slug', self::PERMISSION['slug'])->pluck('id');

        $db->table('role_permissions')->whereIn('permission_id', $ids)->delete();
        $db->table('permissions')->whereIn('id', $ids)->delete();
    }
};
