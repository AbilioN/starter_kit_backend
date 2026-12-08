<?php

namespace Tests\Feature\Agenda;

use App\Application\AgentTools\ListAppointmentsTool;
use App\Application\CustomFields\FieldViewerFactory;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Models\Admin;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Database\Seeders\AgendaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * The agenda's ethical wall (CRM roadmap 2.1).
 *
 * The rule the owner chose: each person reads the appointments they are
 * responsible for, and whoever holds `appointment-read-all` reads them all.
 * A colleague's appointment stays in the list with its contents replaced.
 *
 * Every viewer here is a NON-super admin. A super admin bypasses the rule, so
 * a test written against one passes while proving nothing — the trap
 * FieldViewer's docblock warns about for column masking applies to rows too.
 */
class AppointmentRowScopeTest extends TenantTestCase
{
    private Admin $rep;

    private Admin $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('rowscope');

        Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => AgendaSeeder::class, '--force' => true]);

        $this->rep = $this->adminWith('rep', ['appointment-read', 'appointment-update', 'appointment-delete', 'route-optimize']);
        $this->colleague = $this->adminWith('rep', []);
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

    private function makeAppointment(array $overrides = []): Appointment
    {
        return Appointment::create([
            'appointment_type_id' => AppointmentType::where('slug', 'visit')->value('id'),
            'appointment_status_id' => AppointmentStatus::where('slug', 'scheduled')->value('id'),
            'title' => 'A visit',
            'starts_at' => CarbonImmutable::parse('2026-09-02 10:00'),
            'ends_at' => CarbonImmutable::parse('2026-09-02 11:00'),
            ...$overrides,
        ]);
    }

    /** @return array<string, array<string, mixed>> cards keyed by id */
    private function weekCards(string $query = ''): array
    {
        $days = $this->getJson('/api/admin/agenda?view=week&date=2026-09-02'.$query)
            ->assertOk()
            ->json('data.groups.0.days');

        return collect($days)->pluck('appointments')->flatten(1)->filter()->keyBy('id')->all();
    }

    public function test_the_permission_exists_after_the_tenant_migrations(): void
    {
        // Provisioning runs the tenant migrations before RolePermissionSeeder
        // grants every permission to the full-access roles, so the row must
        // be there for a new tenant's owner role to receive it.
        $this->assertTrue(Permission::where('slug', 'appointment-read-all')->exists());
    }

    public function test_a_colleagues_appointment_stays_in_the_list_with_its_contents_replaced(): void
    {
        $theirs = $this->makeAppointment([
            'title' => 'Hearing — Silva v. Costa',
            'description' => 'Bring the signed affidavit',
            'location_address' => 'Rua das Flores 12',
            'location_city' => 'Porto',
            'assigned_admin_id' => $this->colleague->id,
        ]);
        $mine = $this->makeAppointment(['title' => 'My visit', 'assigned_admin_id' => $this->rep->id]);

        Sanctum::actingAs($this->rep);

        $response = $this->getJson('/api/admin/agenda?view=week&date=2026-09-02')->assertOk();

        // Present: pagination and counts stay honest.
        $response->assertJsonPath('data.totals.count', 2);

        $cards = $this->weekCards();
        $masked = $cards[$theirs->id];

        $this->assertTrue($masked['masked']);
        $this->assertNull($masked['title']);
        $this->assertNull($masked['description']);
        $this->assertSame([], $masked['location']);
        $this->assertSame([], $masked['actions']);
        $this->assertSame([], $masked['custom']);
        $this->assertNull($masked['editable']);

        // What it keeps: that the slot is taken, by whom, what kind, which stage.
        $this->assertSame($this->colleague->id, $masked['assigned_admin_id']);
        $this->assertSame('visit', $masked['type']['slug']);
        $this->assertSame('scheduled', $masked['status']['slug']);
        $this->assertNotNull($masked['starts_at']);

        $this->assertFalse($cards[$mine->id]['masked']);
        $this->assertSame('My visit', $cards[$mine->id]['title']);

        // Nothing about the hidden row leaks anywhere else in the payload.
        $this->assertStringNotContainsString('Silva', $response->getContent());
        $this->assertStringNotContainsString('Porto', $response->getContent());
    }

    public function test_an_unassigned_appointment_belongs_to_whoever_wrote_it(): void
    {
        $authored = $this->makeAppointment(['title' => 'Mine, unassigned', 'created_by_admin_id' => $this->rep->id]);
        $foreign = $this->makeAppointment(['title' => 'Theirs, unassigned', 'created_by_admin_id' => $this->colleague->id]);

        Sanctum::actingAs($this->rep);
        $cards = $this->weekCards();

        $this->assertFalse($cards[$authored->id]['masked'], 'An author must not lose sight of what they just saved.');
        $this->assertTrue($cards[$foreign->id]['masked']);
    }

    public function test_the_read_all_permission_lifts_the_wall(): void
    {
        $supervisor = $this->adminWith('supervisor', ['appointment-read', 'appointment-read-all']);
        $theirs = $this->makeAppointment(['title' => 'Hearing', 'assigned_admin_id' => $this->colleague->id]);

        Sanctum::actingAs($supervisor);
        $cards = $this->weekCards();

        $this->assertFalse($cards[$theirs->id]['masked']);
        $this->assertSame('Hearing', $cards[$theirs->id]['title']);
    }

    public function test_a_search_never_matches_a_row_the_searcher_cannot_read(): void
    {
        // The oracle: if "Silva" kept the colleague's row on screen and
        // "Jones" did not, the search would read the hidden title without
        // ever returning it.
        $this->makeAppointment(['title' => 'Hearing — Silva', 'assigned_admin_id' => $this->colleague->id]);
        $mine = $this->makeAppointment(['title' => 'Silva follow-up', 'assigned_admin_id' => $this->rep->id]);

        Sanctum::actingAs($this->rep);
        $cards = $this->weekCards('&q=Silva');

        $this->assertSame([$mine->id], array_keys($cards));
    }

    public function test_structural_filters_keep_masked_rows_in_place(): void
    {
        $theirs = $this->makeAppointment(['assigned_admin_id' => $this->colleague->id]);
        $this->makeAppointment(['assigned_admin_id' => $this->rep->id]);

        Sanctum::actingAs($this->rep);
        $cards = $this->weekCards('&assigned_admin_ids[]='.$this->colleague->id);

        // Filtering by assignee reads nothing a masked row does not already
        // show, so a supervisor-shaped filter still finds the colleague's day.
        $this->assertSame([$theirs->id], array_keys($cards));
        $this->assertTrue($cards[$theirs->id]['masked']);
    }

    public function test_me_in_a_filter_means_whoever_is_asking(): void
    {
        $mine = $this->makeAppointment(['assigned_admin_id' => $this->rep->id]);
        $this->makeAppointment(['assigned_admin_id' => $this->colleague->id]);

        Sanctum::actingAs($this->rep);

        $this->assertSame([$mine->id], array_keys($this->weekCards('&assigned_admin_ids[]=me')));
    }

    public function test_grouping_by_city_does_not_print_a_hidden_address_in_the_heading(): void
    {
        $this->makeAppointment(['location_city' => 'Porto', 'assigned_admin_id' => $this->colleague->id]);
        $this->makeAppointment(['location_city' => 'Lisboa', 'assigned_admin_id' => $this->rep->id]);

        Sanctum::actingAs($this->rep);

        $labels = collect($this->getJson('/api/admin/agenda?view=week&date=2026-09-02&group_by=city')
            ->assertOk()
            ->json('data.groups'))->pluck('label')->sort()->values()->all();

        $this->assertSame(['Lisboa', '[Private]'], $labels);
    }

    public function test_a_colleagues_appointment_cannot_be_opened_edited_or_deleted_by_id(): void
    {
        $theirs = $this->makeAppointment(['title' => 'Hearing', 'assigned_admin_id' => $this->colleague->id]);
        $statusId = AppointmentStatus::where('slug', 'confirmed')->value('id');

        Sanctum::actingAs($this->rep);

        $this->getJson("/api/admin/appointments/{$theirs->id}")->assertForbidden();
        $this->patchJson("/api/admin/appointments/{$theirs->id}", ['title' => 'Renamed'])->assertForbidden();
        $this->patchJson("/api/admin/appointments/{$theirs->id}/status", ['appointment_status_id' => $statusId])->assertForbidden();
        $this->deleteJson("/api/admin/appointments/{$theirs->id}")->assertForbidden();

        $this->assertSame('Hearing', $theirs->fresh()->title);
    }

    public function test_an_own_appointment_can_be_opened_and_edited(): void
    {
        $mine = $this->makeAppointment(['title' => 'Mine', 'assigned_admin_id' => $this->rep->id]);

        Sanctum::actingAs($this->rep);

        $this->getJson("/api/admin/appointments/{$mine->id}")->assertOk()->assertJsonPath('data.title', 'Mine');
        $this->patchJson("/api/admin/appointments/{$mine->id}", ['title' => 'Renamed'])->assertOk();
        $this->assertSame('Renamed', $mine->fresh()->title);
    }

    public function test_a_route_refuses_a_colleagues_stop_rather_than_dropping_it(): void
    {
        $theirs = $this->makeAppointment(['assigned_admin_id' => $this->colleague->id, 'location_lat' => 41.1, 'location_lng' => -8.6]);
        $mine = $this->makeAppointment(['assigned_admin_id' => $this->rep->id, 'location_lat' => 41.2, 'location_lng' => -8.5]);

        // The paid gate, switched on the way RouteEndpointTest does it, so the
        // 403 below can only come from the row rule.
        Setting::create([
            'key' => 'features.route_optimization', 'value' => 'true', 'type' => 'boolean',
            'group' => 'features', 'label' => 'Route Optimisation', 'is_public' => false,
        ]);
        Sanctum::actingAs($this->rep);

        $this->postJson('/api/admin/routes/optimize', [
            'appointment_ids' => [$theirs->id, $mine->id],
        ])->assertForbidden();
    }

    public function test_the_assistant_sees_the_same_wall(): void
    {
        $this->makeAppointment(['title' => 'Hearing — Silva', 'assigned_admin_id' => $this->colleague->id]);

        $rows = app(ListAppointmentsTool::class)->execute(['from' => '2026-09-02'], new AgentToolContext(
            tenantId: 'tenant-under-test',
            actorId: $this->rep->id,
            actorType: 'admin',
            chatId: 'chat-1',
            requestId: 'req-1',
            impersonatedBy: null,
            maxRows: 50,
        ))->value;

        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]['private']);
        $this->assertArrayNotHasKey('title', $rows[0]);
        $this->assertArrayHasKey('starts_at', $rows[0]);
    }

    public function test_the_php_rule_and_the_sql_rule_agree(): void
    {
        // Two halves of one predicate (AppointmentsHost::ownsRow and
        // ::scopeOwnedRows). If they ever drift, a row is shown in full and
        // excluded from searches, or masked and matched by them.
        $rows = [
            $this->makeAppointment(['assigned_admin_id' => $this->rep->id]),
            $this->makeAppointment(['assigned_admin_id' => $this->colleague->id]),
            $this->makeAppointment(['created_by_admin_id' => $this->rep->id]),
            $this->makeAppointment(['created_by_admin_id' => $this->colleague->id]),
            $this->makeAppointment(['assigned_admin_id' => $this->colleague->id, 'created_by_admin_id' => $this->rep->id]),
            $this->makeAppointment([]),
        ];

        $viewer = app(FieldViewerFactory::class)->forAdmin($this->rep);
        $projector = app(ProjectCustomFieldsUseCase::class);

        $query = Appointment::query();
        $projector->scopeReadable('appointments', $query, $viewer);
        $bySql = $query->pluck('id')->sort()->values()->all();

        $byPhp = collect($rows)
            ->filter(fn (Appointment $a) => $projector->readable('appointments', $a->fresh(), $viewer))
            ->pluck('id')->sort()->values()->all();

        $this->assertSame($byPhp, $bySql);
        $this->assertCount(2, $byPhp);
    }
}
