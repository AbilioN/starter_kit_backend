<?php

namespace App\Console\Commands;

use App\Application\UseCases\Tenant\ProvisionTenantUseCase;
use App\Domain\Repositories\SubscriptionPlanRepositoryInterface;
use App\Domain\Repositories\TenantRepositoryInterface;
use App\Domain\Services\TenantProvisioningServiceInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gives the end-to-end test tenant a fresh database, so the admin panel's
 * browser tests (starter_kit_nuxt_admin/tests/e2e) always start from what a
 * newly provisioned tenant has, and never touch anyone's real data.
 *
 * The first run provisions the tenant through ProvisionTenantUseCase like any
 * other. Later runs keep its landlord row (and with it its payments and
 * backup history, which a deleted tenant would leave dangling) and build a
 * NEW database through the same initialization steps, flip
 * `tenants.database_name`, then drop the old one. That is backup:restore's
 * stance, and it has the same side effect worth having: the tenant's cache
 * keys carry the database name (TenantCacheKey), so the fresh database starts
 * with a cold cache instead of settings cached from the previous run.
 *
 * Refuses to run outside the local and testing environments, and only ever
 * acts on the one subdomain below: it drops a database, and there is no
 * argument that could point it at another tenant.
 */
class ResetE2eTenantCommand extends Command
{
    public const SUBDOMAIN = 'e2e';

    public const OWNER_EMAIL = 'owner@e2e.test';

    public const OWNER_PASSWORD = 'password123';

    /** The plan with every feature the panel shows (AI, files, backups). */
    private const PLAN_SLUG = 'pro';

    protected $signature = 'e2e:reset-tenant';

    protected $description = 'Give the end-to-end test tenant ("e2e") a fresh database (local and testing only)';

    public function handle(
        ProvisionTenantUseCase $provision,
        TenantRepositoryInterface $tenants,
        TenantProvisioningServiceInterface $provisioning,
        SubscriptionPlanRepositoryInterface $plans,
    ): int {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('e2e:reset-tenant drops a database and only runs in the local and testing environments.');

            return self::FAILURE;
        }

        $tenant = $tenants->findBySubdomain(self::SUBDOMAIN);

        if ($tenant === null) {
            $plan = $plans->findBySlug(self::PLAN_SLUG);

            if ($plan === null) {
                $this->warn("No '".self::PLAN_SLUG."' plan: the tenant gets no plan, so plan-gated features stay off.");
            }

            $tenant = $provision->execute(
                name: 'E2E',
                subdomain: self::SUBDOMAIN,
                subscriptionPlanId: $plan?->id,
                createdVia: 'godadmin',
                adminEmail: self::OWNER_EMAIL,
                adminPassword: self::OWNER_PASSWORD,
            );

            $this->info("Provisioned the e2e tenant: database={$tenant->databaseName}");
            $this->call('e2e:unlist');

            return self::SUCCESS;
        }

        $old = $tenant->databaseName;
        $new = $this->freshDatabaseName();

        $provisioning->createDatabase($new);
        $provision->initializeDatabase($tenant, $new, self::OWNER_EMAIL, self::OWNER_PASSWORD);
        $tenants->update(id: $tenant->id, databaseName: $new);
        $this->drop($old);

        $this->info("Reset the e2e tenant: database={$new}");

        // The platform keeps the business across resets: a suite that listed
        // it under a throwaway name must not leave it in a person's directory.
        $this->call('e2e:unlist');

        return self::SUCCESS;
    }

    private function freshDatabaseName(): string
    {
        if ($this->usesSqlite()) {
            return storage_path('app/sqlite/tenant-'.self::SUBDOMAIN.'-'.Str::random(8).'.sqlite');
        }

        return 'starter_kit_tenant_'.self::SUBDOMAIN.'_'.now()->format('ymdHis');
    }

    /**
     * Drops only a name this command (or provisioning, the first time) could
     * have given the e2e tenant. The name comes from the tenant's own row,
     * so this is a second check, kept because the act is irreversible.
     */
    private function drop(string $database): void
    {
        if ($this->usesSqlite()) {
            if (preg_match('/^tenant-'.self::SUBDOMAIN.'-[A-Za-z0-9]{8}\.sqlite$/', basename($database)) && is_file($database)) {
                unlink($database);
            }

            return;
        }

        if (! preg_match('/^starter_kit_tenant_'.self::SUBDOMAIN.'(_\d{12})?$/', $database)) {
            $this->warn("Left the old database '{$database}' alone: it does not look like the e2e tenant's.");

            return;
        }

        DB::connection('landlord')->statement("DROP DATABASE IF EXISTS `{$database}`");
    }

    private function usesSqlite(): bool
    {
        return config('database.connections.tenant.driver') === 'sqlite';
    }
}
