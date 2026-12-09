<?php

namespace Tests\Feature\Crm;

use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Permission;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Tests\TenantTestCase;

/**
 * What every contacts/deals/pipelines test needs: a tenant, its roles, and a
 * quick way to make an admin who holds exactly the permissions under test.
 */
abstract class CrmTestCase extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('crm');

        Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
    }

    /** @param array<int, string> $permissions */
    protected function adminWith(array $permissions, string $role = 'sales'): Admin
    {
        $admin = Admin::factory()->create(['is_super_admin' => false, 'is_active' => true]);

        $r = Role::firstOrCreate(['slug' => $role], ['name' => ucfirst($role), 'description' => $role, 'is_active' => true]);
        $r->permissions()->syncWithoutDetaching(Permission::whereIn('slug', $permissions)->pluck('id'));
        $admin->roles()->attach($r->id, ['assigned_at' => now(), 'assigned_by' => $admin->id, 'is_active' => true]);

        return $admin->refresh();
    }

    /** Everything a salesperson does, without seeing colleagues' records. */
    protected function salesperson(string $role = 'sales'): Admin
    {
        return $this->adminWith([
            'contact-create', 'contact-read', 'contact-update', 'contact-delete',
            'deal-create', 'deal-read', 'deal-update', 'deal-delete',
        ], $role);
    }

    /** @param array<string, mixed> $attributes */
    protected function contact(string $name, ?Admin $owner, array $attributes = []): Contact
    {
        return Contact::create([
            'name' => $name,
            'assigned_admin_id' => $owner?->id,
            'created_by_admin_id' => $owner?->id,
            ...$attributes,
        ]);
    }

    protected function defaultPipeline(): Pipeline
    {
        return Pipeline::query()->where('is_default', true)->firstOrFail();
    }

    protected function stage(string $name, ?Pipeline $pipeline = null): PipelineStage
    {
        return PipelineStage::query()
            ->where('pipeline_id', ($pipeline ?? $this->defaultPipeline())->id)
            ->where('name', $name)
            ->firstOrFail();
    }

    /** @param array<string, mixed> $attributes */
    protected function deal(string $title, Contact $contact, ?Admin $owner, array $attributes = []): Deal
    {
        $stage = $attributes['stage'] ?? $this->stage('New');
        unset($attributes['stage']);

        return Deal::create([
            'title' => $title,
            'contact_id' => $contact->id,
            'pipeline_id' => $stage->pipeline_id,
            'stage_id' => $stage->id,
            'stage_changed_at' => now(),
            'assigned_admin_id' => $owner?->id,
            'created_by_admin_id' => $owner?->id,
            ...$attributes,
        ]);
    }
}
