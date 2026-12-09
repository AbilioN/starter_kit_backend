<?php

namespace Tests\Feature\DataTransfer;

use App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase;
use App\Domain\CustomFields\CustomFieldStates;
use App\Infrastructure\CustomFields\CatalogueLoader;
use App\Infrastructure\DataTransfer\SpreadsheetReader;
use App\Models\Admin;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use App\Models\AuditLog;
use App\Models\DataExport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AgendaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;
use ZipArchive;

/**
 * Exports (CRM roadmap 3.2): through the projector, behind a password, owned
 * by one person, gone in a day — and written down every time.
 */
class ExportTest extends TenantTestCase
{
    private const PASSWORD = 'correct horse battery';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('exports');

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
    private function adminWith(array $permissions, string $role): Admin
    {
        $admin = Admin::factory()->create(['is_super_admin' => false, 'is_active' => true]);

        $r = Role::firstOrCreate(['slug' => $role], ['name' => ucfirst($role), 'description' => $role, 'is_active' => true]);
        $r->permissions()->syncWithoutDetaching(Permission::whereIn('slug', $permissions)->pluck('id'));
        $admin->roles()->attach($r->id, ['assigned_at' => now(), 'assigned_by' => $admin->id, 'is_active' => true]);

        return $admin->refresh();
    }

    private function appointment(string $title, ?Admin $assignee, string $day): Appointment
    {
        return Appointment::create([
            'title' => $title,
            'appointment_type_id' => AppointmentType::where('slug', 'visit')->value('id'),
            'appointment_status_id' => AppointmentStatus::where('slug', 'scheduled')->value('id'),
            'starts_at' => "{$day} 10:00:00",
            'ends_at' => "{$day} 11:00:00",
            'assigned_admin_id' => $assignee?->id,
            'created_by_admin_id' => $assignee?->id,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function requestExport(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/admin/exports', [
            'host' => 'appointments',
            'columns' => ['title', 'starts_at', 'status'],
            'format' => 'xlsx',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            ...$overrides,
        ]);
    }

    /** @return array<int, array<int, mixed>> the rows of the spreadsheet inside the archive */
    private function openArchive(string $zipPath, string $password): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $zip->setPassword($password);

        $name = $zip->getNameIndex(0);
        $content = $zip->getFromIndex(0);
        $zip->close();

        $this->assertNotFalse($content, 'The archive did not open with the password.');

        $path = sys_get_temp_dir().'/'.$name;
        file_put_contents($path, $content);

        $rows = [];

        foreach (app(SpreadsheetReader::class)->rows($path, pathinfo($name, PATHINFO_EXTENSION)) as [, $cells]) {
            $rows[] = $cells;
        }

        unlink($path);

        return $rows;
    }

    public function test_an_export_holds_only_what_its_reader_may_read_and_opens_only_with_the_password(): void
    {
        $rep = $this->adminWith(['data-export', 'appointment-read'], 'rep');
        $colleague = Admin::factory()->create(['is_active' => true]);

        Schema::connection('tenant')->table('appointments', function ($table) {
            $table->string('cf_1', 190)->nullable();
            $table->string('cf_2', 190)->nullable();
        });
        $this->defineField('Reference');
        $this->defineField('Margin', ['hidden' => [Role::where('slug', 'rep')->value('id')]]);

        foreach (['2026-03-03', '2026-03-01', '2026-03-02'] as $i => $day) {
            $mine = $this->appointment("Mine {$i}", $rep, $day);
            $mine->setTenantFieldValues(['cf_1' => "REF-{$i}", 'cf_2' => 'secret margin'], ['cf_1', 'cf_2']);
            $mine->save();
        }
        $this->appointment('Theirs A', $colleague, '2026-03-01');
        $this->appointment('Theirs B', $colleague, '2026-03-02');

        Sanctum::actingAs($rep);

        // A hidden field cannot be asked for by name.
        $this->requestExport(['columns' => ['title', 'cf_2']])->assertStatus(422)->assertJsonValidationErrors('columns');

        $columns = collect($this->getJson('/api/admin/exports/columns?host=appointments')->assertOk()->json('data.columns'))->pluck('key');
        $this->assertContains('cf_1', $columns);
        $this->assertNotContains('cf_2', $columns);

        $id = $this->requestExport(['columns' => ['title', 'starts_at', 'status', 'cf_1']])->assertStatus(202)->json('data.id');

        $this->getJson("/api/admin/exports/{$id}")->assertOk()
            ->assertJsonPath('data.state', 'ready')
            ->assertJsonPath('data.row_count', 3)
            // The colleague's two rows were left out, and the export says so.
            ->assertJsonPath('data.withheld_count', 2);

        $download = $this->get("/api/admin/exports/{$id}/download")->assertOk();
        $zipPath = $download->baseResponse->getFile()->getPathname();

        // Wrong password, nothing.
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $zip->setPassword('wrong password');
        $this->assertFalse(@$zip->getFromIndex(0));
        $zip->close();

        $rows = $this->openArchive($zipPath, self::PASSWORD);

        $this->assertSame(['Title', 'Start', 'Status', 'Reference'], $rows[0]);
        // In date order, whatever order they were created in.
        $this->assertSame(['Mine 1', '2026-03-01 10:00', 'Scheduled', 'REF-1'], $rows[1]);
        $this->assertCount(4, $rows);
        $this->assertStringNotContainsString('secret margin', json_encode($rows));
        $this->assertStringNotContainsString('Theirs', json_encode($rows));

        // The password is nowhere at rest.
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(DataExport::findOrFail($id)->getAttributes()));
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(DB::table('audit_logs')->get()));

        $created = AuditLog::where('action', 'export.created')->where('model_id', $id)->firstOrFail();
        $this->assertSame(3, $created->new_values['rows']);
        $this->assertSame(DataExport::findOrFail($id)->sha256, $created->new_values['sha256']);
        $this->assertTrue(AuditLog::where('action', 'export.downloaded')->where('model_id', $id)->exists());
    }

    public function test_an_export_belongs_to_its_requester_alone_and_expires(): void
    {
        $owner = Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]);
        $this->appointment('One', $owner, '2026-03-01');

        Sanctum::actingAs($owner);
        $id = $this->requestExport()->assertStatus(202)->json('data.id');

        // Not even another super admin.
        Sanctum::actingAs(Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]));
        $this->getJson("/api/admin/exports/{$id}")->assertNotFound();
        $this->get("/api/admin/exports/{$id}/download", ['Accept' => 'application/json'])->assertNotFound();
        $this->getJson('/api/admin/exports')->assertOk()->assertJsonCount(0, 'data');

        $path = DataExport::findOrFail($id)->file_path;
        $this->travel(25)->hours();
        Artisan::call('data-transfer:prune');

        $export = DataExport::findOrFail($id);
        $this->assertSame('expired', $export->state);
        $this->assertNull($export->file_path);
        $this->assertFileDoesNotExist(storage_path('app/private/data-transfer/'.$path));

        Sanctum::actingAs($owner);
        $this->get("/api/admin/exports/{$id}/download", ['Accept' => 'application/json'])->assertStatus(409);
    }

    public function test_users_export_as_csv_with_a_filter_and_no_formula_survives(): void
    {
        Sanctum::actingAs(Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]));

        User::factory()->create(['name' => 'Ana Souza', 'email' => 'ana@example.com']);
        User::factory()->create(['name' => '=HYPERLINK("http://evil","ana")', 'email' => 'x@example.com']);
        User::factory()->create(['name' => 'Bruno', 'email' => 'bruno@example.com']);

        $id = $this->requestExport([
            'host' => 'users',
            'columns' => ['name', 'email'],
            'format' => 'csv',
            'filters' => ['search' => 'ana'],
        ])->assertStatus(202)->json('data.id');

        $this->assertSame(2, DataExport::findOrFail($id)->row_count);

        $zipPath = $this->get("/api/admin/exports/{$id}/download")->assertOk()->baseResponse->getFile()->getPathname();

        $zip = new ZipArchive;
        $zip->open($zipPath);
        $zip->setPassword(self::PASSWORD);
        $csv = $zip->getFromIndex(0);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'Excel needs the BOM to read UTF-8.');
        $this->assertStringContainsString('Ana Souza', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('Bruno', $csv);
    }

    public function test_exporting_needs_its_own_permission_and_the_entitys(): void
    {
        Sanctum::actingAs($this->adminWith(['appointment-read'], 'reader'));
        $this->requestExport()->assertForbidden();

        Sanctum::actingAs($this->adminWith(['data-export'], 'exporter'));
        $this->requestExport()->assertForbidden();

        // And a password worth the name, typed twice.
        Sanctum::actingAs(Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]));
        $this->requestExport(['password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->requestExport(['password_confirmation' => 'something else'])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    /** @param array<string, array<int, string>> $roleRules */
    private function defineField(string $label, array $roleRules = []): void
    {
        $definition = app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: 'appointments',
            fieldType: 'text',
            labels: ['en' => ['label' => $label]],
            isFilterable: false,
            roleRules: $roleRules,
            presentation: [],
        );

        $definition->update(['state' => CustomFieldStates::LIVE]);
        CatalogueLoader::forget();
    }
}
