<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who may publish a saved filter as a button for everyone (CRM roadmap 2.2).
 *
 * Anyone who can open a screen may save filters for themselves. Publishing one
 * changes the screen for the whole team, which is a different act — the same
 * line `appointment-manage` draws between booking into the vocabulary and
 * renaming it — so it is its own permission.
 *
 * Granted to the full-access roles only. A supervisor role gets it when a
 * tenant ticks it.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** Mirrors Database\Seeders\PermissionSeeder's shape. */
    private const PERMISSION = [
        'slug' => 'filter-preset-manage',
        'name' => 'Publish Shared Filters',
        'description' => 'Allows publishing a saved filter to everyone, and editing or removing the shared ones',
        'resource' => 'filter-preset',
        'action' => 'manage',
        'route' => 'filter-preset/manage',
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

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        $ids = $db->table('permissions')->where('slug', self::PERMISSION['slug'])->pluck('id');

        $db->table('role_permissions')->whereIn('permission_id', $ids)->delete();
        $db->table('permissions')->whereIn('id', $ids)->delete();
    }
};
