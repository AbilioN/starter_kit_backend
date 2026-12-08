<?php

namespace Tests\Feature\Admin;

use App\Domain\Services\StorageServiceInterface;
use App\Models\Admin;
use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * The URL a file is served from, and who may fetch it.
 *
 * Two defects found together on 2026-12-08:
 *
 * - The URL was built from APP_URL alone. The serve route sits behind
 *   IdentifyTenant, so every PDF background and every preview in the Files
 *   screen answered "Tenant not found.".
 * - The serve route checked only that the path existed on the disk. Every
 *   tenant's local files share one directory tree, so an admin of tenant A
 *   could download tenant B's file by its path.
 */
class FileServeTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('serving');
        Storage::fake('local');

        Sanctum::actingAs(Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]));
    }

    private function servePath(string $url): string
    {
        return parse_url($url, PHP_URL_PATH) . (parse_url($url, PHP_URL_QUERY) ? '?' . parse_url($url, PHP_URL_QUERY) : '');
    }

    public function test_an_uploaded_file_is_served_from_the_url_the_api_returned(): void
    {
        $url = $this->postJson('/api/admin/files', [
            'file' => UploadedFile::fake()->createWithContent('form.pdf', '%PDF-1.4 test'),
            'folder' => 'pdf_background',
        ])->assertCreated()->json('data.url');

        // Addressed to this tenant, not to the bare APP_URL.
        $this->assertStringStartsWith('serving.', parse_url($url, PHP_URL_HOST));

        $response = $this->get($this->servePath($url))->assertOk();
        $this->assertSame('%PDF-1.4 test', $response->streamedContent());
    }

    public function test_a_file_on_disk_that_this_tenant_never_recorded_is_not_served(): void
    {
        // What another tenant's upload looks like from here: the object is on
        // the shared disk, but this tenant's `files` table has no row for it.
        Storage::disk('local')->put('pdf_background/someone-elses.pdf', '%PDF-1.4 private');
        $encoded = rtrim(strtr(base64_encode('pdf_background/someone-elses.pdf'), '+/', '-_'), '=');

        $this->getJson("/api/files/serve/{$encoded}")
            ->assertNotFound()
            ->assertJsonPath('message', 'File not found.');
    }

    public function test_without_a_subdomain_the_local_url_carries_the_tenant_as_a_query_parameter(): void
    {
        config(['app.url' => 'http://localhost:8006']);
        app()->instance('currentTenant', new Tenant(['subdomain' => 'acme']));

        $url = app(StorageServiceInterface::class)->url('uploads/a.pdf');

        $this->assertStringStartsWith('http://localhost:8006/api/files/serve/', $url);
        $this->assertStringEndsWith('?tenant=acme', $url);
    }

    public function test_in_production_the_url_is_on_the_tenants_subdomain(): void
    {
        config(['app.url' => 'https://api.example.com']);
        app()->instance('currentTenant', new Tenant(['subdomain' => 'acme']));
        $environment = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $url = app(StorageServiceInterface::class)->url('uploads/a.pdf');
        } finally {
            $this->app['env'] = $environment;
        }

        $this->assertStringStartsWith('https://acme.api.example.com/api/files/serve/', $url);
        $this->assertStringNotContainsString('?tenant=', $url);
    }
}
