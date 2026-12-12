<?php

namespace Tests\Feature\Portal;

use App\Models\Admin;
use App\Models\Tenant;
use Laravel\Sanctum\Sanctum;

/**
 * The business in the platform's directory (root docs/29 §5.6): written in
 * the panel, published to the platform through the outbox, with the logo and
 * colour of the tenant's theme.
 */
class PublicProfileTest extends PortalTestCase
{
    private function theme(): void
    {
        Tenant::query()->where('subdomain', 'crm')->update([
            'theme_primary_color' => '#AA3366',
            'logo_path' => 'tenant-logos/crm.png',
        ]);
    }

    public function test_the_profile_is_read_with_setting_read_and_published_with_setting_update(): void
    {
        $this->theme();

        Sanctum::actingAs($this->adminWith(['contact-read']));
        $this->getJson('/api/admin/public-profile')->assertForbidden();

        Sanctum::actingAs($this->adminWith(['setting-read'], 'reader'));
        $this->getJson('/api/admin/public-profile')->assertOk()
            ->assertJsonPath('data.listed', false)
            ->assertJsonPath('data.name', 'Testing Tenant')
            ->assertJsonPath('data.primary_color', '#AA3366')
            ->assertJsonPath('data.logo_url', 'https://crm.crm.test/storage/tenant-logos/crm.png')
            ->assertJsonPath('data.kind_suggestions', ['weddings', 'corporate_events', 'concerts', 'venues', 'other'])
            ->assertJsonPath('data.published_at', null);
        $this->putJson('/api/admin/public-profile', ['listed' => true, 'name' => 'Quinta'])->assertForbidden();

        Sanctum::actingAs($this->adminWith(['setting-read', 'setting-update'], 'owner-ish'));
        $this->putJson('/api/admin/public-profile', ['listed' => true])->assertStatus(422)->assertJsonValidationErrors('name');

        $this->putJson('/api/admin/public-profile', [
            'listed' => true, 'name' => 'Quinta das Flores', 'kind' => 'weddings',
            'description' => 'A farm for weddings.', 'city' => 'Sintra',
        ])->assertOk()
            ->assertJsonPath('data.listed', true)
            ->assertJsonPath('data.name', 'Quinta das Flores')
            ->assertJsonPath('data.kind', 'weddings');

        // assertEquals: MySQL's JSON column does not keep key order.
        [$published] = $this->outbox('profile.published');
        $this->assertEquals([
            'name' => 'Quinta das Flores',
            'kind' => 'weddings',
            'description' => 'A farm for weddings.',
            'city' => 'Sintra',
            'logo_url' => 'https://crm.crm.test/storage/tenant-logos/crm.png',
            'primary_color' => '#AA3366',
            'listed' => true,
            'crm_base_url' => 'https://crm.crm.test',
        ], $published->payload);
    }

    public function test_the_platform_reads_the_profile_only_while_it_is_listed(): void
    {
        $this->theme();
        $this->platformCall('GET', '/api/platform/v1/profile')->assertNotFound()->assertJsonPath('code', 'not_listed');

        Sanctum::actingAs($this->adminWith(['setting-read', 'setting-update']));
        $this->putJson('/api/admin/public-profile', ['listed' => true, 'name' => 'Quinta', 'kind' => 'venues', 'city' => 'Porto'])->assertOk();

        $this->platformCall('GET', '/api/platform/v1/profile')->assertOk()
            ->assertJsonPath('name', 'Quinta')
            ->assertJsonPath('kind', 'venues')
            ->assertJsonPath('listed', true)
            ->assertJsonPath('crm_base_url', 'https://crm.crm.test');

        // Unlisting is news too: published, and the platform's read stops.
        $this->putJson('/api/admin/public-profile', ['listed' => false, 'name' => 'Quinta'])->assertOk();
        $this->assertFalse($this->outbox('profile.published')[1]->payload['listed']);
        $this->platformCall('GET', '/api/platform/v1/profile')->assertNotFound();
    }

    public function test_the_profile_publishes_from_a_command_or_a_job_where_no_request_bound_the_tenant(): void
    {
        $this->theme();
        app()->forgetInstance('currentTenant');

        app(\App\Application\UseCases\Platform\PublicProfileUseCase::class)->save(['listed' => false, 'name' => 'Quinta'], null);

        [$published] = $this->outbox('profile.published');
        $this->assertSame('https://crm.crm.test', $published->payload['crm_base_url']);
        $this->assertSame('#AA3366', $published->payload['primary_color']);
    }

    public function test_a_new_logo_or_colour_publishes_the_profile_again(): void
    {
        $owner = Admin::factory()->create(['is_tenant_owner' => true, 'is_active' => true, 'is_super_admin' => false]);
        Sanctum::actingAs($owner);

        // Nothing published yet: nothing to republish.
        $this->patchJson('/api/admin/tenant/branding', ['theme_primary_color' => '#112233'])->assertOk();
        $this->assertCount(0, $this->outbox('profile.published'));

        Sanctum::actingAs($this->adminWith(['setting-read', 'setting-update']));
        $this->putJson('/api/admin/public-profile', ['listed' => true, 'name' => 'Quinta'])->assertOk();

        Sanctum::actingAs($owner);
        $this->patchJson('/api/admin/tenant/branding', ['theme_primary_color' => '#445566'])->assertOk();

        $published = $this->outbox('profile.published');
        $this->assertCount(2, $published);
        $this->assertSame('#445566', $published[1]->payload['primary_color']);
    }
}
