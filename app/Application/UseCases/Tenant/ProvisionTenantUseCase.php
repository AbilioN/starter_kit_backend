<?php

namespace App\Application\UseCases\Tenant;

use App\Application\UseCases\Landlord\RecordMockPaymentUseCase;
use App\Domain\Entities\Tenant;
use App\Domain\Repositories\SubscriptionPlanRepositoryInterface;
use App\Domain\Repositories\TenantRepositoryInterface;
use App\Domain\Services\TenantProvisioningServiceInterface;
use App\Models\Admin;
use App\Models\Setting;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\SystemTemplateSeeder;
use DomainException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProvisionTenantUseCase
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private SubscriptionPlanRepositoryInterface $subscriptionPlanRepository,
        private TenantProvisioningServiceInterface $provisioningService,
        private RecordMockPaymentUseCase $recordMockPayment,
        private SyncAgentProfilesForTenantUseCase $syncAgentProfiles,
    ) {}

    public function execute(
        string $name,
        string $subdomain,
        ?string $subscriptionPlanId,
        string $createdVia,
        string $adminEmail,
        string $adminPassword,
        ?string $adminName = null,
        ?string $themePrimaryColor = null,
        ?string $themeSecondaryColor = null,
        ?string $logoPath = null,
        ?string $locale = null,
    ): Tenant {
        if ($this->tenantRepository->findBySubdomain($subdomain)) {
            throw new DomainException("Subdomain '{$subdomain}' is already taken.");
        }

        $databaseName = $this->buildDatabaseName($subdomain);

        $this->provisioningService->createDatabase($databaseName);

        $tenant = $this->tenantRepository->create(
            name: $name,
            subdomain: $subdomain,
            databaseName: $databaseName,
            subscriptionPlanId: $subscriptionPlanId,
            createdVia: $createdVia,
            status: 'active',
        );

        if ($themePrimaryColor || $themeSecondaryColor || $logoPath) {
            $tenant = $this->tenantRepository->update(
                id: $tenant->id,
                themePrimaryColor: $themePrimaryColor,
                themeSecondaryColor: $themeSecondaryColor,
                logoPath: $logoPath,
            );
        }

        $this->initializeDatabase($tenant, $databaseName, $adminEmail, $adminPassword, $adminName, $locale);

        if ($subscriptionPlanId) {
            $this->recordMockPayment->execute($tenant->id, $subscriptionPlanId, trigger: 'signup');
        }

        return $tenant;
    }

    /**
     * Brings an empty database to what a new tenant starts with: schema,
     * roles and permissions, system e-mails, settings, the owner, and what
     * the tenant's plan grants. It does not touch the landlord.
     *
     * Public for one other caller, `e2e:reset-tenant`, which builds a fresh
     * database for an existing test tenant. A copy of these steps there would
     * drift from provisioning, and the end-to-end tests would stop testing
     * what a real tenant gets (a seeder bug of exactly that kind was found on
     * 2026-12-08).
     */
    public function initializeDatabase(
        Tenant $tenant,
        string $databaseName,
        string $adminEmail,
        string $adminPassword,
        ?string $adminName = null,
        ?string $locale = null,
    ): void {
        $locale = $this->resolveLocale($locale);
        $this->pointTenantConnectionAt($databaseName);

        // The migrations insert the rows a tenant starts with (the default
        // pipeline and its stages, today), and they name them with __(). So
        // they run in the tenant's language: a Portuguese venue's first
        // pipeline is "Vendas", not "Sales". The request's own locale is put
        // back afterwards, because whoever called this keeps running.
        $previousLocale = App::getLocale();
        App::setLocale($locale);
        try {
            Artisan::call('migrate', [
                '--database' => 'tenant',
                '--path' => 'database/migrations/tenant',
                '--force' => true,
            ]);
        } finally {
            App::setLocale($previousLocale);
        }

        (new RoleSeeder)->run();
        (new PermissionSeeder)->run();
        // Without this, the roles the two seeders above just created carry no
        // permissions at all — see RolePermissionSeeder.
        (new RolePermissionSeeder)->run();
        (new SystemTemplateSeeder)->run();
        // Platform defaults (app.*, email.*, storage.*, locales.*). Must come
        // BEFORE the plan-derived settings below, which overwrite the
        // features.*/limits.* subset with what the tenant is actually paying
        // for.
        (new SettingSeeder)->run();

        // SettingSeeder writes the platform default; the tenant's own
        // language replaces it, so e-mails and API answers match the words
        // the migrations just seeded.
        Setting::updateOrCreate(['key' => 'locales.default'], ['value' => $locale]);

        Admin::create([
            'name' => $adminName ?? "{$tenant->name} Owner",
            'email' => $adminEmail,
            'password' => $adminPassword,
            'is_active' => true,
            'is_super_admin' => true,
            'is_tenant_owner' => true,
        ]);

        if ($tenant->subscriptionPlanId) {
            $this->seedFeaturesFromPlan($tenant->subscriptionPlanId);
            $this->seedLimitsFromPlan($tenant->subscriptionPlanId);
            $this->syncAgentProfiles->execute($tenant->subscriptionPlanId);
        }
    }

    /**
     * The tenant's language: the one asked for when it is one the product
     * speaks, otherwise the application default. Never an error — a tenant
     * provisioned in the default language can switch in Settings.
     */
    private function resolveLocale(?string $locale): string
    {
        $available = config('app.available_locales', []);

        return in_array($locale, $available, true) ? $locale : config('app.locale');
    }

    private function buildDatabaseName(string $subdomain): string
    {
        $slug = str_replace('-', '_', $subdomain);

        if (config('database.connections.tenant.driver') === 'sqlite') {
            return storage_path("app/sqlite/tenant-{$subdomain}-".Str::random(8).'.sqlite');
        }

        return "starter_kit_tenant_{$slug}";
    }

    private function pointTenantConnectionAt(string $databaseName): void
    {
        config(['database.connections.tenant.database' => $databaseName]);
        config(['database.default' => 'tenant']);
        DB::purge('tenant');
    }

    private function seedFeaturesFromPlan(string $subscriptionPlanId): void
    {
        $plan = $this->subscriptionPlanRepository->findById($subscriptionPlanId);

        if (! $plan) {
            return;
        }

        foreach ($plan->features as $key => $value) {
            // updateOrCreate, not create: SettingSeeder has already written a
            // platform default for several of these keys, and settings.key is
            // unique — create() would abort provisioning outright. The plan
            // winning over the default is the intended precedence anyway.
            Setting::updateOrCreate(
                ['key' => "features.{$key}"],
                [
                    'value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value,
                    'type' => is_bool($value) ? 'boolean' : 'string',
                    'group' => 'features',
                    'label' => Str::headline($key),
                ],
            );
        }
    }

    private function seedLimitsFromPlan(string $subscriptionPlanId): void
    {
        $plan = $this->subscriptionPlanRepository->findById($subscriptionPlanId);

        if (! $plan) {
            return;
        }

        foreach ($plan->limits as $key => $value) {
            // null = unlimited (e.g. max_storage_mb) - skip creating the
            // setting row entirely rather than storing an empty/zero value,
            // since enforcement code (UploadFileUseCase et al.) already
            // treats "no such setting" as no cap.
            if ($value === null) {
                continue;
            }

            Setting::updateOrCreate(
                ['key' => "limits.{$key}"],
                [
                    'value' => (string) $value,
                    'type' => 'integer',
                    'group' => 'limits',
                    'label' => Str::headline($key),
                ],
            );
        }
    }
}
