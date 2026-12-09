<?php

namespace Tests\Feature\Crm;

use App\Infrastructure\DataTransfer\SpreadsheetReader;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\DataImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use ZipArchive;

/**
 * Contacts through the Phase 3 import/export machinery: a tenant's existing
 * spreadsheet of inquiries in on day one, and out only as far as the reader
 * may read.
 */
class ContactsTransferTest extends CrmTestCase
{
    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/private/data-transfer'));

        parent::tearDown();
    }

    public function test_a_contact_spreadsheet_is_imported_and_undone_except_what_was_worked_on(): void
    {
        $rep = $this->adminWith(['data-import', 'contact-create', 'contact-delete', 'contact-read', 'contact-update']);
        $colleague = $this->salesperson();
        Sanctum::actingAs($rep);

        $content = implode("\r\n", [
            'Nome;E-mail;Telefone;Organização;Responsável',
            'Marta Silva;marta@example.pt;+351 912 345 678;;',
            // A family address, twice: two people, not a duplicate.
            'João Costa;familia@example.pt;;;'.$colleague->email,
            'Rita Costa;familia@example.pt;;;',
            ';sem-nome@example.pt;;;',
            'Pedro;not-an-email;abc;;',
            'Nuno;;;;Nobody Known',
        ]);

        $id = $this->post('/api/admin/imports', [
            'host' => 'contacts',
            'file' => UploadedFile::fake()->createWithContent('contactos.csv', $content),
        ], ['Accept' => 'application/json'])->assertStatus(202)->json('data.id');

        $detail = $this->getJson("/api/admin/imports/{$id}")->assertOk()
            ->assertJsonPath('data.state', 'mapping')
            // Recognised from the Portuguese headers.
            ->assertJsonPath('data.mapping', ['0' => 'name', '1' => 'email', '2' => 'phone', '3' => 'organization', '4' => 'assigned_to']);

        $this->postJson("/api/admin/imports/{$id}/dry-run", ['mapping' => $detail->json('data.mapping')])->assertStatus(202);

        $checked = $this->getJson("/api/admin/imports/{$id}")->assertOk()
            ->assertJsonPath('data.state', 'validated')
            ->assertJsonPath('data.valid_count', 3)
            ->assertJsonPath('data.error_count', 3);

        $errors = collect($checked->json('data.errors_preview'))->keyBy('line');
        $this->assertStringContainsString('required', $errors[5]['errors'][0]);
        $this->assertStringContainsString('not a valid e-mail', $errors[6]['errors'][0]);
        $this->assertStringContainsString('not a phone number', $errors[6]['errors'][1]);
        $this->assertStringContainsString('No active administrator', $errors[7]['errors'][0]);

        $this->postJson("/api/admin/imports/{$id}/run")->assertStatus(202);
        $this->getJson("/api/admin/imports/{$id}")->assertOk()->assertJsonPath('data.state', 'completed');

        $this->assertSame(3, Contact::count());
        $marta = Contact::where('name', 'Marta Silva')->sole();
        $this->assertSame('import', $marta->source);
        $this->assertSame('+351912345678', $marta->phone);
        $this->assertSame((string) $colleague->id, (string) Contact::where('name', 'João Costa')->value('assigned_admin_id'));

        // A call logged on Marta since: undo keeps her.
        Activity::create(['contact_id' => $marta->id, 'kind' => 'call', 'occurred_at' => now(), 'admin_id' => $rep->id]);

        $this->postJson("/api/admin/imports/{$id}/undo")->assertStatus(202);

        $this->assertSame(['Marta Silva'], Contact::pluck('name')->all());
        $this->assertSame('undone', DataImport::findOrFail($id)->state);
    }

    public function test_an_export_holds_only_the_contacts_its_reader_may_read(): void
    {
        $rep = $this->adminWith(['data-export', 'contact-read']);
        $colleague = $this->salesperson();

        $this->contact('Mine', $rep, ['email' => 'mine@example.test']);
        $this->contact('Theirs', $colleague, ['email' => 'theirs@example.test']);

        Sanctum::actingAs($rep);

        $id = $this->postJson('/api/admin/exports', [
            'host' => 'contacts',
            'columns' => ['name', 'email', 'source'],
            'format' => 'csv',
            'password' => 'correct horse battery',
            'password_confirmation' => 'correct horse battery',
        ])->assertStatus(202)->json('data.id');

        $this->getJson("/api/admin/exports/{$id}")->assertOk()
            ->assertJsonPath('data.state', 'ready')
            ->assertJsonPath('data.row_count', 1)
            ->assertJsonPath('data.withheld_count', 1);

        $zipPath = $this->get("/api/admin/exports/{$id}/download")->assertOk()->baseResponse->getFile()->getPathname();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $zip->setPassword('correct horse battery');
        $name = $zip->getNameIndex(0);
        $path = sys_get_temp_dir().'/'.$name;
        file_put_contents($path, $zip->getFromIndex(0));
        $zip->close();

        $rows = [];
        foreach (app(SpreadsheetReader::class)->rows($path, 'csv') as [, $cells]) {
            $rows[] = $cells;
        }
        unlink($path);

        $this->assertSame(['Name', 'E-mail', 'Source'], $rows[0]);
        $this->assertSame(['Mine', 'mine@example.test', 'manual'], $rows[1]);
        $this->assertCount(2, $rows);
    }

    public function test_importing_contacts_needs_contact_create(): void
    {
        Sanctum::actingAs($this->adminWith(['data-import', 'contact-read'], 'reader'));

        $this->post('/api/admin/imports', [
            'host' => 'contacts',
            'file' => UploadedFile::fake()->createWithContent('c.csv', "Name\nA"),
        ], ['Accept' => 'application/json'])->assertForbidden();
    }
}
