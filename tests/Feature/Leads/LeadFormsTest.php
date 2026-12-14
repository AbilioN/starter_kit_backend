<?php

namespace Tests\Feature\Leads;

use App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase;
use App\Domain\CustomFields\CustomFieldStates;
use App\Infrastructure\CustomFields\CatalogueLoader;
use App\Models\Admin;
use App\Models\LeadForm;
use App\Models\Pipeline;
use App\Models\Role;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Crm\CrmTestCase;

/**
 * Settings > Lead forms (root docs/35 §4, §7).
 */
class LeadFormsTest extends CrmTestCase
{
    private function manager(): Admin
    {
        return $this->adminWith(['lead-form-manage'], 'marketing');
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Website (PT)',
            'locale' => 'en',
            'fields' => [
                ['key' => 'email', 'required' => true],
                ['key' => 'phone'],
                ['key' => 'message', 'label' => 'Tell us about your day'],
            ],
            'texts' => ['title' => 'Book a visit', 'privacy_url' => 'https://quinta.example/privacy'],
            ...$overrides,
        ];
    }

    public function test_a_manager_creates_lists_changes_and_deletes_a_form(): void
    {
        Sanctum::actingAs($this->manager());

        $created = $this->postJson('/api/admin/lead-forms', $this->payload())->assertCreated();
        $id = $created->json('data.id');
        $key = $created->json('data.public_key');

        $created->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.notify_by_email', true)
            // The name is always asked, first, and required.
            ->assertJsonPath('data.fields.0', ['key' => 'name', 'required' => true, 'label' => null])
            ->assertJsonPath('data.fields.1', ['key' => 'email', 'required' => true, 'label' => null])
            ->assertJsonPath('data.fields.3.label', 'Tell us about your day')
            ->assertJsonPath('data.texts.title', 'Book a visit')
            ->assertJsonPath('data.texts.intro', null)
            ->assertJsonPath('data.submissions_count', 0);
        $this->assertSame(24, strlen($key));
        $this->assertStringContainsString('/forms/'.$key, $created->json('data.urls.page'));
        $this->assertStringContainsString('/forms/'.$key.'/embed.js', $created->json('data.urls.embed_script'));

        $this->getJson('/api/admin/lead-forms')->assertOk()->assertJsonPath('data.0.id', $id);

        $this->putJson('/api/admin/lead-forms/'.$id, ['is_active' => false, 'redirect_url' => 'https://quinta.example/obrigado'])
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.redirect_url', 'https://quinta.example/obrigado')
            ->assertJsonPath('data.texts.title', 'Book a visit');

        $this->deleteJson('/api/admin/lead-forms/'.$id)->assertOk();
        $this->getJson('/api/admin/lead-forms/'.$id)->assertNotFound();
        $this->assertNotNull(LeadForm::withTrashed()->find($id)?->deleted_at);
    }

    public function test_the_permission_is_needed(): void
    {
        Sanctum::actingAs($this->salesperson());

        $this->getJson('/api/admin/lead-forms')->assertForbidden();
        $this->getJson('/api/admin/lead-forms/options')->assertForbidden();
        $this->postJson('/api/admin/lead-forms', $this->payload())->assertForbidden();
    }

    public function test_what_a_form_may_hold_is_checked(): void
    {
        Sanctum::actingAs($this->manager());

        // A column name that is not a field of the catalogue.
        $this->postJson('/api/admin/lead-forms', $this->payload(['fields' => [['key' => 'email'], ['key' => 'deals.cf_99'], ['key' => 'deals.title']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['fields.1.key', 'fields.2.key']);

        // Nobody could reply.
        $this->postJson('/api/admin/lead-forms', $this->payload(['fields' => [['key' => 'name'], ['key' => 'message']]]))
            ->assertStatus(422)->assertJsonValidationErrors('fields');

        $this->postJson('/api/admin/lead-forms', $this->payload(['fields' => [['key' => 'email'], ['key' => 'email']]]))
            ->assertStatus(422)->assertJsonValidationErrors('fields.1.key');

        $this->postJson('/api/admin/lead-forms', $this->payload(['redirect_url' => 'javascript:alert(1)']))
            ->assertStatus(422)->assertJsonValidationErrors('redirect_url');
        $this->postJson('/api/admin/lead-forms', $this->payload(['texts' => ['privacy_url' => 'ftp://quinta.example']]))
            ->assertStatus(422)->assertJsonValidationErrors('texts.privacy_url');

        $this->postJson('/api/admin/lead-forms', $this->payload(['locale' => 'de']))
            ->assertStatus(422)->assertJsonValidationErrors('locale');

        $retired = Pipeline::create(['name' => 'Old', 'is_active' => false, 'is_default' => false, 'position' => 9]);
        $inactive = $this->salesperson();
        $inactive->update(['is_active' => false]);
        $this->postJson('/api/admin/lead-forms', $this->payload(['pipeline_id' => $retired->id, 'assigned_admin_id' => $inactive->id]))
            ->assertStatus(422)->assertJsonValidationErrors(['pipeline_id', 'assigned_admin_id']);

        $this->assertSame(0, LeadForm::query()->count());
    }

    public function test_a_custom_field_is_offered_only_to_who_may_write_it(): void
    {
        // Creating a definition queues its reconcile, and on MySQL that ALTER
        // commits the test's transaction (see SalesDashboardTest). Only the
        // catalogue is read here, so SQLite is enough.
        if (\Illuminate\Support\Facades\DB::connection('tenant')->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Creates field definitions: SQLite only, see the comment.');
        }

        $marketing = $this->manager();
        $hiddenFromMarketing = (string) Role::where('slug', 'marketing')->value('id');

        $date = $this->field('deals', 'date', 'Date wanted');
        $margin = $this->field('deals', 'text', 'Margin', ['hidden' => [$hiddenFromMarketing]]);

        Sanctum::actingAs($marketing);
        $options = $this->getJson('/api/admin/lead-forms/options')->assertOk();
        $this->assertSame(['name', 'email', 'phone', 'organization', 'message'], array_column($options->json('data.fields.built_in'), 'key'));
        $this->assertSame(['deals.'.$date->column_name], array_column($options->json('data.fields.custom'), 'key'));
        $this->assertArrayHasKey('en', $options->json('data.default_texts'));

        $this->postJson('/api/admin/lead-forms', $this->payload(['fields' => [['key' => 'email'], ['key' => 'deals.'.$margin->column_name]]]))
            ->assertStatus(422)->assertJsonValidationErrors('fields.1.key');

        $form = $this->postJson('/api/admin/lead-forms', $this->payload(['fields' => [['key' => 'email'], ['key' => 'deals.'.$date->column_name, 'required' => true]]]))
            ->assertCreated();

        // A form built by someone who may write the hidden field can still be
        // reworded by a colleague who may not.
        $stored = LeadForm::query()->findOrFail($form->json('data.id'));
        $stored->update(['fields' => [...$stored->fields, ['key' => 'deals.'.$margin->column_name, 'required' => false, 'label' => null]]]);
        $this->putJson('/api/admin/lead-forms/'.$stored->id, ['fields' => $stored->refresh()->fields, 'texts' => ['title' => 'Visit us']])
            ->assertOk()->assertJsonPath('data.texts.title', 'Visit us');
    }

    /** @param array<string, mixed> $roleRules */
    private function field(string $host, string $type, string $label, array $roleRules = []): \App\Models\CustomFieldDefinition
    {
        $definition = app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: $host,
            fieldType: $type,
            labels: ['en' => ['label' => $label]],
            isFilterable: false,
            roleRules: $roleRules,
            presentation: [],
        );

        // Only the catalogue is read here, so no column is needed.
        $definition->update(['state' => CustomFieldStates::LIVE]);
        CatalogueLoader::forget();

        return $definition->refresh();
    }
}
