<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menus (root docs/30 §4.7): `menu-manage` writes the tenant's menu
 * catalogue. Choosing an event's menu follows the event's own rights
 * (EventAccess), as its guests and plan do.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** Mirrors Database\Seeders\PermissionSeeder's shape. */
    private const PERMISSIONS = [
        [
            'slug' => 'menu-manage',
            'name' => 'Manage Menus',
            'description' => 'Allows creating, changing and retiring the menus offered to clients',
            'resource' => 'menu',
            'action' => 'manage',
            'route' => 'menu/manage',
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
