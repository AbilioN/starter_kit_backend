<?php

namespace Tests\Feature\Agenda;

use App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase;
use App\Domain\CustomFields\CustomFieldStates;
use App\Infrastructure\CustomFields\CatalogueLoader;
use App\Models\Admin;
use App\Models\FilterPreset;
use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\AgendaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * Saved filters (CRM roadmap 2.2): "Today's no-shows" kept for one person, or
 * published as a button for the whole team.
 */
class FilterPresetTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('presets');

        Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => AgendaSeeder::class, '--force' => true]);
    }

    /** @param array<int, string> $permissions */
    private function adminWith(string $roleSlug, array $permissions): Admin
    {
        $admin = Admin::factory()->create(['is_super_admin' => false, 'is_active' => true]);

        $role = Role::firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => ucfirst($roleSlug), 'description' => $roleSlug, 'is_active' => true],
        );
        $role->permissions()->syncWithoutDetaching(Permission::whereIn('slug', $permissions)->pluck('id'));

        $admin->roles()->attach($role->id, [
            'assigned_at' => now(), 'assigned_by' => $admin->id, 'is_active' => true,
        ]);

        return $admin->refresh();
    }

    private function rep(): Admin
    {
        return $this->adminWith('rep', ['appointment-read']);
    }

    private function supervisor(): Admin
    {
        return $this->adminWith('supervisor', ['appointment-read', 'appointment-read-all', 'filter-preset-manage']);
    }

    public function test_a_personal_filter_is_kept_for_the_person_who_saved_it(): void
    {
        $rep = $this->rep();
        Sanctum::actingAs($rep);

        $this->postJson('/api/admin/filter-presets', [
            'screen' => 'agenda',
            'name' => 'Mine this week',
            'filters' => ['assigned_admin_ids' => ['me'], 'view' => 'week', 'q' => '  ', 'status_id' => null],
        ])->assertCreated()
            ->assertJsonPath('data.is_shared', false)
            ->assertJsonPath('data.can_edit', true)
            // Empty values are absence, not a stored "narrow by nothing".
            ->assertJsonPath('data.filters', ['assigned_admin_ids' => ['me'], 'view' => 'week']);

        $this->getJson('/api/admin/filter-presets?screen=agenda')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Mine this week');

        Sanctum::actingAs($this->rep());
        $this->getJson('/api/admin/filter-presets?screen=agenda')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_publishing_for_everyone_needs_its_own_permission(): void
    {
        Sanctum::actingAs($this->rep());

        $this->postJson('/api/admin/filter-presets', [
            'screen' => 'agenda', 'name' => 'Team', 'filters' => [], 'is_shared' => true,
        ])->assertForbidden();

        $this->getJson('/api/admin/filter-presets?screen=agenda')->assertJsonPath('can_manage_shared', false);
    }

    public function test_a_published_filter_is_a_button_for_everyone_and_only_managers_change_it(): void
    {
        $supervisor = $this->supervisor();
        Sanctum::actingAs($supervisor);

        $id = $this->postJson('/api/admin/filter-presets', [
            'screen' => 'agenda', 'name' => 'North team', 'is_shared' => true,
            'filters' => ['assigned_admin_ids' => ['a1', 'a2'], 'group_by' => 'assigned_admin'],
        ])->assertCreated()->json('data.id');

        $rep = $this->rep();
        Sanctum::actingAs($rep);

        $this->getJson('/api/admin/filter-presets?screen=agenda')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'North team')
            ->assertJsonPath('data.0.mine', false)
            ->assertJsonPath('data.0.can_edit', false);

        $this->patchJson("/api/admin/filter-presets/{$id}", ['name' => 'Renamed'])->assertForbidden();
        $this->deleteJson("/api/admin/filter-presets/{$id}")->assertForbidden();

        Sanctum::actingAs($supervisor);
        $this->patchJson("/api/admin/filter-presets/{$id}", ['name' => 'North'])->assertOk()->assertJsonPath('data.name', 'North');
        $this->deleteJson("/api/admin/filter-presets/{$id}")->assertOk();
        $this->assertNull(FilterPreset::find($id));
    }

    public function test_nobody_else_edits_a_personal_filter(): void
    {
        $owner = $this->rep();
        Sanctum::actingAs($owner);
        $id = $this->postJson('/api/admin/filter-presets', [
            'screen' => 'agenda', 'name' => 'Mine', 'filters' => [],
        ])->assertCreated()->json('data.id');

        // Not even someone who may publish: a personal filter is not the team's.
        Sanctum::actingAs($this->supervisor());
        $this->patchJson("/api/admin/filter-presets/{$id}", ['name' => 'Hijacked'])->assertForbidden();
        $this->deleteJson("/api/admin/filter-presets/{$id}")->assertForbidden();
    }

    public function test_publishing_an_existing_personal_filter_is_also_a_publishing_act(): void
    {
        $rep = $this->rep();
        Sanctum::actingAs($rep);
        $id = $this->postJson('/api/admin/filter-presets', [
            'screen' => 'agenda', 'name' => 'Mine', 'filters' => [],
        ])->json('data.id');

        $this->patchJson("/api/admin/filter-presets/{$id}", ['is_shared' => true])->assertForbidden();
        $this->assertFalse(FilterPreset::find($id)->is_shared);
    }

    public function test_a_filter_holds_only_what_the_screen_understands(): void
    {
        Sanctum::actingAs($this->rep());

        $this->postJson('/api/admin/filter-presets', [
            'screen' => 'agenda', 'name' => 'Odd', 'filters' => ['password' => 'x'],
        ])->assertStatus(422)->assertJsonValidationErrors('filters');

        $this->postJson('/api/admin/filter-presets', [
            'screen' => 'agenda', 'name' => 'Odd', 'filters' => ['view' => 'year'],
        ])->assertStatus(422);

        $this->postJson('/api/admin/filter-presets', [
            'screen' => 'users', 'name' => 'Odd', 'filters' => [],
        ])->assertStatus(422);
    }

    public function test_the_screens_read_permission_comes_first(): void
    {
        Sanctum::actingAs($this->adminWith('outsider', []));

        $this->getJson('/api/admin/filter-presets?screen=agenda')->assertForbidden();
        $this->postJson('/api/admin/filter-presets', [
            'screen' => 'agenda', 'name' => 'x', 'filters' => [],
        ])->assertForbidden();
    }

    public function test_a_published_filter_on_a_hidden_field_is_not_offered_to_whoever_cannot_see_it(): void
    {
        // It would print the hidden value in its own parameters.
        Schema::connection('tenant')->table('appointments', function ($table) {
            $table->string('cf_1', 190)->nullable()->index();
        });

        $rep = $this->rep();
        $repRoleId = Role::where('slug', 'rep')->value('id');

        app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: 'appointments',
            fieldType: 'text',
            labels: ['en' => ['label' => 'Contract number']],
            isFilterable: true,
            roleRules: ['hidden' => [$repRoleId]],
            presentation: ['slot' => 'card.badges'],
        )->update(['state' => CustomFieldStates::LIVE]);
        CatalogueLoader::forget();

        Sanctum::actingAs($this->supervisor());
        $this->postJson('/api/admin/filter-presets', [
            'screen' => 'agenda', 'name' => 'Contract 4471', 'is_shared' => true,
            'filters' => ['custom' => ['cf_1' => '4471']],
        ])->assertCreated();

        Sanctum::actingAs($rep);
        $response = $this->getJson('/api/admin/filter-presets?screen=agenda')->assertOk()->assertJsonCount(0, 'data');
        $this->assertStringNotContainsString('4471', $response->getContent());

        // And the rep cannot save one on that field either.
        $this->postJson('/api/admin/filter-presets', [
            'screen' => 'agenda', 'name' => 'Peek', 'filters' => ['custom' => ['cf_1' => '44']],
        ])->assertStatus(422);
    }
}
