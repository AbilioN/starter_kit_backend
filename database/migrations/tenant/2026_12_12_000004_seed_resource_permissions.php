<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spaces and floor plans (root `docs/28` §10).
 *
 * `resource-read` covers seeing resources, their structures, layouts and the
 * element catalogue; `resource-manage` covers drawing and changing them. The
 * events built on a space (bookings, event plans, guests, seat sales) follow
 * their deal's permissions instead, so these two are configuration only.
 *
 * Granted to the full-access roles only, like the CRM's.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** Mirrors Database\Seeders\PermissionSeeder's shape. */
    private const PERMISSIONS = [
        [
            'slug' => 'resource-read',
            'name' => 'Read Resources',
            'description' => 'Allows viewing spaces, their floor plans and the element catalogue',
            'resource' => 'resource',
            'action' => 'read',
            'route' => 'resource/read',
        ],
        [
            'slug' => 'resource-manage',
            'name' => 'Manage Resources',
            'description' => 'Allows creating spaces, drawing their structure and layouts, and editing the element catalogue',
            'resource' => 'resource',
            'action' => 'manage',
            'route' => 'resource/manage',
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
