<?php

namespace Tests\Feature\AgentTools;

use App\Application\AgentActions\ChangingTool;
use App\Application\AgentActions\DeleteAdminTool;
use App\Application\AgentActions\DeleteAppointmentTool;
use App\Application\AgentActions\DeletePdfTemplateTool;
use App\Application\AgentActions\DeleteRoleTool;
use App\Application\AgentActions\UpdateAdminTool;
use App\Application\AgentActions\UpdateAppointmentTool;
use App\Application\AgentActions\UpdatePdfTemplateTool;
use App\Application\AgentActions\UpdateRoleTool;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Models\Admin;
use App\Models\AgentAction;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Template;
use Database\Seeders\AgendaSeeder;
use Database\Seeders\AgentToolSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * The AI helper changing and deleting records that exist.
 *
 * On top of AgentActionsTest's rule (a tool proposes, a person confirms),
 * three things hold here, and the tests are mostly about them:
 * - nothing is written until the person also acknowledges that it cannot be
 *   undone, and that is checked by the server, not only by the card;
 * - a record changed by someone else after the card appeared is not
 *   overwritten;
 * - the refusals (yourself, the owner, super-admin, someone else's agenda, a
 *   system template) hold when proposing AND when confirming.
 *
 * Written against non-super admins: a super admin passes every permission
 * check and would prove nothing.
 */
class AgentChangesTest extends TenantTestCase
{
    private Admin $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsTenant('changes');
        Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => AgendaSeeder::class, '--force' => true]);
        Event::fake();

        $this->actor = $this->admin([
            'admin-update', 'admin-delete', 'role-update', 'role-manage', 'role-delete',
            'appointment-update', 'appointment-delete', 'template-update', 'template-delete',
        ]);
    }

    private function admin(array $permissions, array $attributes = []): Admin
    {
        $admin = Admin::factory()->create(['is_super_admin' => false, 'is_active' => true, ...$attributes]);
        $role = Role::create(['slug' => 'r-'.$admin->id, 'name' => 'R '.$admin->id, 'description' => 'test', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));
        $admin->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => $admin->id, 'is_active' => true]);

        return $admin->refresh();
    }

    private function propose(string $tool, array $arguments, ?Admin $actor = null): array
    {
        $context = new AgentToolContext(
            tenantId: 'tenant-under-test',
            actorId: ($actor ?? $this->actor)->id,
            actorType: 'admin',
            chatId: 'chat-1',
            requestId: 'req-1',
            impersonatedBy: null,
            maxRows: 50,
            openaiRequestId: 'openai_1',
        );

        return app($tool)->execute($arguments, $context)->value;
    }

    private function confirm(string $id, bool $acknowledged = true, ?Admin $as = null): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($as ?? $this->actor);

        return $this->postJson("/api/admin/agent-actions/{$id}/confirm", $acknowledged ? ['acknowledge_irreversible' => true] : []);
    }

    private function appointment(array $attributes = []): Appointment
    {
        return Appointment::create([
            'title' => 'Visit',
            'starts_at' => '2026-12-10 09:00:00',
            'ends_at' => '2026-12-10 10:30:00',
            'appointment_type_id' => AppointmentType::orderBy('position')->value('id'),
            'appointment_status_id' => AppointmentStatus::orderBy('position')->value('id'),
            'assigned_admin_id' => $this->actor->id,
            'created_by_admin_id' => $this->actor->id,
            ...$attributes,
        ]);
    }

    private function pdfTemplate(array $attributes = []): Template
    {
        return Template::create([
            'name' => 'Visit report',
            'type' => 'pdf',
            'body_format' => 'html',
            'body' => '<h1>Old</h1>',
            'locale' => 'en',
            'is_active' => true,
            ...$attributes,
        ]);
    }

    // ---------------------------------------------------------------- the rule

    public function test_a_change_is_only_proposed_and_says_it_cannot_be_undone(): void
    {
        $target = Admin::factory()->create(['name' => 'Ana Souza', 'is_active' => true]);

        $result = $this->propose(UpdateAdminTool::class, ['admin' => $target->email, 'name' => 'Ana Lima']);

        $this->assertSame('awaiting_confirmation', $result['status']);
        $this->assertTrue($result['cannot_be_undone']);
        $this->assertStringContainsString('CANNOT be undone', $result['next_step']);
        $this->assertSame('Ana Souza', $target->fresh()->name);

        Sanctum::actingAs($this->actor);
        $this->getJson("/api/admin/agent-actions/{$result['action_id']}")
            ->assertOk()
            ->assertJsonPath('data.effect', 'update')
            ->assertJsonPath('data.irreversible', true)
            ->assertJsonPath('data.summary.1.value', 'Ana Souza → Ana Lima');
    }

    public function test_confirming_without_acknowledging_is_refused_by_the_server(): void
    {
        $target = Admin::factory()->create(['name' => 'Ana Souza', 'is_active' => true]);
        $id = $this->propose(UpdateAdminTool::class, ['admin' => $target->email, 'name' => 'Ana Lima'])['action_id'];

        $this->confirm($id, acknowledged: false)
            ->assertStatus(422)
            ->assertJsonValidationErrors('acknowledge_irreversible');

        $this->assertSame(AgentAction::PENDING, AgentAction::find($id)->status);
        $this->assertSame('Ana Souza', $target->fresh()->name);

        $this->confirm($id)->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertSame('Ana Lima', $target->fresh()->name);
    }

    public function test_a_record_changed_after_the_proposal_is_not_overwritten(): void
    {
        $target = Admin::factory()->create(['name' => 'Ana Souza', 'is_active' => true]);
        $id = $this->propose(UpdateAdminTool::class, ['admin' => $target->email, 'name' => 'Ana Lima'])['action_id'];

        // Someone renames her in the panel while the card is open.
        $target->update(['name' => 'Ana Costa']);

        $this->confirm($id)->assertOk()->assertJsonPath('data.status', 'failed');

        $this->assertSame('Ana Costa', $target->fresh()->name);
        $this->assertStringContainsString('nothing was done', AgentAction::find($id)->error);
    }

    public function test_a_proposal_that_changes_nothing_goes_back_to_the_model(): void
    {
        $target = Admin::factory()->create(['name' => 'Ana Souza', 'is_active' => true]);

        $this->expectException(AgentToolFailure::class);
        $this->expectExceptionMessage('Nothing would change');

        $this->propose(UpdateAdminTool::class, ['admin' => $target->email, 'name' => 'Ana Souza', 'active' => true]);
    }

    // ---------------------------------------------------------- administrators

    public function test_you_cannot_delete_or_deactivate_yourself(): void
    {
        try {
            $this->propose(DeleteAdminTool::class, ['admin' => $this->actor->email]);
            $this->fail('Deleting yourself was proposed.');
        } catch (AgentToolFailure $e) {
            $this->assertStringContainsString('your own account', $e->getMessage());
        }

        $this->expectException(AgentToolFailure::class);
        $this->propose(UpdateAdminTool::class, ['admin' => $this->actor->email, 'active' => false]);
    }

    public function test_the_organisation_owner_is_never_deleted_and_changed_only_by_the_owner(): void
    {
        $owner = Admin::factory()->create(['is_tenant_owner' => true, 'is_active' => true]);

        foreach ([[DeleteAdminTool::class, []], [UpdateAdminTool::class, ['name' => 'Renamed']]] as [$tool, $extra]) {
            try {
                $this->propose($tool, ['admin' => $owner->email, ...$extra]);
                $this->fail("{$tool} was proposed for the owner.");
            } catch (AgentToolFailure $e) {
                $this->assertStringContainsString('owner', $e->getMessage());
            }
        }

        $this->assertSame(0, AgentAction::count());
    }

    public function test_a_rule_that_starts_to_apply_after_the_proposal_is_checked_again_at_the_click(): void
    {
        $target = Admin::factory()->create(['is_active' => true]);
        $id = $this->propose(DeleteAdminTool::class, ['admin' => $target->email])['action_id'];

        // She becomes the organisation owner before the card is confirmed.
        Admin::whereKey($target->id)->update(['is_tenant_owner' => true]);

        $this->confirm($id)->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertNotNull(Admin::find($target->id));
    }

    public function test_deleting_an_administrator(): void
    {
        $target = Admin::factory()->create(['name' => 'Bruno', 'is_active' => true]);
        $id = $this->propose(DeleteAdminTool::class, ['admin' => $target->email])['action_id'];

        $this->confirm($id)
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.effect', 'delete');

        $this->assertNull(Admin::find($target->id));
    }

    // ------------------------------------------------------------------- roles

    public function test_a_role_gains_and_loses_permissions_and_that_needs_role_manage(): void
    {
        $role = Role::create(['slug' => 'support', 'name' => 'Support', 'description' => '', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', ['user-read', 'user-delete'])->pluck('id'));

        $limited = $this->admin(['role-update']);
        $id = $this->propose(UpdateRoleTool::class, [
            'role' => 'support',
            'add_permissions' => ['appointment-read'],
            'remove_permissions' => ['user-delete'],
        ], $limited)['action_id'];

        $this->confirm($id, as: $limited)->assertStatus(403);

        $limited->roles()->first()->permissions()->attach(Permission::where('slug', 'role-manage')->value('id'));
        $this->confirm($id, as: $limited->refresh())->assertOk()->assertJsonPath('data.status', 'confirmed');

        $this->assertEqualsCanonicalizing(['appointment-read', 'user-read'], $role->permissions()->pluck('slug')->all());
    }

    public function test_a_description_edit_keeps_the_roles_slug(): void
    {
        $role = Role::create(['slug' => 'field-team', 'name' => 'Sales people', 'description' => 'old', 'is_active' => true]);
        $id = $this->propose(UpdateRoleTool::class, ['role' => 'field-team', 'description' => 'new'])['action_id'];

        $this->confirm($id)->assertOk();

        $this->assertSame('field-team', $role->fresh()->slug);
        $this->assertSame('new', $role->fresh()->description);
    }

    public function test_super_admin_and_a_role_you_hold_are_refused(): void
    {
        $superAdmin = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'description' => '', 'is_active' => true]);

        foreach ([[UpdateRoleTool::class, ['description' => 'x']], [DeleteRoleTool::class, []]] as [$tool, $extra]) {
            try {
                $this->propose($tool, ['role' => $superAdmin->slug, ...$extra]);
                $this->fail("{$tool} was proposed for super-admin.");
            } catch (AgentToolFailure $e) {
                $this->assertStringContainsString('super-admin', $e->getMessage());
            }
        }

        $this->expectException(AgentToolFailure::class);
        $this->expectExceptionMessage('remove your own access');
        $this->propose(DeleteRoleTool::class, ['role' => $this->actor->roles()->first()->slug]);
    }

    public function test_deleting_a_role_says_who_holds_it(): void
    {
        $role = Role::create(['slug' => 'interns', 'name' => 'Interns', 'description' => '', 'is_active' => true]);
        $holder = Admin::factory()->create(['name' => 'Carla', 'is_active' => true]);
        $holder->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => $this->actor->id, 'is_active' => true]);

        $id = $this->propose(DeleteRoleTool::class, ['role' => 'Interns'])['action_id'];
        $this->assertSame('1: Carla', AgentAction::find($id)->summary[2]['value']);

        $this->confirm($id)->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertNull(Role::find($role->id));
    }

    // ------------------------------------------------------------ appointments

    public function test_moving_an_appointment_keeps_its_length(): void
    {
        $appointment = $this->appointment();
        $id = $this->propose(UpdateAppointmentTool::class, [
            'appointment' => $appointment->id,
            'date' => '2026-12-11',
            'start_time' => '14:00',
        ])['action_id'];

        $this->confirm($id)->assertOk()->assertJsonPath('data.status', 'confirmed');

        $appointment->refresh();
        $this->assertSame('2026-12-11 14:00', $appointment->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-11 15:30', $appointment->ends_at->format('Y-m-d H:i'));
    }

    public function test_an_appointment_in_someone_elses_agenda_cannot_be_changed_or_deleted(): void
    {
        // The actor has no appointment-read-all, so a colleague's appointment
        // is private to them: the same rule the agenda masks with.
        $colleague = Admin::factory()->create(['is_active' => true]);
        $appointment = $this->appointment(['assigned_admin_id' => $colleague->id, 'created_by_admin_id' => $colleague->id]);

        foreach ([[UpdateAppointmentTool::class, ['title' => 'Mine now']], [DeleteAppointmentTool::class, []]] as [$tool, $extra]) {
            try {
                $this->propose($tool, ['appointment' => $appointment->id, ...$extra]);
                $this->fail("{$tool} was proposed for someone else's appointment.");
            } catch (AgentToolFailure $e) {
                $this->assertStringContainsString('another person', $e->getMessage());
            }
        }

        $this->assertSame('Visit', $appointment->fresh()->title);
    }

    public function test_an_appointment_reassigned_away_before_the_click_is_not_deleted(): void
    {
        $appointment = $this->appointment();
        $id = $this->propose(DeleteAppointmentTool::class, ['appointment' => $appointment->id])['action_id'];

        $appointment->update(['assigned_admin_id' => Admin::factory()->create()->id]);

        $this->confirm($id)->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertNotNull(Appointment::find($appointment->id));
    }

    public function test_deleting_an_appointment(): void
    {
        $appointment = $this->appointment();
        $id = $this->propose(DeleteAppointmentTool::class, ['appointment' => $appointment->id])['action_id'];

        $this->confirm($id)->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertNull(Appointment::find($appointment->id));
    }

    public function test_an_appointment_can_be_named_by_its_exact_title(): void
    {
        // People name a meeting, not an id, and a small model passes the
        // title where the id belongs.
        $appointment = $this->appointment(['title' => 'Visita teste']);

        $id = $this->propose(DeleteAppointmentTool::class, ['appointment' => 'visita TESTE'])['action_id'];

        $this->assertSame((string) $appointment->id, AgentAction::find($id)->arguments['target_id']);
    }

    public function test_a_title_never_reaches_an_appointment_the_person_cannot_read(): void
    {
        // A title search that found a private row would confirm it exists
        // (and leak its id and date in the "which one?" message).
        $colleague = Admin::factory()->create(['is_active' => true]);
        $this->appointment(['title' => 'Acme deal', 'assigned_admin_id' => $colleague->id, 'created_by_admin_id' => $colleague->id]);

        try {
            $this->propose(DeleteAppointmentTool::class, ['appointment' => 'Acme deal']);
            $this->fail('A private appointment was found by its title.');
        } catch (AgentToolFailure $e) {
            $this->assertStringContainsString('No appointment this person can see', $e->getMessage());
        }

        // Two of their own with that title: the model is told to ask which.
        $this->appointment(['title' => 'Acme deal']);
        $this->appointment(['title' => 'Acme deal', 'starts_at' => '2026-12-12 09:00:00', 'ends_at' => '2026-12-12 10:00:00']);

        $this->expectException(AgentToolFailure::class);
        $this->expectExceptionMessage('2 appointments are titled "Acme deal"');
        $this->propose(UpdateAppointmentTool::class, ['appointment' => 'Acme deal', 'title' => 'X']);
    }

    // --------------------------------------------------------------- templates

    public function test_a_pdf_template_can_be_named_and_each_language_is_its_own(): void
    {
        $english = $this->pdfTemplate();
        $id = $this->propose(DeletePdfTemplateTool::class, ['template' => 'Visit report'])['action_id'];
        $this->assertSame((string) $english->id, AgentAction::find($id)->arguments['target_id']);

        $this->pdfTemplate(['locale' => 'pt']);

        $this->expectException(AgentToolFailure::class);
        $this->expectExceptionMessage('one per language');
        $this->propose(DeletePdfTemplateTool::class, ['template' => 'Visit report']);
    }

    public function test_new_content_replaces_a_pdf_template_and_can_be_previewed_first(): void
    {
        $template = $this->pdfTemplate();
        $id = $this->propose(UpdatePdfTemplateTool::class, [
            'template' => $template->id,
            'title' => 'Visit report',
            'body' => "## Summary\nAll good.",
        ])['action_id'];

        Sanctum::actingAs($this->actor);
        $this->getJson("/api/admin/agent-actions/{$id}")->assertJsonPath('data.has_preview', true);
        $this->assertStringStartsWith('%PDF', $this->get("/api/admin/agent-actions/{$id}/preview")->getContent());
        $this->assertSame('<h1>Old</h1>', $template->fresh()->body);

        $this->confirm($id)->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertStringContainsString('<h2>Summary</h2>', $template->fresh()->body);
    }

    public function test_a_rename_has_no_preview(): void
    {
        $template = $this->pdfTemplate();
        $id = $this->propose(UpdatePdfTemplateTool::class, ['template' => $template->id, 'name' => 'Report'])['action_id'];

        Sanctum::actingAs($this->actor);
        $this->getJson("/api/admin/agent-actions/{$id}")->assertJsonPath('data.has_preview', false);
    }

    public function test_system_and_positioned_templates_are_refused(): void
    {
        $system = $this->pdfTemplate(['key' => 'welcome', 'type' => 'email']);
        $positioned = $this->pdfTemplate(['body_format' => 'positions', 'body' => '{}']);

        foreach ([[UpdatePdfTemplateTool::class, ['name' => 'X']], [DeletePdfTemplateTool::class, []]] as [$tool, $extra]) {
            try {
                $this->propose($tool, ['template' => $system->id, ...$extra]);
                $this->fail("{$tool} was proposed for a system template.");
            } catch (AgentToolFailure $e) {
                $this->assertStringContainsString('not a PDF template', $e->getMessage());
            }
        }

        $this->expectException(AgentToolFailure::class);
        $this->expectExceptionMessage('template editor');
        $this->propose(UpdatePdfTemplateTool::class, ['template' => $positioned->id, 'title' => 'T', 'body' => 'B']);
    }

    public function test_deleting_a_pdf_template(): void
    {
        $template = $this->pdfTemplate();
        $id = $this->propose(DeletePdfTemplateTool::class, ['template' => $template->id])['action_id'];

        $this->confirm($id)->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertNull(Template::find($template->id));
    }

    // ------------------------------------------------------------- the catalogue

    public function test_chat_agents_never_get_a_tool_that_changes_or_deletes(): void
    {
        // Only the panel helper is offered these. The general catalogue is
        // what every chat agent on a plan gets.
        $catalogue = (new \ReflectionClassConstant(AgentToolSeeder::class, 'CATALOGUE'))->getValue();

        foreach ($catalogue as $entry) {
            $this->assertFalse(
                is_subclass_of($entry['handler'], ChangingTool::class),
                "{$entry['handler']} changes or deletes records and must not be in the chat agents' catalogue."
            );
        }
    }
}
