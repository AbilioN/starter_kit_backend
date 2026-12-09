<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Contacts, deals and pipelines (root `docs/27-contacts-deals-and-the-platform.md`).
 *
 * The same five-verb shape as the agenda's: `*-read-all` lifts the row rule
 * (a person reads what is assigned to them, or unassigned and created by
 * them), exactly as `appointment-read-all` does. `pipeline-manage` is
 * configuration — renaming the stages everyone works in — and is kept apart
 * from `deal-update`, like `appointment-manage`.
 *
 * Activities have no slugs of their own: reading a contact's timeline needs
 * `contact-read`, logging on it needs `contact-update`.
 *
 * Granted to the full-access roles only. Provisioning migrates before it
 * seeds, so a new tenant's roles get them from RolePermissionSeeder.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** Mirrors Database\Seeders\PermissionSeeder's shape. */
    private const PERMISSIONS = [
        [
            'slug' => 'contact-create',
            'name' => 'Create Contacts',
            'description' => 'Allows creating contacts',
            'resource' => 'contact',
            'action' => 'create',
            'route' => 'contact/create',
        ],
        [
            'slug' => 'contact-read',
            'name' => 'Read Contacts',
            'description' => 'Allows viewing contacts assigned to oneself or created by oneself',
            'resource' => 'contact',
            'action' => 'read',
            'route' => 'contact/read',
        ],
        [
            'slug' => 'contact-update',
            'name' => 'Update Contacts',
            'description' => 'Allows editing contacts',
            'resource' => 'contact',
            'action' => 'update',
            'route' => 'contact/update',
        ],
        [
            'slug' => 'contact-delete',
            'name' => 'Delete Contacts',
            'description' => 'Allows deleting contacts',
            'resource' => 'contact',
            'action' => 'delete',
            'route' => 'contact/delete',
        ],
        [
            'slug' => 'contact-read-all',
            'name' => 'Read All Contacts',
            'description' => 'Allows viewing every contact, whoever it is assigned to',
            'resource' => 'contact',
            'action' => 'read-all',
            'route' => 'contact/read-all',
        ],
        [
            'slug' => 'deal-create',
            'name' => 'Create Deals',
            'description' => 'Allows creating deals',
            'resource' => 'deal',
            'action' => 'create',
            'route' => 'deal/create',
        ],
        [
            'slug' => 'deal-read',
            'name' => 'Read Deals',
            'description' => 'Allows viewing deals assigned to oneself or created by oneself',
            'resource' => 'deal',
            'action' => 'read',
            'route' => 'deal/read',
        ],
        [
            'slug' => 'deal-update',
            'name' => 'Update Deals',
            'description' => 'Allows editing deals',
            'resource' => 'deal',
            'action' => 'update',
            'route' => 'deal/update',
        ],
        [
            'slug' => 'deal-delete',
            'name' => 'Delete Deals',
            'description' => 'Allows deleting deals',
            'resource' => 'deal',
            'action' => 'delete',
            'route' => 'deal/delete',
        ],
        [
            'slug' => 'deal-read-all',
            'name' => 'Read All Deals',
            'description' => 'Allows viewing every deal, whoever it is assigned to',
            'resource' => 'deal',
            'action' => 'read-all',
            'route' => 'deal/read-all',
        ],
        [
            'slug' => 'pipeline-manage',
            'name' => 'Manage Pipelines',
            'description' => 'Allows creating, renaming, reordering and retiring pipelines and their stages',
            'resource' => 'pipeline',
            'action' => 'manage',
            'route' => 'pipeline/manage',
        ],
    ];

    /** Matches RolePermissionSeeder::FULL_ACCESS_ROLES. */
    private const FULL_ACCESS_ROLES = ['super-admin', 'admin'];

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $now = now();

        foreach (self::PERMISSIONS as $permission) {
            $permissionId = $db->table('permissions')->where('slug', $permission['slug'])->value('id');

            if ($permissionId === null) {
                $permissionId = (string) Str::uuid();

                $db->table('permissions')->insert([
                    'id' => $permissionId,
                    ...$permission,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            foreach ($db->table('roles')->whereIn('slug', self::FULL_ACCESS_ROLES)->pluck('id') as $roleId) {
                $alreadyGranted = $db->table('role_permissions')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->exists();

                if ($alreadyGranted) {
                    continue;
                }

                $db->table('role_permissions')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        $ids = $db->table('permissions')
            ->whereIn('slug', array_column(self::PERMISSIONS, 'slug'))
            ->pluck('id');

        $db->table('role_permissions')->whereIn('permission_id', $ids)->delete();
        $db->table('permissions')->whereIn('id', $ids)->delete();
    }
};
