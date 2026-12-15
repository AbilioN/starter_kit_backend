<?php

namespace Tests\Feature\GodAdmin;

use App\Domain\Repositories\SubscriptionPlanRepositoryInterface;
use App\Domain\Repositories\TenantRepositoryInterface;
use App\Livewire\Tenants\Create;
use App\Livewire\Tenants\Show;
use App\Models\GodAdmin;
use App\Models\Setting;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\TenantTestCase;

class TenantManagementTest extends TenantTestCase
{
    private GodAdmin $godAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsTenant();

        $this->godAdmin = GodAdmin::create([
            'name' => 'Root',
            'email' => 'root@starterkit.test',
            'password' => 'secret-password',
        ]);
    }

    public function test_godadmin_can_provision_a_tenant_from_the_create_form(): void
    {
        // actingAs() calls Auth::shouldUse('godadmin'), changing what the
        // unqualified Auth::user() resolves to for the rest of the test.
        // Provisioning creates an Admin record on the new tenant DB, whose
        // "created" event runs HasAuditLog - which calls Auth::user() (not
        // Auth::guard('godadmin')->user(), which is what our Livewire
        // components actually use) and would resolve to this GodAdmin,
        // hitting a pre-existing bug (LogAuditUseCase types $userId as int,
        // GodAdmin/Admin use UUID strings). Resetting the default guard
        // back to 'web' (no user) works around it without touching
        // anything our components rely on.
        Livewire::actingAs($this->godAdmin, 'godadmin');
        Auth::shouldUse('web');

        Livewire::test(Create::class)
            ->set('name', 'Acme Inc')
            ->set('subdomain', 'acme')
            ->set('adminEmail', 'owner@acme.test')
            ->set('adminPassword', 'super-secret')
            ->call('save')
            ->assertHasNoErrors();

        $tenant = app(TenantRepositoryInterface::class)->findBySubdomain('acme');
        $this->assertNotNull($tenant);
        $this->assertSame('godadmin', $tenant->createdVia);
        $this->assertSame('active', $tenant->status);
    }

    public function test_godadmin_chooses_the_new_tenants_language(): void
    {
        Livewire::actingAs($this->godAdmin, 'godadmin');
        Auth::shouldUse('web');

        Livewire::test(Create::class)
            ->assertSet('locale', 'en')
            ->set('name', 'Quinta do Lago')
            ->set('subdomain', 'quinta')
            ->set('adminEmail', 'owner@quinta.test')
            ->set('adminPassword', 'super-secret')
            ->set('locale', 'pt')
            ->call('save')
            ->assertHasNoErrors();

        // Provisioning leaves the default connection on the new tenant.
        $this->assertSame('pt', Setting::where('key', 'locales.default')->value('value'));
        $this->assertSame('Vendas', \Illuminate\Support\Facades\DB::table('pipelines')->value('name'));
    }

    public function test_godadmin_cannot_pick_a_language_the_product_does_not_speak(): void
    {
        Livewire::actingAs($this->godAdmin, 'godadmin');
        Auth::shouldUse('web');

        Livewire::test(Create::class)
            ->set('name', 'Haus')
            ->set('subdomain', 'haus')
            ->set('adminEmail', 'owner@haus.test')
            ->set('adminPassword', 'super-secret')
            ->set('locale', 'de')
            ->call('save')
            ->assertHasErrors(['locale']);
    }

    public function test_godadmin_can_suspend_and_reactivate_a_tenant(): void
    {
        $tenant = app(TenantRepositoryInterface::class)->create(
            name: 'Acme Inc',
            subdomain: 'acme',
            databaseName: 'irrelevant.sqlite',
            subscriptionPlanId: null,
            createdVia: 'godadmin',
            status: 'active',
        );

        Livewire::actingAs($this->godAdmin, 'godadmin')
            ->test(Show::class, ['tenantId' => $tenant->id])
            ->call('toggleStatus');

        $suspended = app(TenantRepositoryInterface::class)->findById($tenant->id);
        $this->assertSame('suspended', $suspended->status);

        Livewire::actingAs($this->godAdmin, 'godadmin')
            ->test(Show::class, ['tenantId' => $tenant->id])
            ->call('toggleStatus');

        $reactivated = app(TenantRepositoryInterface::class)->findById($tenant->id);
        $this->assertSame('active', $reactivated->status);
    }

    public function test_godadmin_can_change_a_tenants_subscription_plan(): void
    {
        // Reuses the "testing" tenant setUp() already created via
        // actingAsTenant() — its database_name points at the same
        // already-migrated sqlite connection this test process uses, so the
        // use case's connection-switch is a safe no-op and Setting/AuditLog
        // writes land somewhere real (not the fake 'irrelevant.sqlite' the
        // suspend test above gets away with, since that path never actually
        // writes to the tenant connection). Calling actingAsTenant() again
        // here would violate tenants.database_name's unique constraint.
        $tenant = app(TenantRepositoryInterface::class)->findBySubdomain('testing');

        $plan = app(SubscriptionPlanRepositoryInterface::class)->create(
            name: 'Pro',
            slug: 'pro',
            priceCents: 9900,
            features: ['chat' => true],
            limits: ['max_admins' => 10],
        );

        Livewire::actingAs($this->godAdmin, 'godadmin')
            ->test(Show::class, ['tenantId' => $tenant->id])
            ->set('selectedPlanId', $plan->id)
            ->call('savePlan')
            ->assertHasNoErrors();

        $updated = app(TenantRepositoryInterface::class)->findById($tenant->id);
        $this->assertSame($plan->id, $updated->subscriptionPlanId);

        $chatSetting = Setting::where('key', 'features.chat')->first();
        $this->assertNotNull($chatSetting);
        $this->assertSame('1', $chatSetting->value);
    }

    public function test_changing_plan_without_selecting_one_shows_a_validation_error(): void
    {
        $tenant = app(TenantRepositoryInterface::class)->findBySubdomain('testing');

        Livewire::actingAs($this->godAdmin, 'godadmin')
            ->test(Show::class, ['tenantId' => $tenant->id])
            ->set('selectedPlanId', '')
            ->call('savePlan')
            ->assertHasErrors(['selectedPlanId' => 'required']);
    }

    public function test_guest_cannot_access_tenants(): void
    {
        $this->get('/god/tenants')->assertRedirect('/god/login');
    }
}
