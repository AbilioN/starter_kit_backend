<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who may import and who may export (CRM roadmap Phase 3).
 *
 * Each is its own permission ON TOP of the host's own: importing users needs
 * `data-import` and `user-create`; exporting the agenda needs `data-export`
 * and `appointment-read`. Being allowed to open a list is not the same as
 * being allowed to carry a copy of it out of the product, and "treat every
 * export as a data-loss event" starts with deciding who can cause one.
 *
 * Granted to the full-access roles only, like `filter-preset-manage`.
 * Provisioning migrates before it seeds, so a new tenant's roles get both
 * from RolePermissionSeeder, which grants every permission in the table.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** Mirrors Database\Seeders\PermissionSeeder's shape. */
    private const PERMISSIONS = [
        [
            'slug' => 'data-import',
            'name' => 'Import Data',
            'description' => 'Allows importing records from a spreadsheet, and undoing an import',
            'resource' => 'data',
            'action' => 'import',
            'route' => 'data/import',
        ],
        [
            'slug' => 'data-export',
            'name' => 'Export Data',
            'description' => 'Allows exporting records to a password-protected file',
            'resource' => 'data',
            'action' => 'export',
            'route' => 'data/export',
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
