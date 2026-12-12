<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Events on a space (root `docs/28` §10 and §14).
 *
 * An event booked for a deal follows the deal: `deal-read` on a readable deal
 * to see it, `deal-update` to change it, as the doc says. These slugs are
 * for what has no deal behind it — the tenant's own events (a show, a gala)
 * — and for the box office:
 *  - `event-read` / `event-manage`: see, and create or change, own events;
 *  - `seat-sell`: sell seats, mark a sale paid, cancel one. Kept apart from
 *    `event-manage` because selling at a desk is not redrawing the hall.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** Mirrors Database\Seeders\PermissionSeeder's shape. */
    private const PERMISSIONS = [
        [
            'slug' => 'event-read',
            'name' => 'Read Events',
            'description' => 'Allows viewing the tenant\'s own events and the events calendar',
            'resource' => 'event',
            'action' => 'read',
            'route' => 'event/read',
        ],
        [
            'slug' => 'event-manage',
            'name' => 'Manage Events',
            'description' => 'Allows booking spaces for the tenant\'s own events, and editing their plans, guests and prices',
            'resource' => 'event',
            'action' => 'manage',
            'route' => 'event/manage',
        ],
        [
            'slug' => 'seat-sell',
            'name' => 'Sell Seats',
            'description' => 'Allows selling seats of an event, marking sales paid and cancelling them',
            'resource' => 'seat',
            'action' => 'sell',
            'route' => 'seat/sell',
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
