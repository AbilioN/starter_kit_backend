<?php

namespace Tests\Feature\Admin;

use App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase;
use App\Domain\CustomFields\CustomFieldStates;
use App\Infrastructure\CustomFields\CatalogueLoader;
use App\Models\Admin;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * Search, filters and order on the users and admins lists are the query's job
 * (CRM roadmap 2.3) — and the user row finally draws its slot (2.4).
 *
 * The panel used to filter the page it had loaded, so a search for someone on
 * page three answered "0 found". Each search test below therefore puts the
 * person it looks for OUTSIDE the first page.
 */
class ServerSideListingTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('listing');

        Sanctum::actingAs(Admin::factory()->create(['is_super_admin' => true, 'is_active' => true, 'name' => 'Owner']));
    }

    public function test_a_user_search_finds_someone_beyond_the_first_page(): void
    {
        User::factory()->count(12)->create(['created_at' => CarbonImmutable::parse('2026-09-01')]);
        $maria = User::factory()->create(['name' => 'Maria Quintela', 'created_at' => CarbonImmutable::parse('2026-01-01')]);

        $this->getJson('/api/admin/users?per_page=5&search=quintela')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('users.0.id', $maria->id);
    }

    public function test_a_user_search_escapes_like_wildcards(): void
    {
        User::factory()->create(['name' => 'Plain Name']);
        User::factory()->create(['name' => '100% Real']);

        // "%" is a character to find, not "match anything".
        $this->getJson('/api/admin/users?search=%25')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('users.0.name', '100% Real');
    }

    public function test_users_are_sorted_by_the_column_asked_for(): void
    {
        User::factory()->create(['name' => 'Carla']);
        User::factory()->create(['name' => 'Ana']);
        User::factory()->create(['name' => 'Bruno']);

        $names = collect($this->getJson('/api/admin/users?sort=name&direction=asc')->assertOk()->json('users'))
            ->pluck('name')->all();

        $this->assertSame(['Ana', 'Bruno', 'Carla'], $names);
    }

    public function test_users_can_be_narrowed_to_verified_or_pending(): void
    {
        User::factory()->create(['name' => 'Verified', 'email_verified_at' => now()]);
        User::factory()->create(['name' => 'Pending', 'email_verified_at' => null]);

        $this->getJson('/api/admin/users?verified=1')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('users.0.name', 'Verified');
        $this->getJson('/api/admin/users?verified=0')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('users.0.name', 'Pending');
    }

    public function test_an_unknown_sort_is_refused_rather_than_ignored(): void
    {
        // A column click that silently keeps the old order looks like a click
        // that did nothing.
        $this->getJson('/api/admin/users?sort=password')->assertStatus(422);
        $this->getJson('/api/admin/admins?sort=password')->assertStatus(422);
    }

    public function test_admins_are_sorted_and_filtered_by_the_query(): void
    {
        Admin::factory()->create(['name' => 'Zeca', 'is_super_admin' => false, 'is_active' => true]);
        Admin::factory()->create(['name' => 'Bia', 'is_super_admin' => false, 'is_active' => false]);

        $names = collect($this->getJson('/api/admin/admins?sort=name&direction=asc')->assertOk()->json('data'))
            ->pluck('name')->all();
        $this->assertSame(['Bia', 'Owner', 'Zeca'], $names);

        $this->getJson('/api/admin/admins?is_super_admin=0&is_active=1')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.name', 'Zeca');
    }

    public function test_the_user_list_draws_the_row_secondary_slot(): void
    {
        // Declared by UsersHost since custom fields shipped, and read by
        // nothing: a field placed "under the name, in the user list" appeared
        // nowhere, which looked exactly like a save that had failed.
        Schema::connection('tenant')->table('users', function ($table) {
            $table->string('cf_1', 190)->nullable();
            $table->string('cf_2', 190)->nullable();
        });

        app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: 'users',
            fieldType: 'text',
            labels: ['en' => ['label' => 'Account manager']],
            presentation: ['slot' => 'row.secondary'],
        )->update(['state' => CustomFieldStates::LIVE]);

        // Form-only: no slot, so it must never ride on a list row.
        app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: 'users',
            fieldType: 'text',
            labels: ['en' => ['label' => 'Internal notes']],
        )->update(['state' => CustomFieldStates::LIVE]);

        CatalogueLoader::forget();

        $user = User::factory()->create(['name' => 'Ana']);
        $user->setTenantFieldValues(['cf_1' => 'Joana', 'cf_2' => 'Owes us a call'], ['cf_1', 'cf_2']);
        $user->save();

        $row = $this->getJson('/api/admin/users')->assertOk()->json('users.0');

        $this->assertCount(1, $row['custom']);
        $this->assertSame('Joana', $row['custom'][0]['text']);
        $this->assertStringNotContainsString('Owes us a call', json_encode($row));
    }
}
