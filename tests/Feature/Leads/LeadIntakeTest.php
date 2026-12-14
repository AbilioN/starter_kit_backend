<?php

namespace Tests\Feature\Leads;

use App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase;
use App\Domain\CustomFields\CustomFieldStates;
use App\Infrastructure\CustomFields\CatalogueLoader;
use App\Models\Activity;
use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Models\Pipeline;
use App\Notifications\NewLeadNotification;
use App\Notifications\RenderedEmailNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Crm\CrmTestCase;

/**
 * A visitor sends one of the tenant's website forms (root docs/35 §7).
 */
class LeadIntakeTest extends CrmTestCase
{
    private Admin $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Admin::factory()->create(['is_tenant_owner' => true, 'is_super_admin' => true, 'is_active' => true]);
    }

    /** @param array<string, mixed> $attributes */
    private function form(array $attributes = []): LeadForm
    {
        return LeadForm::create([
            'name' => 'Website (EN)',
            'locale' => 'en',
            'is_active' => true,
            'notify_by_email' => true,
            'fields' => [
                ['key' => 'name', 'required' => true, 'label' => null],
                ['key' => 'email', 'required' => false, 'label' => null],
                ['key' => 'phone', 'required' => false, 'label' => null],
                ['key' => 'message', 'required' => false, 'label' => 'Tell us about your day'],
            ],
            'texts' => ['consent_label' => 'I agree to be contacted about this request.'],
            ...$attributes,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function send(LeadForm $form, array $data, array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/forms/'.$form->public_key, ['consent' => '1', ...$data], $headers);
    }

    private function leadContacts(): \Illuminate\Database\Eloquent\Collection
    {
        return Contact::query()->where('source', 'form')->get();
    }

    public function test_a_submission_opens_a_new_contact_and_a_deal_like_an_inquiry(): void
    {
        Notification::fake();
        $seller = $this->salesperson();
        $form = $this->form(['assigned_admin_id' => $seller->id]);

        $this->send($form, [
            'name' => 'Ana Lima',
            'email' => 'Ana@Example.PT',
            'phone' => '912 345 678',
            'message' => 'A wedding for 120 guests in June.',
            'page_url' => 'https://quinta.example/casamentos?x=1',
            'utm_source' => 'instagram',
            'utm_campaign' => 'spring',
        ])->assertCreated()->assertExactJson(['received' => true]);

        $contact = $this->leadContacts()->sole();
        $this->assertSame('Ana Lima', $contact->name);
        $this->assertSame('ana@example.pt', $contact->email);
        $this->assertSame('912345678', $contact->phone);
        $this->assertSame('en', $contact->locale);
        $this->assertSame((string) $seller->id, (string) $contact->assigned_admin_id);
        $this->assertNotNull($contact->consent_given_at);
        $this->assertSame('form', $contact->consent_source);

        $deal = Deal::query()->where('contact_id', $contact->id)->sole();
        $this->assertSame('form', $deal->source);
        $this->assertSame('Request from Ana Lima', $deal->title);
        $this->assertSame((string) $this->stage('New')->id, (string) $deal->stage_id);
        $this->assertSame((string) $seller->id, (string) $deal->assigned_admin_id);

        $activity = Activity::query()->where('deal_id', $deal->id)->sole();
        $this->assertSame(['message', 'in', 'form', 'A wedding for 120 guests in June.'], [$activity->kind, $activity->direction, $activity->via, $activity->body]);

        $submission = LeadSubmission::query()->sole();
        $this->assertSame((string) $deal->id, (string) $submission->deal_id);
        $this->assertSame('https://quinta.example/casamentos?x=1', $submission->page_url);
        $this->assertSame(['source' => 'instagram', 'campaign' => 'spring'], $submission->utm);
        $this->assertSame('I agree to be contacted about this request.', $submission->consent_text);

        Notification::assertSentTo($seller, NewLeadNotification::class, function (NewLeadNotification $n) use ($seller, $deal) {
            $data = $n->toDatabase($seller);

            return $data['action_url'] === '/deals/'.$deal->id
                && str_contains($data['title'], 'Website (EN)')
                && str_contains($data['message'], 'A wedding for 120 guests');
        });
        Notification::assertSentOnDemand(RenderedEmailNotification::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === $seller->email);
        Notification::assertNotSentTo($this->owner, NewLeadNotification::class);

        // The deal says where it came from.
        Sanctum::actingAs($seller);
        $this->getJson('/api/admin/deals/'.$deal->id)->assertOk()
            ->assertJsonPath('data.lead.form_name', 'Website (EN)')
            ->assertJsonPath('data.lead.utm.source', 'instagram')
            ->assertJsonPath('data.lead.page_url', 'https://quinta.example/casamentos?x=1');
    }

    public function test_no_e_mail_when_the_form_turns_it_off_and_the_owner_hears_of_an_unassigned_lead(): void
    {
        Notification::fake();
        $form = $this->form(['notify_by_email' => false]);

        $this->send($form, ['name' => 'Rui', 'email' => 'rui@example.pt'])->assertCreated();

        $deal = Deal::query()->where('source', 'form')->sole();
        $this->assertNull($deal->assigned_admin_id);
        // No message field filled: the activity still records the arrival.
        $this->assertSame('Sent the form “Website (EN)”.', Activity::query()->where('deal_id', $deal->id)->value('body'));

        Notification::assertSentTo($this->owner, NewLeadNotification::class);
        Notification::assertSentOnDemandTimes(RenderedEmailNotification::class, 0);
    }

    public function test_the_hosted_page_is_a_form_with_no_cookies_that_any_site_may_frame(): void
    {
        $form = $this->form(['redirect_url' => 'https://quinta.example/obrigado']);

        $page = $this->get('/forms/'.$form->public_key.'?utm_source=newsletter')->assertOk();
        $page->assertSee('Tell us about your day')
            ->assertSee('name="website"', false)
            ->assertSee('name="utm_source" value="newsletter"', false)
            ->assertSee('I agree to be contacted about this request.');
        $this->assertStringContainsString('frame-ancestors *', (string) $page->headers->get('Content-Security-Policy'));
        $this->assertEmpty($page->headers->getCookies(), 'The hosted page sets no cookie.');

        // Opened on its own: straight to the tenant's thank-you page.
        $this->post('/forms/'.$form->public_key, ['name' => 'Ana', 'email' => 'ana@example.pt', 'consent' => '1'])
            ->assertStatus(303)->assertRedirect('https://quinta.example/obrigado');

        // Inside an iframe: our thank-you page, which hands the redirect to the embed script.
        $framed = $this->post('/forms/'.$form->public_key, ['name' => 'Bia', 'email' => 'bia@example.pt', 'consent' => '1'], ['Sec-Fetch-Dest' => 'iframe']);
        $framed->assertStatus(303);
        $this->assertStringContainsString('/forms/'.$form->public_key.'/thanks', (string) $framed->headers->get('Location'));

        $this->get('/forms/'.$form->public_key.'/thanks')->assertOk()
            ->assertSee('Thank you. We have received your request')
            ->assertSee('https:\/\/quinta.example\/obrigado', false);

        $this->get('/forms/'.$form->public_key.'/embed.js')->assertOk()
            ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
            ->assertSee('lead-form:height', false);
    }

    public function test_errors_come_back_on_the_page_in_the_forms_language(): void
    {
        $form = $this->form(['locale' => 'pt']);

        // Neither e-mail nor phone: nobody could reply.
        $this->send($form, ['name' => 'Ana'])->assertStatus(422)
            ->assertJsonValidationErrors(['email' => 'Indique um e-mail ou um telefone para lhe podermos responder.']);

        $this->send($form, ['name' => 'Ana', 'email' => 'ana@example.pt', 'consent' => null])->assertStatus(422)
            ->assertJsonValidationErrors('consent');

        $page = $this->post('/forms/'.$form->public_key, ['name' => 'Ana', 'email' => 'not-an-address', 'consent' => '1']);
        $page->assertStatus(422)
            ->assertSee('Verifique os campos assinalados abaixo.')
            ->assertSee('value="not-an-address"', false)
            ->assertSee('aria-invalid="true"', false);

        $this->assertCount(0, $this->leadContacts());
    }

    public function test_a_form_that_is_unknown_off_deleted_or_replaced_answers_the_same_404(): void
    {
        $off = $this->form(['is_active' => false]);
        $deleted = $this->form();
        $deleted->delete();
        $replaced = $this->form();
        $oldKey = $replaced->public_key;

        $owner = $this->adminWith(['lead-form-manage'], 'marketing');
        Sanctum::actingAs($owner);
        $newKey = $this->postJson('/api/admin/lead-forms/'.$replaced->id.'/regenerate-key')->assertOk()->json('data.public_key');
        $this->assertNotSame($oldKey, $newKey);

        foreach (['NoSuchFormKey12345', $off->public_key, $deleted->public_key, $oldKey] as $key) {
            $this->get('/forms/'.$key)->assertNotFound()->assertSee('This form is not available');
            $this->postJson('/forms/'.$key, ['name' => 'Ana', 'email' => 'ana@example.pt', 'consent' => '1'])->assertNotFound();
        }

        $this->get('/forms/'.$newKey)->assertOk();
        $this->assertCount(0, $this->leadContacts());
    }

    public function test_a_lead_is_never_attached_to_an_existing_contact_and_a_duplicate_is_flagged_to_who_may_read_it(): void
    {
        Notification::fake();
        $seller = $this->salesperson();
        $colleague = $this->salesperson();
        $manager = $this->adminWith(['contact-read', 'contact-read-all', 'deal-read', 'deal-read-all'], 'manager');

        $client = $this->contact('Ana (client)', $colleague, ['email' => 'ana@example.pt']);
        $byPhone = $this->contact('Ana mobile', $seller, ['phone' => '+351 912 345 678']);
        $form = $this->form(['assigned_admin_id' => $seller->id]);

        $this->send($form, ['name' => 'Ana', 'email' => 'ANA@example.pt', 'phone' => '912345678'])->assertCreated();

        $lead = $this->leadContacts()->sole();
        $this->assertNotSame((string) $client->id, (string) $lead->id);
        $this->assertSame(0, Deal::query()->where('contact_id', $client->id)->count(), 'Nothing was written onto the client.');

        // The seller reads the lead and their own match, never the colleague's client.
        Sanctum::actingAs($seller);
        $this->getJson('/api/admin/contacts/'.$lead->id)->assertOk()
            ->assertJsonPath('data.possible_duplicates', [[
                'id' => (string) $byPhone->id, 'name' => 'Ana mobile', 'email' => null, 'phone' => '+351912345678', 'matched_on' => 'phone',
            ]]);

        Sanctum::actingAs($manager);
        $both = $this->getJson('/api/admin/contacts/'.$lead->id)->assertOk()->json('data.possible_duplicates');
        $this->assertEqualsCanonicalizing(
            [[(string) $client->id, 'email'], [(string) $byPhone->id, 'phone']],
            array_map(fn ($d) => [$d['id'], $d['matched_on']], $both),
        );

        // The bell tells the seller about the match they may open, not the other.
        Notification::assertSentTo($seller, NewLeadNotification::class, function (NewLeadNotification $n) use ($seller) {
            $message = $n->toDatabase($seller)['message'];

            return str_contains($message, 'same phone as Ana mobile') && ! str_contains($message, 'client');
        });
    }

    public function test_spam_is_thanked_and_dropped_repeats_collapse_and_a_flood_is_refused(): void
    {
        Notification::fake();
        $form = $this->form();

        // The honeypot: a success answer, and nothing at all is stored.
        $this->send($form, ['name' => 'Bot', 'email' => 'bot@example.pt', 'website' => 'http://spam.example'])->assertCreated();
        $this->assertCount(0, $this->leadContacts());
        $this->assertSame(0, LeadSubmission::query()->count());

        // A double click is one lead.
        $this->send($form, ['name' => 'Ana', 'email' => 'ana@example.pt', 'message' => 'Hello'])->assertCreated();
        $this->send($form, ['name' => 'Ana', 'email' => 'ana@example.pt', 'message' => 'Hello'])->assertCreated();
        $this->assertCount(1, $this->leadContacts());

        // Five a ten minutes per address (the honeypot and the repeat counted too).
        $this->send($form, ['name' => 'C', 'email' => 'c@example.pt'])->assertCreated();
        $this->send($form, ['name' => 'D', 'email' => 'd@example.pt'])->assertCreated();
        $this->send($form, ['name' => 'E', 'email' => 'e@example.pt'])->assertStatus(429);
        $this->assertCount(3, $this->leadContacts());

        // Another form has its own allowance.
        $this->send($this->form(['name' => 'Fair']), ['name' => 'F', 'email' => 'f@example.pt'])->assertCreated();
    }

    public function test_a_retired_pipeline_falls_back_to_the_default_and_an_inactive_person_to_the_owner(): void
    {
        Notification::fake();
        $other = Pipeline::create(['name' => 'Corporate', 'is_active' => true, 'is_default' => false, 'position' => 2]);
        $other->stages()->create(['name' => 'Lead', 'position' => 1, 'outcome' => 'open', 'is_active' => true]);
        $gone = $this->salesperson();
        $form = $this->form(['pipeline_id' => $other->id, 'assigned_admin_id' => $gone->id]);

        $this->send($form, ['name' => 'Ana', 'email' => 'ana@example.pt'])->assertCreated();
        $this->assertSame((string) $other->id, (string) Deal::query()->where('source', 'form')->sole()->pipeline_id);

        $other->update(['is_active' => false]);
        $gone->update(['is_active' => false]);
        Notification::fake();

        $this->send($form, ['name' => 'Bia', 'email' => 'bia@example.pt'])->assertCreated();
        $deal = Deal::query()->whereHas('contact', fn ($q) => $q->where('name', 'Bia'))->sole();
        $this->assertSame((string) $this->defaultPipeline()->id, (string) $deal->pipeline_id);
        $this->assertNull($deal->assigned_admin_id);
        Notification::assertSentTo($this->owner, NewLeadNotification::class);
        Notification::assertNotSentTo($gone, NewLeadNotification::class);

        // No live pipeline at all: the form is unavailable and nothing is stored.
        Pipeline::query()->update(['is_active' => false]);
        $this->send($form, ['name' => 'Caio', 'email' => 'caio@example.pt'])->assertStatus(503);
        $this->assertSame(0, Contact::query()->where('name', 'Caio')->count());
    }

    public function test_the_sales_dashboard_groups_inquiries_by_form(): void
    {
        $manager = $this->adminWith(['deal-read', 'deal-read-all', 'contact-read'], 'manager');
        $site = $this->form(['name' => 'Website']);
        $fair = $this->form(['name' => 'Wedding fair']);

        $this->send($site, ['name' => 'A', 'email' => 'a@example.pt'])->assertCreated();
        $this->send($site, ['name' => 'B', 'email' => 'b@example.pt'])->assertCreated();
        $this->send($fair, ['name' => 'C', 'email' => 'c@example.pt'])->assertCreated();
        $this->deal('By phone', $this->contact('D', $manager), $manager);
        $fair->delete();

        Sanctum::actingAs($manager);
        $bySource = $this->getJson('/api/admin/sales-dashboard')->assertOk();
        $this->assertContains('form', array_column($bySource->json('data.sources.options'), 'key'));
        $this->assertSame(3, collect($bySource->json('data.sources.rows'))->firstWhere('key', 'form')['inquiries']);

        $rows = $this->getJson('/api/admin/sales-dashboard?group_by=form')->assertOk()->json('data.sources.rows');
        $this->assertSame(
            [[(string) $site->id, 'Website', 2], [(string) $fair->id, 'Wedding fair', 1], [null, null, 1]],
            array_map(fn ($r) => [$r['key'], $r['label'], $r['inquiries']], $rows),
        );
    }

    public function test_a_form_asks_the_tenants_own_fields_and_writes_them_to_the_deal_and_the_contact(): void
    {
        // Adds tenant columns by hand, which on MySQL commits the test's
        // transaction (see SalesDashboardTest); what is checked here is the
        // form's handling of the catalogue, so SQLite is enough.
        if (DB::connection('tenant')->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Adds columns by hand: SQLite only, see the comment.');
        }

        $found = $this->field('contacts', 'select', 'How did you find us?', ['items' => ['options' => [
            ['key' => 'instagram', 'labels' => ['en' => 'Instagram', 'pt' => 'Instagram']],
            ['key' => 'fair', 'labels' => ['en' => 'A wedding fair', 'pt' => 'Uma feira de casamentos']],
        ]]]);
        $date = $this->field('deals', 'date', 'Date wanted');
        $guests = $this->field('deals', 'integer', 'Guests');

        $form = $this->form(['fields' => [
            ['key' => 'name', 'required' => true, 'label' => null],
            ['key' => 'email', 'required' => true, 'label' => null],
            ['key' => 'deals.'.$date->column_name, 'required' => true, 'label' => null],
            ['key' => 'deals.'.$guests->column_name, 'required' => false, 'label' => 'How many guests?'],
            ['key' => 'contacts.'.$found->column_name, 'required' => false, 'label' => null],
        ]]);

        $this->get('/forms/'.$form->public_key)->assertOk()
            ->assertSee('How many guests?')
            ->assertSee('A wedding fair')
            ->assertSee('type="date"', false);

        $dateInput = 'deal_'.$date->column_name;
        $guestsInput = 'deal_'.$guests->column_name;
        $foundInput = 'contact_'.$found->column_name;

        $this->send($form, ['name' => 'Ana', 'email' => 'ana@example.pt', $guestsInput => 'many', $foundInput => 'tv'])
            ->assertStatus(422)
            ->assertJsonValidationErrors([$dateInput, $guestsInput, $foundInput]);

        $this->send($form, ['name' => 'Ana', 'email' => 'ana@example.pt', $dateInput => '2027-06-12', $guestsInput => '120', $foundInput => 'fair'])
            ->assertCreated();

        $contact = $this->leadContacts()->sole();
        $deal = Deal::query()->where('contact_id', $contact->id)->sole();
        $this->assertSame('fair', DB::connection('tenant')->table('contacts')->where('id', $contact->id)->value($found->column_name));
        $row = DB::connection('tenant')->table('deals')->where('id', $deal->id)->first();
        $this->assertSame('2027-06-12', (string) $row->{$date->column_name});
        $this->assertSame(120, (int) $row->{$guests->column_name});
    }

    /** @param array<string, mixed> $presentation */
    private function field(string $host, string $type, string $label, array $presentation = []): \App\Models\CustomFieldDefinition
    {
        $definition = app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: $host,
            fieldType: $type,
            labels: ['en' => ['label' => $label]],
            isFilterable: false,
            roleRules: [],
            presentation: $presentation,
        );

        // The reconciler is MySQL-only: add the column it would have added.
        $column = $definition->refresh()->column_name;
        Schema::connection('tenant')->table($host, function ($table) use ($column, $type) {
            match ($type) {
                'integer' => $table->integer($column)->nullable(),
                'date' => $table->date($column)->nullable(),
                default => $table->string($column, 190)->nullable(),
            };
        });
        $definition->update(['state' => CustomFieldStates::LIVE]);
        CatalogueLoader::forget();

        return $definition->refresh();
    }
}
