<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The permission that lets a tenant own its own agenda vocabulary.
 *
 * `appointment_types` and `appointment_statuses` are described everywhere as
 * the tenant's words — `docs/06-tenant-defined-fields.md` §1 uses them as the worked example of the line
 * running through a single ROW — and until now there was no controller, no
 * route and no screen for either. A seeder was the only writer, so a clinic
 * could not rename "Visit" to "Consulta" through the product it pays for.
 *
 * A separate slug from `appointment-create`/`update` on purpose. Booking a
 * visit and renaming the statuses everyone books into are different acts: a
 * dispatcher does the first all day and should not be able to do the second.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** Mirrors Database\Seeders\PermissionSeeder's shape. */
    private const PERMISSIONS = [
        [
            'slug' => 'appointment-manage',
            'name' => 'Manage Agenda Vocabulary',
            'description' => 'Allows creating and renaming appointment types and statuses, and choosing which of them count as confirmed or final',
            'resource' => 'appointment',
            'action' => 'manage',
            'route' => 'appointment/manage',
        ],
    ];

    /** Matches RolePermissionSeeder::FULL_ACCESS_ROLES. */
    private const FULL_ACCESS_ROLES = ['super-admin', 'admin'];

    public function up(): void
    {
        $connection = $this->getConnection();
        $now = now();
        $ids = [];

        foreach (self::PERMISSIONS as $permission) {
            $existing = DB::connection($connection)->table('permissions')
                ->where('slug', $permission['slug'])
                ->value('id');

            if ($existing !== null) {
                $ids[] = $existing;

                continue;
            }

            $id = (string) Str::uuid();

            DB::connection($connection)->table('permissions')->insert([
                'id' => $id,
                ...$permission,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $ids[] = $id;
        }

        // Grant to the full-access roles, the way RolePermissionSeeder does.
        // Without this the rows exist and nobody holds them, which is the
        // "roles carrying zero permissions" bug that seeder was written for.
        foreach (self::FULL_ACCESS_ROLES as $slug) {
            $roleId = DB::connection($connection)->table('roles')->where('slug', $slug)->value('id');

            if ($roleId === null) {
                continue;
            }

            foreach ($ids as $permissionId) {
                $alreadyGranted = DB::connection($connection)->table('role_permissions')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->exists();

                if ($alreadyGranted) {
                    continue;
                }

                // role_permissions uses an auto-increment id() and carries its
                // own is_active flag — it is not shaped like the uuid tables
                // around it.
                DB::connection($connection)->table('role_permissions')->insert([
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
        $connection = $this->getConnection();

        $ids = DB::connection($connection)->table('permissions')
            ->whereIn('slug', array_column(self::PERMISSIONS, 'slug'))
            ->pluck('id');

        DB::connection($connection)->table('role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::connection($connection)->table('permissions')->whereIn('id', $ids)->delete();
    }
};
