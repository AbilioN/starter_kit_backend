<?php

namespace Tests\Feature\DataTransfer;

use App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase;
use App\Domain\CustomFields\CustomFieldStates;
use App\Infrastructure\CustomFields\CatalogueLoader;
use App\Infrastructure\DataTransfer\ExportFileWriter;
use App\Models\Admin;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use App\Models\AuditLog;
use App\Models\DataImport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AgendaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * The import wizard (CRM roadmap 3.1), driven through the API the panel uses:
 * upload, map, dry run, import, undo. The queue is synchronous here, so every
 * 202 has already finished by the time the next line runs.
 */
class ImportTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('imports');

        Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => AgendaSeeder::class, '--force' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/private/data-transfer'));

        parent::tearDown();
    }

    /** @param array<int, string> $permissions */
    private function adminWith(array $permissions, string $role = 'importer'): Admin
    {
        $admin = Admin::factory()->create(['is_super_admin' => false, 'is_active' => true]);

        $r = Role::firstOrCreate(['slug' => $role], ['name' => ucfirst($role), 'description' => $role, 'is_active' => true]);
        $r->permissions()->syncWithoutDetaching(Permission::whereIn('slug', $permissions)->pluck('id'));
        $admin->roles()->attach($r->id, ['assigned_at' => now(), 'assigned_by' => $admin->id, 'is_active' => true]);

        return $admin->refresh();
    }

    private function userImporter(): Admin
    {
        return $this->adminWith(['data-import', 'user-create', 'user-delete', 'user-read']);
    }

    private function csv(string $content, string $name = 'people.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /** @param array<int, array<int, mixed>> $rows */
    private function xlsx(array $header, array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        app(ExportFileWriter::class)->write($path, 'xlsx', $header, $rows);

        return new UploadedFile($path, 'agenda.xlsx', null, null, true);
    }

    private function upload(string $host, UploadedFile $file): DataImport
    {
        $id = $this->post('/api/admin/imports', ['host' => $host, 'file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(202)
            ->json('data.id');

        return DataImport::findOrFail($id);
    }

    public function test_a_spreadsheet_from_portuguese_excel_is_read_mapped_checked_and_imported(): void
    {
        Notification::fake();
        $admin = $this->userImporter();
        Sanctum::actingAs($admin);

        User::factory()->create(['email' => 'existing@example.com']);

        // What Excel set to Portuguese actually writes: semicolons and
        // Windows-1252.
        $content = mb_convert_encoding(implode("\r\n", [
            'Nome;E-mail;Idioma',
            'João Silva;joao@example.com;pt-BR',
            'Ana;not-an-email;',
            'Bia;existing@example.com;en',
            'Carla;carla@example.com;',
            'Carla de novo;CARLA@example.com;',
        ]), 'Windows-1252', 'UTF-8');

        $import = $this->upload('users', $this->csv($content));

        $detail = $this->getJson("/api/admin/imports/{$import->id}")->assertOk();
        $detail->assertJsonPath('data.state', 'mapping')
            ->assertJsonPath('data.total_rows', 5)
            ->assertJsonPath('data.columns', ['Nome', 'E-mail', 'Idioma'])
            ->assertJsonPath('data.sample.0.cells.0', 'João Silva')
            // The header names are recognised in Portuguese.
            ->assertJsonPath('data.mapping', ['0' => 'name', '1' => 'email', '2' => 'locale'])
            ->assertJsonPath('data.mapping_is_suggestion', true);

        $this->postJson("/api/admin/imports/{$import->id}/dry-run", [
            'mapping' => $detail->json('data.mapping'),
        ])->assertStatus(202);

        $checked = $this->getJson("/api/admin/imports/{$import->id}")->assertOk()
            ->assertJsonPath('data.state', 'validated')
            ->assertJsonPath('data.valid_count', 2)
            ->assertJsonPath('data.error_count', 3);

        $errors = collect($checked->json('data.errors_preview'))->keyBy('line');
        $this->assertStringContainsString('not a valid e-mail', $errors[3]['errors'][0]);
        $this->assertStringContainsString('already exists', $errors[4]['errors'][0]);
        $this->assertStringContainsString('line 5', $errors[6]['errors'][0]);

        // Nothing was written by the dry run.
        $this->assertSame(1, User::count());

        $this->postJson("/api/admin/imports/{$import->id}/run")->assertStatus(202);

        $this->getJson("/api/admin/imports/{$import->id}")->assertOk()
            ->assertJsonPath('data.state', 'completed')
            ->assertJsonPath('data.created_count', 2)
            ->assertJsonPath('data.error_count', 3);

        $joao = User::where('email', 'joao@example.com')->firstOrFail();
        $this->assertSame('João Silva', $joao->name);
        $this->assertSame('pt', $joao->locale);
        $this->assertNotNull($joao->email_verified_at);

        // Nobody was e-mailed, and the working copy is gone.
        Notification::assertNothingSent();
        $this->assertNull($import->refresh()->working_path);

        $this->assertTrue(AuditLog::where('action', 'import.completed')->where('model_id', $import->id)->exists());
        // The users themselves are audited as created BY the importer.
        $this->assertTrue(AuditLog::where('action', 'created')->where('model_id', $joao->id)->where('user_id', $admin->id)->exists());
    }

    public function test_undo_removes_what_was_not_touched_and_keeps_what_was(): void
    {
        Sanctum::actingAs($this->userImporter());

        $import = $this->upload('users', $this->csv("name,email\nA,a@example.com\nB,b@example.com\nC,c@example.com"));
        $this->postJson("/api/admin/imports/{$import->id}/dry-run", ['mapping' => ['0' => 'name', '1' => 'email']])->assertStatus(202);
        $this->postJson("/api/admin/imports/{$import->id}/run")->assertStatus(202);

        // Since the import: B signed in, C was edited.
        $this->travel(5)->minutes();
        User::where('email', 'b@example.com')->update(['last_seen_at' => now()]);
        User::where('email', 'c@example.com')->firstOrFail()->update(['name' => 'Carla']);

        // A colleague undoes it: the history is shared.
        Sanctum::actingAs($this->userImporter());
        $this->postJson("/api/admin/imports/{$import->id}/undo")->assertStatus(202);

        $import->refresh();
        $this->assertSame('undone', $import->state);
        // assertEquals: a MySQL JSON column does not keep key order.
        $this->assertEquals(['removed' => 1, 'kept' => 2, 'gone' => 0], $import->undo_summary);

        // Deleted for good, so the corrected file can be imported again.
        $this->assertFalse(User::withTrashed()->where('email', 'a@example.com')->exists());
        $this->assertTrue(User::where('email', 'b@example.com')->exists());

        $again = $this->upload('users', $this->csv("name,email\nA,a@example.com"));
        $this->postJson("/api/admin/imports/{$again->id}/dry-run", ['mapping' => ['0' => 'name', '1' => 'email']])->assertStatus(202);
        $this->assertSame(1, $again->refresh()->valid_count);

        $this->assertTrue(AuditLog::where('action', 'import.undone')->where('model_id', $import->id)->exists());

        // Undoing twice is refused, not repeated.
        $this->postJson("/api/admin/imports/{$import->id}/undo")->assertStatus(409);
    }

    public function test_the_agenda_is_imported_from_xlsx_with_names_instead_of_ids(): void
    {
        $owner = Admin::factory()->create(['is_super_admin' => true, 'is_active' => true, 'email' => 'owner@example.com']);
        $rep = Admin::factory()->create(['is_active' => true, 'name' => 'Vera Lima', 'email' => 'vera@example.com']);
        Sanctum::actingAs($owner);

        Schema::connection('tenant')->table('appointments', function ($table) {
            $table->integer('cf_1')->nullable();
            $table->string('cf_2', 64)->nullable();
        });
        $this->defineField('integer', ['en' => ['label' => 'Area (m2)'], 'pt' => ['label' => 'Área (m2)']]);
        $this->defineField('select', ['en' => ['label' => 'Channel']], ['items' => ['options' => [
            ['key' => 'phone', 'labels' => ['en' => 'Phone', 'pt' => 'Telefone']],
            ['key' => 'web', 'labels' => ['en' => 'Website', 'pt' => 'Site']],
        ]]]);

        $import = $this->upload('appointments', $this->xlsx(
            ['Título', 'Data', 'Hora', 'Tipo', 'Situação', 'Responsável', 'Área (m2)', 'Canal'],
            [
                ['Visita Sr. Pedro', '15/03/2026', '14:30', 'VISIT', null, 'vera@example.com', '1.250', 'Telefone'],
                ['Reunião', '2026-03-16T09:00:00', null, 'Meeting', 'Confirmed', 'Vera Lima', 80, 'web'],
                ['Feriado', '17/03/2026', null, 'Task', 'Done', null, null, null],
                ['Sem tipo', '18/03/2026', '10:00', 'Inexistente', null, 'ninguem@example.com', 'muito', 'Fax'],
            ],
        ));

        $detail = $this->getJson("/api/admin/imports/{$import->id}")->assertOk();
        $this->assertSame(['type', 'status'], array_keys($detail->json('data.default_choices')));

        $scheduled = AppointmentStatus::where('slug', 'scheduled')->value('id');

        $this->postJson("/api/admin/imports/{$import->id}/dry-run", [
            'mapping' => ['0' => 'title', '1' => 'starts_at', '2' => 'start_time', '3' => 'type', '4' => 'status', '5' => 'assigned_to', '6' => 'cf_1', '7' => 'cf_2'],
            'options' => ['date_order' => 'dmy', 'decimal' => 'comma', 'defaults' => ['status' => $scheduled]],
        ])->assertStatus(202);

        $import->refresh();
        $this->assertSame(3, $import->valid_count);
        $this->assertSame(1, $import->error_count);

        // Every problem on the line is reported at once, by field name.
        $errors = $this->getJson("/api/admin/imports/{$import->id}/lines?status=error")->json('data.0.errors');
        $this->assertCount(4, $errors, implode(' | ', $errors));
        $this->assertStringContainsString('Area (m2) must be a whole number', implode(' | ', $errors));

        $this->postJson("/api/admin/imports/{$import->id}/run")->assertStatus(202);
        $this->assertSame(3, Appointment::count());

        $visit = Appointment::where('title', 'Visita Sr. Pedro')->firstOrFail();
        $this->assertSame('2026-03-15 14:30', $visit->starts_at->format('Y-m-d H:i'));
        // A visit usually lasts 90 minutes (the type says so) and nothing in
        // the sheet said otherwise.
        $this->assertSame('2026-03-15 16:00', $visit->ends_at->format('Y-m-d H:i'));
        $this->assertSame(AppointmentType::where('slug', 'visit')->value('id'), $visit->appointment_type_id);
        $this->assertSame($scheduled, $visit->appointment_status_id);
        $this->assertSame($rep->id, $visit->assigned_admin_id);
        $this->assertSame($owner->id, $visit->created_by_admin_id);
        $this->assertSame(1250, (int) $visit->tenantFieldValues()['cf_1']);
        $this->assertSame('phone', $visit->tenantFieldValues()['cf_2']);

        $holiday = Appointment::where('title', 'Feriado')->firstOrFail();
        $this->assertTrue($holiday->all_day);
        $this->assertSame('2026-03-17 23:59:59', $holiday->ends_at->format('Y-m-d H:i:s'));

        // The status history names the importer, not nobody.
        $this->assertSame($owner->id, DB::table('appointment_status_history')->where('appointment_id', $visit->id)->value('changed_by_admin_id'));

        // Undo soft-deletes, like a delete from the agenda.
        $this->postJson("/api/admin/imports/{$import->id}/undo")->assertStatus(202);
        $this->assertSame(0, Appointment::count());
        $this->assertSame(3, Appointment::withTrashed()->count());
    }

    public function test_a_mapping_that_would_fail_every_row_is_refused_up_front(): void
    {
        Sanctum::actingAs($this->userImporter());
        $import = $this->upload('users', $this->csv("name,email\nA,a@example.com"));

        // E-mail is required and not mapped.
        $this->postJson("/api/admin/imports/{$import->id}/dry-run", ['mapping' => ['0' => 'name']])
            ->assertStatus(422)->assertJsonValidationErrors('mapping');

        // Two columns into one field.
        $this->postJson("/api/admin/imports/{$import->id}/dry-run", ['mapping' => ['0' => 'email', '1' => 'email']])
            ->assertStatus(422)->assertJsonValidationErrors('mapping.1');

        // A field that does not exist for this person.
        $this->postJson("/api/admin/imports/{$import->id}/dry-run", ['mapping' => ['0' => 'name', '1' => 'password']])
            ->assertStatus(422)->assertJsonValidationErrors('mapping.1');

        // Importing before the check.
        $this->postJson("/api/admin/imports/{$import->id}/run")->assertStatus(409);
    }

    public function test_a_hidden_custom_field_is_not_an_import_target(): void
    {
        $admin = $this->adminWith(['data-import', 'appointment-create', 'appointment-read']);
        Sanctum::actingAs($admin);

        Schema::connection('tenant')->table('appointments', fn ($t) => $t->string('cf_1', 190)->nullable());
        $this->defineField('text', ['en' => ['label' => 'Internal note']], [], [
            'hidden' => [Role::where('slug', 'importer')->value('id')],
        ]);

        $import = $this->upload('appointments', $this->csv("title,start,note\nA,2026-03-15 10:00,secret"));
        $targets = collect($this->getJson("/api/admin/imports/{$import->id}")->json('data.targets'))->pluck('key');

        $this->assertNotContains('cf_1', $targets);

        $this->postJson("/api/admin/imports/{$import->id}/dry-run", [
            'mapping' => ['0' => 'title', '1' => 'starts_at', '2' => 'cf_1'],
            'options' => ['defaults' => [
                'type' => AppointmentType::where('slug', 'visit')->value('id'),
                'status' => AppointmentStatus::where('slug', 'scheduled')->value('id'),
            ]],
        ])->assertStatus(422)->assertJsonValidationErrors('mapping.2');
    }

    public function test_chunks_chain_and_duplicates_are_caught_across_them(): void
    {
        config(['data_transfer.chunk_rows' => 2]);
        Sanctum::actingAs($this->userImporter());

        $import = $this->upload('users', $this->csv(implode("\n", [
            'name,email',
            'A,a@example.com', 'B,b@example.com', 'C,c@example.com', 'A again,a@example.com', 'D,d@example.com',
        ])));

        $this->postJson("/api/admin/imports/{$import->id}/dry-run", ['mapping' => ['0' => 'name', '1' => 'email']])->assertStatus(202);
        $import->refresh();
        $this->assertSame(4, $import->valid_count);
        $this->assertSame(1, $import->error_count);
        $this->assertSame(5, $import->processed_rows);

        $this->postJson("/api/admin/imports/{$import->id}/run")->assertStatus(202);
        $this->assertSame(4, $import->refresh()->created_count);
        $this->assertSame(4, User::count());
    }

    public function test_the_dry_run_warns_when_the_file_would_exceed_the_plan(): void
    {
        Setting::create(['key' => 'limits.max_users', 'value' => '2', 'type' => 'integer', 'group' => 'limits', 'label' => 'max_users']);
        Sanctum::actingAs($this->userImporter());

        $import = $this->upload('users', $this->csv("name,email\nA,a@example.com\nB,b@example.com\nC,c@example.com"));
        $this->postJson("/api/admin/imports/{$import->id}/dry-run", ['mapping' => ['0' => 'name', '1' => 'email']])->assertStatus(202);

        $this->assertCount(1, $import->refresh()->warnings);

        $this->postJson("/api/admin/imports/{$import->id}/run")->assertStatus(202);
        $import->refresh();
        $this->assertSame(2, $import->created_count);
        $this->assertSame(1, $import->error_count);
    }

    public function test_each_step_needs_both_permissions_and_the_file_is_its_uploaders(): void
    {
        Sanctum::actingAs($this->adminWith(['user-create'], 'no-import'));
        $this->post('/api/admin/imports', ['host' => 'users', 'file' => $this->csv("name\nA")], ['Accept' => 'application/json'])->assertForbidden();

        Sanctum::actingAs($this->adminWith(['data-import'], 'no-create'));
        $this->post('/api/admin/imports', ['host' => 'users', 'file' => $this->csv("name\nA")], ['Accept' => 'application/json'])->assertForbidden();

        Sanctum::actingAs($this->userImporter());
        $import = $this->upload('users', $this->csv("name,email\nA,a@example.com"));

        // A colleague sees it in the history but not its contents.
        Sanctum::actingAs($this->userImporter());
        $this->getJson('/api/admin/imports')->assertOk()->assertJsonPath('data.0.id', $import->id);
        $this->getJson("/api/admin/imports/{$import->id}")->assertForbidden();
        $this->postJson("/api/admin/imports/{$import->id}/dry-run", ['mapping' => ['0' => 'name', '1' => 'email']])->assertForbidden();
    }

    public function test_an_unreadable_file_fails_with_a_message_not_a_500(): void
    {
        Sanctum::actingAs($this->userImporter());

        $import = $this->upload('users', UploadedFile::fake()->createWithContent('broken.xlsx', 'this is not a zip'));

        $import->refresh();
        $this->assertSame('failed', $import->state);
        $this->assertStringContainsString('could not be read', $import->error_message);
        $this->assertNull($import->source_path);
    }

    /**
     * @param  array<string, array<string, string>>  $labels
     * @param  array<string, array<int, string>>  $roleRules  rule => role ids
     */
    private function defineField(string $type, array $labels, array $presentation = [], array $roleRules = []): void
    {
        $definition = app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: 'appointments',
            fieldType: $type,
            labels: $labels,
            isFilterable: false,
            roleRules: $roleRules,
            presentation: $presentation,
        );

        $definition->update(['state' => CustomFieldStates::LIVE]);
        CatalogueLoader::forget();
    }
}
