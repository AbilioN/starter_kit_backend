<?php

namespace Tests\Feature\Agenda;

use App\Models\Admin;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use App\Models\Permission;
use App\Models\Role;
use Carbon\CarbonImmutable;
use Database\Seeders\AgendaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * A tenant owning the words its agenda uses.
 *
 * Every design document called these "the tenant's vocabulary" while the only
 * writer was a seeder — a clinic could not rename "Visit" to "Consulta"
 * through the product. These tests pin the four rules that make the write path
 * safe rather than merely present.
 */
class AgendaVocabularyTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('vocab');

        Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => AgendaSeeder::class, '--force' => true]);
    }

    private function adminWith(array $slugs): Admin
    {
        $admin = Admin::factory()->create(['is_super_admin' => false, 'is_active' => true]);

        $role = Role::firstOrCreate(
            ['slug' => 'coordinator'],
            ['name' => 'Coordinator', 'description' => 'vocab', 'is_active' => true],
        );
        $role->permissions()->syncWithoutDetaching(Permission::whereIn('slug', $slugs)->pluck('id'));
        $admin->roles()->attach($role->id, [
            'assigned_at' => now(), 'assigned_by' => $admin->id, 'is_active' => true,
        ]);

        Sanctum::actingAs($admin->refresh());

        return $admin;
    }

    public function test_a_tenant_renames_a_type_and_the_handle_survives(): void
    {
        // The scenario every design document assumes and none of them could
        // reach: a clinic calling a visit a consultation.
        $this->adminWith(['appointment-read', 'appointment-manage']);

        $type = AppointmentType::where('slug', 'visit')->firstOrFail();

        $this->patchJson("/api/admin/agenda/types/{$type->id}", ['label' => 'Consulta'])
            ->assertOk()
            ->assertJsonPath('data.label', 'Consulta')
            // Seeders, imports and fixtures address these rows by slug. A
            // handle that moves when somebody fixes a typo is not a handle.
            ->assertJsonPath('data.slug', 'visit');
    }

    public function test_the_slug_cannot_be_written_from_outside(): void
    {
        $this->adminWith(['appointment-manage']);

        $status = AppointmentStatus::where('slug', 'scheduled')->firstOrFail();

        $this->patchJson("/api/admin/agenda/statuses/{$status->id}", [
            'label' => 'Agendado',
            'slug' => 'hacked',
        ])->assertOk()->assertJsonPath('data.slug', 'scheduled');
    }

    public function test_a_tenant_may_declare_its_own_status_confirmed(): void
    {
        // `counts_as_confirmed` is frozen in MEANING — BuildAgendaUseCase reads
        // it — but a tenant that cannot assign that meaning gets a status the
        // agenda's counts ignore, which is worse than no renaming at all.
        $this->adminWith(['appointment-manage']);

        $this->postJson('/api/admin/agenda/statuses', [
            'label' => 'Contrato assinado',
            'counts_as_confirmed' => true,
        ])->assertCreated()
            ->assertJsonPath('data.counts_as_confirmed', true)
            ->assertJsonPath('data.slug', 'contrato-assinado');
    }

    public function test_retiring_hides_it_and_says_how_many_keep_it(): void
    {
        // Appointments hold a real foreign key to these rows, so deleting one
        // in use would either fail loudly or orphan history. Retiring means
        // it stops being offered while every existing appointment keeps
        // reading correctly.
        $this->adminWith(['appointment-manage']);

        $status = AppointmentStatus::where('slug', 'scheduled')->firstOrFail();

        Appointment::create([
            'appointment_type_id' => AppointmentType::where('slug', 'visit')->value('id'),
            'appointment_status_id' => $status->id,
            'title' => 'A booking',
            'starts_at' => CarbonImmutable::parse('2026-09-10 10:00'),
            'ends_at' => CarbonImmutable::parse('2026-09-10 11:00'),
        ]);

        $this->deleteJson("/api/admin/agenda/statuses/{$status->id}")
            ->assertOk()
            ->assertJsonPath('data.appointments_keeping_it', 1);

        $this->assertFalse((bool) $status->fresh()->is_active);
        // Not deleted — the appointment still resolves its status.
        $this->assertNotNull(AppointmentStatus::find($status->id));
    }

    public function test_the_last_active_one_cannot_be_retired(): void
    {
        // An agenda with no statuses left cannot record anything. Refusing
        // with a reason beats a 500 from the next appointment saved.
        $this->adminWith(['appointment-manage']);

        AppointmentStatus::query()->update(['is_active' => false]);

        $last = AppointmentStatus::where('slug', 'scheduled')->firstOrFail();
        $last->update(['is_active' => true]);

        $this->deleteJson("/api/admin/agenda/statuses/{$last->id}")->assertStatus(409);

        $this->assertTrue((bool) $last->fresh()->is_active);
    }

    public function test_a_new_type_is_appended_rather_than_colliding(): void
    {
        // Two rows sharing a position sort arbitrarily, and the tenant sees
        // the list reorder itself between page loads for no reason they can
        // name.
        $this->adminWith(['appointment-manage']);

        $highest = (int) AppointmentType::max('position');

        $this->postJson('/api/admin/agenda/types', ['label' => 'Orçamento'])
            ->assertCreated()
            ->assertJsonPath('data.position', $highest + 1);
    }

    public function test_booking_and_renaming_are_different_privileges(): void
    {
        // A dispatcher books all day and must not be able to rename the
        // statuses everyone books into.
        $this->adminWith(['appointment-read', 'appointment-create', 'appointment-update']);

        $this->getJson('/api/admin/agenda/vocabulary')->assertOk();

        $this->postJson('/api/admin/agenda/types', ['label' => 'Nope'])->assertStatus(403);
    }

    public function test_reading_the_vocabulary_needs_only_agenda_access(): void
    {
        // The agenda screen already draws these, so every admin who sees it
        // needs them — gating the read on the manage slug would break the
        // screen for everyone who cannot configure it.
        $this->adminWith(['appointment-read']);

        $this->getJson('/api/admin/agenda/vocabulary')
            ->assertOk()
            ->assertJsonStructure(['data' => ['types', 'statuses']]);
    }

    public function test_a_colour_the_panel_cannot_render_is_refused(): void
    {
        $this->adminWith(['appointment-manage']);

        $this->postJson('/api/admin/agenda/types', ['label' => 'X', 'color' => 'blue'])
            ->assertStatus(422);
    }
}
