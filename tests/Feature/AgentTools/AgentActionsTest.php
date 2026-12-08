<?php

namespace Tests\Feature\AgentTools;

use App\Application\AgentActions\CreateAdminTool;
use App\Application\AgentActions\CreateAppointmentTool;
use App\Application\AgentActions\CreatePdfTemplateTool;
use App\Application\AgentActions\CreateRoleTool;
use App\Application\AgentActions\ProposingTool;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Jobs\ProcessOpenAIResponse;
use App\Models\Admin;
use App\Models\AgentAction;
use App\Models\Appointment;
use App\Models\Assistant;
use App\Models\Chat;
use App\Models\Message;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Template;
use Database\Seeders\AgendaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * The AI helper's writes: a tool proposes, a person confirms.
 *
 * The load-bearing assertions are the negative ones — calling a writing tool
 * writes nothing but the proposal, nobody but the person it was made for can
 * confirm it, the password never reaches the proposal, and the permission is
 * checked again at the click. Written against NON-super admins where it
 * matters: a super admin bypasses every check and would prove nothing.
 */
class AgentActionsTest extends TenantTestCase
{
    private Admin $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsTenant('actions');
        Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => AgendaSeeder::class, '--force' => true]);
        Event::fake();

        $this->owner = $this->admin(['admin-create', 'role-create', 'appointment-create', 'template-create']);
    }

    private function admin(array $permissions): Admin
    {
        $admin = Admin::factory()->create(['is_super_admin' => false, 'is_active' => true]);
        $role = Role::create(['slug' => 'r-'.$admin->id, 'name' => 'R '.$admin->id, 'description' => 'test', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));
        $admin->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => $admin->id, 'is_active' => true]);

        return $admin->refresh();
    }

    private function propose(string $tool, array $arguments, ?Admin $actor = null, string $requestId = 'openai_1'): array
    {
        $context = new AgentToolContext(
            tenantId: 'tenant-under-test',
            actorId: ($actor ?? $this->owner)->id,
            actorType: 'admin',
            chatId: 'chat-1',
            requestId: 'req-1',
            impersonatedBy: null,
            maxRows: 50,
            openaiRequestId: $requestId,
        );

        return app($tool)->execute($arguments, $context)->value;
    }

    public function test_proposing_an_admin_writes_only_the_proposal(): void
    {
        $before = Admin::count();

        $result = $this->propose(CreateAdminTool::class, ['name' => 'Maria Silva', 'email' => 'Maria@Example.test']);

        $this->assertSame('awaiting_confirmation', $result['status']);
        $this->assertSame($before, Admin::count());

        $action = AgentAction::findOrFail($result['action_id']);
        $this->assertSame(AgentAction::PENDING, $action->status);
        $this->assertSame('maria@example.test', $action->arguments['email']);
        $this->assertArrayNotHasKey('password', $action->arguments);
        $this->assertSame('openai_1', $action->openai_request_id);
    }

    public function test_the_same_proposal_twice_in_one_turn_is_one_card(): void
    {
        $first = $this->propose(CreateAdminTool::class, ['name' => 'Maria', 'email' => 'maria@example.test']);
        $second = $this->propose(CreateAdminTool::class, ['name' => 'Maria', 'email' => 'maria@example.test']);

        $this->assertSame($first['action_id'], $second['action_id']);
        $this->assertSame(1, AgentAction::count());
    }

    public function test_a_proposal_naming_an_unknown_role_is_sent_back_to_the_model(): void
    {
        $this->expectException(AgentToolFailure::class);
        $this->expectExceptionMessage('There is no role "Astronaut"');

        $this->propose(CreateAdminTool::class, ['name' => 'Maria', 'email' => 'maria@example.test', 'role' => 'Astronaut']);
    }

    public function test_confirming_creates_the_admin_with_the_password_typed_on_the_card(): void
    {
        $role = Role::where('slug', 'support')->first() ?? Role::create(['slug' => 'support', 'name' => 'Support', 'description' => '', 'is_active' => true]);
        $id = $this->propose(CreateAdminTool::class, ['name' => 'Maria', 'email' => 'maria@example.test', 'role' => $role->slug])['action_id'];

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/agent-actions/{$id}/confirm", ['secrets' => ['password' => 'a-strong-one']])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.result.link', '/admins');

        $created = Admin::where('email', 'maria@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('a-strong-one', $created->password));
        $this->assertTrue($created->roles()->where('roles.id', $role->id)->exists());
        $this->assertStringNotContainsString('a-strong-one', json_encode(AgentAction::find($id)->getAttributes()));
    }

    public function test_a_missing_password_is_a_422_and_the_card_stays_pending(): void
    {
        $id = $this->propose(CreateAdminTool::class, ['name' => 'Maria', 'email' => 'maria@example.test'])['action_id'];

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/agent-actions/{$id}/confirm", ['secrets' => ['password' => 'short']])
            ->assertStatus(422);

        $this->assertSame(AgentAction::PENDING, AgentAction::find($id)->status);
        $this->assertFalse(Admin::where('email', 'maria@example.test')->exists());
    }

    public function test_nobody_else_can_see_or_confirm_a_proposal(): void
    {
        $id = $this->propose(CreateAdminTool::class, ['name' => 'Maria', 'email' => 'maria@example.test'])['action_id'];
        $colleague = $this->admin(['admin-create']);

        Sanctum::actingAs($colleague);
        $this->getJson("/api/admin/agent-actions/{$id}")->assertNotFound();
        $this->postJson("/api/admin/agent-actions/{$id}/confirm", ['secrets' => ['password' => 'a-strong-one']])
            ->assertNotFound();

        $this->assertFalse(Admin::where('email', 'maria@example.test')->exists());
    }

    public function test_the_permission_is_checked_again_when_the_card_is_confirmed(): void
    {
        $id = $this->propose(CreateAdminTool::class, ['name' => 'Maria', 'email' => 'maria@example.test'])['action_id'];

        // The role loses admin-create between the proposal and the click.
        $this->owner->roles()->first()->permissions()->detach(Permission::where('slug', 'admin-create')->value('id'));

        Sanctum::actingAs($this->owner->refresh());
        $this->postJson("/api/admin/agent-actions/{$id}/confirm", ['secrets' => ['password' => 'a-strong-one']])
            ->assertForbidden();

        $this->assertSame(AgentAction::PENDING, AgentAction::find($id)->status);
        $this->assertFalse(Admin::where('email', 'maria@example.test')->exists());
    }

    public function test_a_card_is_decided_once(): void
    {
        $id = $this->propose(CreateAppointmentTool::class, ['title' => 'Visit', 'date' => '2026-09-10', 'start_time' => '10:00'])['action_id'];

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/agent-actions/{$id}/confirm")->assertOk();
        $this->postJson("/api/admin/agent-actions/{$id}/confirm")->assertStatus(409);
        $this->postJson("/api/admin/agent-actions/{$id}/cancel")->assertStatus(409);

        $this->assertSame(1, Appointment::where('title', 'Visit')->count());
    }

    public function test_an_expired_card_cannot_be_confirmed(): void
    {
        $id = $this->propose(CreateAppointmentTool::class, ['title' => 'Visit', 'date' => '2026-09-10', 'start_time' => '10:00'])['action_id'];
        AgentAction::whereKey($id)->update(['expires_at' => now()->subMinute()]);

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/agent-actions/{$id}/confirm")->assertStatus(410);
        $this->getJson("/api/admin/agent-actions/{$id}")->assertJsonPath('data.status', 'expired');

        $this->assertSame(0, Appointment::where('title', 'Visit')->count());
    }

    public function test_cancelling_writes_nothing(): void
    {
        $id = $this->propose(CreateAppointmentTool::class, ['title' => 'Visit', 'date' => '2026-09-10', 'start_time' => '10:00'])['action_id'];

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/agent-actions/{$id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(0, Appointment::where('title', 'Visit')->count());
    }

    public function test_an_appointment_is_created_as_proposed_and_owned_by_the_person_who_confirmed(): void
    {
        $id = $this->propose(CreateAppointmentTool::class, [
            'title' => 'Visit at the Lopes house',
            'date' => '2026-09-10',
            'start_time' => '14:30',
            'duration_minutes' => 45,
            'assignee' => 'me',
            'location_city' => 'Sintra',
        ])['action_id'];

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/agent-actions/{$id}/confirm")->assertOk();

        $appointment = Appointment::where('title', 'Visit at the Lopes house')->firstOrFail();
        $this->assertSame('2026-09-10 14:30', $appointment->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2026-09-10 15:15', $appointment->ends_at->format('Y-m-d H:i'));
        $this->assertSame($this->owner->id, $appointment->assigned_admin_id);
        $this->assertSame($this->owner->id, $appointment->created_by_admin_id);
    }

    public function test_a_badly_written_time_is_sent_back_to_the_model(): void
    {
        $this->expectException(AgentToolFailure::class);
        $this->expectExceptionMessage('HH:MM');

        $this->propose(CreateAppointmentTool::class, ['title' => 'Visit', 'date' => '2026-09-10', 'start_time' => '2pm']);
    }

    public function test_a_role_with_permissions_also_needs_role_manage_at_confirmation(): void
    {
        $id = $this->propose(CreateRoleTool::class, ['name' => 'Sellers', 'permissions' => ['appointment-read']])['action_id'];

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/agent-actions/{$id}/confirm")->assertForbidden();
        $this->assertFalse(Role::where('name', 'Sellers')->exists());

        $this->owner->roles()->first()->permissions()->attach(Permission::where('slug', 'role-manage')->value('id'));
        Sanctum::actingAs($this->owner->refresh());
        $this->postJson("/api/admin/agent-actions/{$id}/confirm")->assertOk();

        $role = Role::where('name', 'Sellers')->firstOrFail();
        $this->assertSame(['appointment-read'], $role->permissions()->pluck('slug')->all());
    }

    public function test_an_unknown_permission_slug_is_sent_back_to_the_model(): void
    {
        $this->expectException(AgentToolFailure::class);
        $this->expectExceptionMessage('Unknown permission slugs: fly-plane');

        $this->propose(CreateRoleTool::class, ['name' => 'Pilots', 'permissions' => ['fly-plane']]);
    }

    public function test_a_pdf_template_is_written_as_text_and_never_as_html(): void
    {
        $this->expectException(AgentToolFailure::class);
        $this->expectExceptionMessage('not HTML');

        $this->propose(CreatePdfTemplateTool::class, [
            'name' => 'Receipt',
            'title' => 'Receipt',
            'body' => '<img src="http://169.254.169.254/latest/meta-data/">',
        ]);
    }

    public function test_a_pdf_template_previews_and_saves_as_an_html_pdf_template(): void
    {
        $id = $this->propose(CreatePdfTemplateTool::class, [
            'name' => 'Visit report',
            'title' => 'Visit report for {first_name} {last_name}',
            'body' => "## Summary\nThe visit went well & on time.\n\n## Next steps\n- Send the quote\n- Call back on {date}",
            'footer' => 'Thank you.',
        ])['action_id'];

        Sanctum::actingAs($this->owner);
        $preview = $this->get("/api/admin/agent-actions/{$id}/preview");
        $preview->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $preview->getContent());

        $this->postJson("/api/admin/agent-actions/{$id}/confirm")->assertOk();

        $template = Template::where('name', 'Visit report')->firstOrFail();
        $this->assertSame('pdf', $template->type);
        $this->assertSame('html', $template->body_format);
        $this->assertStringContainsString('<h2>Next steps</h2>', $template->body);
        $this->assertStringContainsString('<li>Call back on {date}</li>', $template->body);
        $this->assertStringContainsString('went well &amp; on time', $template->body);
    }

    public function test_an_unknown_placeholder_is_sent_back_to_the_model(): void
    {
        $this->expectException(AgentToolFailure::class);
        $this->expectExceptionMessage('Unknown fields: {customer_tax_id}');

        $this->propose(CreatePdfTemplateTool::class, ['name' => 'X', 'title' => 'X', 'body' => 'Tax id: {customer_tax_id}']);
    }

    public function test_the_ai_reply_carries_the_cards_proposed_during_its_turn(): void
    {
        $assistant = Assistant::create(['name' => 'Helper', 'is_active' => true, 'capabilities' => []]);
        $chat = Chat::create(['name' => 'Helper', 'type' => 'private', 'created_by' => $this->owner->id]);
        DB::table('chat_user')->insert([
            ['chat_id' => $chat->id, 'user_id' => $this->owner->id, 'user_type' => 'admin', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['chat_id' => $chat->id, 'user_id' => $assistant->id, 'user_type' => 'assistant', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $mine = $this->propose(CreateAppointmentTool::class, ['title' => 'Visit', 'date' => '2026-09-10', 'start_time' => '10:00'], requestId: 'openai_turn')['action_id'];
        $this->propose(CreateAppointmentTool::class, ['title' => 'Other turn', 'date' => '2026-09-10', 'start_time' => '11:00'], requestId: 'openai_other');

        (new ProcessOpenAIResponse('openai_turn', $chat->id, $this->owner->id, 'I prepared it — confirm the card.'))->handle();

        $message = Message::where('chat_id', $chat->id)->latest()->firstOrFail();
        $this->assertSame([['id' => $mine, 'tool' => 'create_appointment']], $message->metadata['agent_actions']);
    }

    public function test_every_writing_tool_is_a_proposing_tool(): void
    {
        // A writing tool that did not extend ProposingTool would write the
        // moment the model called it. The registry is the list to check.
        foreach (app(\App\Domain\AgentTools\AdminToolRegistry::class)->all() as $tool) {
            if ($tool->isMutating()) {
                $this->assertInstanceOf(ProposingTool::class, $tool, $tool->name());
            }
        }
    }
}
