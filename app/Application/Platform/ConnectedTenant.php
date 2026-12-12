<?php

namespace App\Application\Platform;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * The tenant whose database the `tenant` connection points at, read fresh
 * from the landlord.
 *
 * A request binds `currentTenant`; a queued job or a command run through
 * RunForEachTenantUseCase only knows which database it is connected to. The
 * binding is trusted only when it names that same database: a long-lived
 * worker can carry one over from an earlier tenant.
 */
class ConnectedTenant
{
    public function get(): ?Tenant
    {
        $database = DB::connection('tenant')->getDatabaseName();

        if (app()->bound('currentTenant')) {
            $bound = app('currentTenant');

            if ($bound instanceof Tenant && $bound->database_name === $database) {
                // Re-read: the bound copy predates a branding change made since.
                return Tenant::on('landlord')->find($bound->id) ?? $bound;
            }
        }

        return Tenant::on('landlord')->where('database_name', $database)->first();
    }
}
