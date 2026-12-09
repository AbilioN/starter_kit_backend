<?php

namespace Tests\Feature\Crm;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use Laravel\Sanctum\Sanctum;

/**
 * Contacts (root docs/27 §4): the agenda's row rule on a new noun, and the
 * refusals that keep a contact's history intact.
 */
class ContactsTest extends CrmTestCase
{
    public function test_every_tenant_starts_with_one_default_pipeline(): void
    {
        // Inserted by the migration, so provisioning and the e2e reset both
        // get it without a seeder to keep in step.
        $pipeline = Pipeline::query()->where('is_default', true)->sole();

        $this->assertSame(
            ['New', 'Contacted', 'Proposal', 'Won', 'Lost'],
            $pipeline->stages->pluck('name')->all(),
        );
        $this->assertSame(['open', 'open', 'open', 'won', 'lost'], $pipeline->stages->pluck('outcome')->all());
        $this->assertSame(1, PipelineStage::query()->where('outcome', 'won')->count());
    }

    public function test_a_contact_is_created_normalised_and_audited(): void
    {
        $rep = $this->salesperson();
        Sanctum::actingAs($rep);

        $response = $this->postJson('/api/admin/contacts', [
            'name' => 'Marta Silva',
            'email' => '  Marta.Silva@Example.PT ',
            'phone' => '+351 912 345 678',
            'organization' => 'Silva & Filhos',
        ])->assertCreated();

        $response->assertJsonPath('data.email', 'marta.silva@example.pt')
            ->assertJsonPath('data.phone', '+351912345678')
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.masked', false)
            ->assertJsonPath('data.is_client', false);

        $contact = Contact::findOrFail($response->json('data.id'));
        $this->assertSame((string) $rep->id, (string) $contact->created_by_admin_id);
        $this->assertNull($contact->assigned_admin_id);

        $this->assertTrue(AuditLog::query()
            ->where('model_type', Contact::class)
            ->where('model_id', $contact->id)
            ->where('action', 'created')
            ->exists());

        // Found however the number is typed next time.
        $this->getJson('/api/admin/contacts?q=912 345')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/contacts?q=silva %26 filhos')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_colleagues_contact_is_listed_masked_and_never_matched_by_a_search(): void
    {
        $rep = $this->salesperson();
        $colleague = $this->salesperson();

        $mine = $this->contact('Ana Mine', $rep, ['email' => 'ana@example.test']);
        $theirs = $this->contact('Bruno Theirs', $colleague, ['email' => 'bruno@example.test', 'phone' => '+351 960 000 000']);
        // Unassigned, created by me: mine. Without that, a contact saved with
        // no assignee would vanish from its own author.
        $unassigned = $this->contact('Carla Unassigned', null, ['created_by_admin_id' => $rep->id]);

        Sanctum::actingAs($rep);

        $rows = collect($this->getJson('/api/admin/contacts?per_page=50')->assertOk()->json('data'))->keyBy('id');

        $this->assertCount(3, $rows);
        $this->assertFalse($rows[$mine->id]['masked']);
        $this->assertFalse($rows[$unassigned->id]['masked']);

        $masked = $rows[$theirs->id];
        $this->assertTrue($masked['masked']);
        $this->assertNull($masked['name']);
        $this->assertNull($masked['email']);
        $this->assertNull($masked['phone']);
        $this->assertSame((string) $colleague->id, (string) $masked['assigned_admin_id']);

        // A content filter never matches a row its reader cannot read: the
        // list answering "Bruno" with a masked row would say who it is.
        $this->getJson('/api/admin/contacts?q=Bruno')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/contacts?q=960000')->assertOk()->assertJsonCount(0, 'data');

        // Opening it, editing it, deleting it: refused.
        $this->getJson("/api/admin/contacts/{$theirs->id}")->assertForbidden();
        $this->patchJson("/api/admin/contacts/{$theirs->id}", ['name' => 'x'])->assertForbidden();
        $this->deleteJson("/api/admin/contacts/{$theirs->id}")->assertForbidden();

        // `contact-read-all` lifts the rule.
        $manager = $this->adminWith(['contact-read', 'contact-read-all'], 'manager');
        Sanctum::actingAs($manager);

        $this->getJson('/api/admin/contacts?q=Bruno')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.masked', false);
        $this->getJson("/api/admin/contacts/{$theirs->id}")->assertOk()->assertJsonPath('data.name', 'Bruno Theirs');
    }

    public function test_sorting_by_name_never_orders_a_colleagues_contact_by_its_name(): void
    {
        $rep = $this->salesperson();
        $colleague = $this->salesperson();

        $this->contact('Maria', $rep);
        $this->contact('Bruno', $rep);
        $this->contact('Aaron', $colleague);
        $this->contact('Zelia', $colleague);

        Sanctum::actingAs($rep);

        $asc = $this->getJson('/api/admin/contacts?sort=name&direction=asc')->assertOk()->json('data');
        $desc = $this->getJson('/api/admin/contacts?sort=name&direction=desc')->assertOk()->json('data');

        // Otherwise "Aaron" would come first, and a masked row's place in an
        // alphabetical list says which letters its name starts with.
        $this->assertSame(['Bruno', 'Maria', null, null], array_column($asc, 'name'));
        $this->assertSame(['Maria', 'Bruno', null, null], array_column($desc, 'name'));
        $this->assertSame(array_column(array_slice($asc, 2), 'id'), array_column(array_slice($desc, 2), 'id'));
    }

    public function test_the_php_rule_and_the_sql_rule_agree_for_contacts_and_deals(): void
    {
        $rep = $this->salesperson();
        $colleague = $this->salesperson();

        $contacts = [
            $this->contact('a', $rep),
            $this->contact('b', $colleague),
            $this->contact('c', null, ['created_by_admin_id' => $rep->id]),
            $this->contact('d', null, ['created_by_admin_id' => $colleague->id]),
            $this->contact('e', $colleague, ['created_by_admin_id' => $rep->id]),
            $this->contact('f', null),
        ];

        foreach ($contacts as $i => $contact) {
            $this->deal("deal {$i}", $contact, null, [
                'assigned_admin_id' => $contact->assigned_admin_id,
                'created_by_admin_id' => $contact->created_by_admin_id,
            ]);
        }

        $viewer = app(FieldViewerFactory::class)->forAdmin($rep);
        $projector = app(ProjectCustomFieldsUseCase::class);

        foreach (['contacts' => Contact::class, 'deals' => Deal::class] as $host => $model) {
            $query = $model::query();
            $projector->scopeReadable($host, $query, $viewer);
            $bySql = $query->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();

            $byPhp = $model::query()->get()
                ->filter(fn ($record) => $projector->readable($host, $record, $viewer))
                ->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();

            $this->assertSame($byPhp, $bySql, "The two halves of the {$host} rule disagree.");
            $this->assertCount(2, $byPhp);
        }
    }

    public function test_structural_filters_keep_masked_rows_and_assigned_me_means_the_reader(): void
    {
        $rep = $this->salesperson();
        $colleague = $this->salesperson();

        $this->contact('Mine', $rep);
        $this->contact('Theirs', $colleague);
        $this->contact('Nobody', null);

        Sanctum::actingAs($rep);

        $this->getJson('/api/admin/contacts?assigned=me')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Mine');
        $this->getJson("/api/admin/contacts?assigned={$colleague->id}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.masked', true);
        $this->getJson('/api/admin/contacts?assigned=none')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/contacts?sort=name&direction=asc')->assertOk()->assertJsonPath('pagination.total', 3);
    }

    public function test_the_contact_page_carries_its_deals_and_counts_open_ones(): void
    {
        $rep = $this->salesperson();
        $colleague = $this->salesperson();
        $contact = $this->contact('Família Costa', $rep);

        $this->deal('Wedding 2027', $contact, $rep);
        $this->deal('Anniversary', $contact, $rep, ['stage' => $this->stage('Won'), 'won_at' => now()]);
        // A colleague's deal with my contact: listed, masked.
        $this->deal('Corporate dinner', $contact, $colleague);

        Sanctum::actingAs($rep);

        $response = $this->getJson("/api/admin/contacts/{$contact->id}")->assertOk();

        $response->assertJsonPath('data.open_deals', 2)->assertJsonCount(3, 'deals');
        $deals = collect($response->json('deals'))->keyBy('masked');
        $this->assertNull($deals[true]['title']);
        $this->assertNull($deals[true]['value']);
    }

    public function test_a_contact_with_deals_or_a_portal_is_not_deleted(): void
    {
        $rep = $this->salesperson();
        Sanctum::actingAs($rep);

        $withDeal = $this->contact('Has a deal', $rep);
        $this->deal('Open', $withDeal, $rep);

        $this->deleteJson("/api/admin/contacts/{$withDeal->id}")->assertStatus(409)
            ->assertJsonPath('message', 'This contact has one deal. Delete it first.');

        $client = $this->contact('Client', $rep);
        $client->forceFill(['user_id' => (string) \Illuminate\Support\Str::uuid()])->save();
        $this->deleteJson("/api/admin/contacts/{$client->id}")->assertStatus(409);

        $plain = $this->contact('Plain', $rep);
        $this->deleteJson("/api/admin/contacts/{$plain->id}")->assertOk();
        $this->assertSoftDeleted('contacts', ['id' => $plain->id]);
    }

    public function test_permissions_are_required(): void
    {
        $nobody = $this->adminWith([], 'nobody');
        Sanctum::actingAs($nobody);

        $this->getJson('/api/admin/contacts')->assertForbidden();
        $this->postJson('/api/admin/contacts', ['name' => 'x'])->assertForbidden();

        $reader = $this->adminWith(['contact-read'], 'reader');
        Sanctum::actingAs($reader);
        $this->postJson('/api/admin/contacts', ['name' => 'x'])->assertForbidden();

        $rep = $this->salesperson();
        Sanctum::actingAs($rep);
        $this->postJson('/api/admin/contacts', [])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/admin/contacts', ['name' => 'x', 'assigned_admin_id' => 'not-an-admin'])
            ->assertStatus(422)->assertJsonValidationErrors('assigned_admin_id');
        $this->postJson('/api/admin/contacts', ['name' => 'x', 'email' => 'nope'])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_an_appointment_can_be_about_a_contact(): void
    {
        $rep = $this->adminWith(['contact-read', 'appointment-read'], 'scheduler');
        $contact = $this->contact('Visit me', $rep);

        \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => \Database\Seeders\AgendaSeeder::class, '--force' => true]);

        \App\Models\Appointment::create([
            'title' => 'Site visit',
            'appointment_type_id' => \App\Models\AppointmentType::where('slug', 'visit')->value('id'),
            'appointment_status_id' => \App\Models\AppointmentStatus::where('slug', 'scheduled')->value('id'),
            'starts_at' => '2027-03-01 10:00:00',
            'ends_at' => '2027-03-01 11:00:00',
            'subject_type' => 'contact',
            'subject_id' => $contact->id,
            'assigned_admin_id' => $rep->id,
        ]);

        Sanctum::actingAs($rep);

        $this->getJson("/api/admin/contacts/{$contact->id}")->assertOk()
            ->assertJsonCount(1, 'appointments')
            ->assertJsonPath('appointments.0.title', 'Site visit');

        $resolver = app(\App\Application\Services\AppointmentSubjectResolver::class);
        $this->assertContains('contact', $resolver->keys());
        $this->assertContains('deal', $resolver->keys());
    }

    public function test_an_admin_without_appointment_read_sees_no_appointments_on_the_contact(): void
    {
        $rep = $this->adminWith(['contact-read'], 'contacts-only');
        $contact = $this->contact('x', $rep);

        Sanctum::actingAs($rep);

        $this->getJson("/api/admin/contacts/{$contact->id}")->assertOk()->assertJsonCount(0, 'appointments');
        $this->assertInstanceOf(Admin::class, $rep);
    }
}
