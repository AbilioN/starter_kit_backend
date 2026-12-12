<?php

namespace Tests\Feature\Proposals;

use App\Application\Proposals\ProposalMergeContext;
use App\Application\Proposals\ProposalTemplates;
use App\Application\Proposals\ProposalTotals;
use App\Helpers\Settings;
use App\Models\Proposal;
use App\Models\Template;
use Database\Seeders\SystemTemplateSeeder;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

/**
 * Building a proposal (root docs/32 §2, §3, §5.3): totals, numbering,
 * versions, the document, the settings, and who may do what.
 */
class ProposalBuildingTest extends ProposalsTestCase
{
    public function test_totals_are_computed_half_up_and_per_guest_lines_follow_the_estimate(): void
    {
        $this->seller();
        [, $deal] = $this->prospect();
        [$space] = $this->hall();

        $proposal = $this->draft($deal, $space, lines: [
            ['kind' => 'space', 'description' => 'Hall hire', 'quantity' => 1, 'unit_price' => '1500.00'],
            ['kind' => 'menu', 'description' => 'Classic menu', 'per_guest' => true, 'quantity' => 3, 'unit_price' => '85.00'],
            ['kind' => 'extra', 'description' => 'Candles', 'quantity' => '2.5', 'unit_price' => '19.99'],
            ['kind' => 'discount', 'description' => 'Friends', 'unit_price' => '500.00'],
        ]);

        // 2.5 × 19.99 = 49.975 → 49.98; 23 % of 11 249.98 = 2 587.4954 → 2 587.50.
        $this->assertSame(['120.00', '10200.00'], [$proposal['lines'][1]['quantity'], $proposal['lines'][1]['total']]);
        $this->assertSame('49.98', $proposal['lines'][2]['total']);
        $this->assertSame('-500.00', $proposal['lines'][3]['total']);
        $this->assertSame(['11749.98', '500.00', '2587.50', '13837.48'], [$proposal['subtotal'], $proposal['discount_total'], $proposal['tax_total'], $proposal['total']]);

        // The estimate changes; the per-guest line follows it.
        $again = $this->patchJson("/api/admin/proposals/{$proposal['id']}", ['guests_estimate' => 100])->assertOk()->json('data');
        $this->assertSame(['100.00', '8500.00'], [$again['lines'][1]['quantity'], $again['lines'][1]['total']]);
        $this->assertSame(['10049.98', '2196.50', '11746.48'], [$again['subtotal'], $again['tax_total'], $again['total']]);

        // Lines are the whole list: kept by id, the rest deleted.
        $kept = $this->patchJson("/api/admin/proposals/{$proposal['id']}", ['lines' => [
            ['id' => $again['lines'][0]['id'], 'kind' => 'space', 'description' => 'Hall hire', 'quantity' => 1, 'unit_price' => '1000.00'],
        ]])->assertOk()->json('data');
        $this->assertCount(1, $kept['lines']);
        $this->assertSame($again['lines'][0]['id'], $kept['lines'][0]['id']);
        $this->assertSame('1230.00', $kept['total']);

        // Plain arithmetic, no tax.
        $this->assertSame(['subtotal' => '0.10', 'discount_total' => '0.00', 'tax_total' => '0.00', 'total' => '0.10'], ProposalTotals::totals([
            ['kind' => 'custom', 'total' => '0.10'],
        ], null));
    }

    public function test_a_new_draft_takes_the_defaults_and_numbers_count_per_year(): void
    {
        $this->seller();
        [, $deal] = $this->prospect('Bruno Costa', null, ['locale' => 'pt']);
        $year = Proposal::today()->year;

        $first = $this->postJson("/api/admin/deals/{$deal->id}/proposals", [])->assertCreated()->json('data');
        $this->assertSame(sprintf('P-%d-0001', $year), $first['number']);
        $this->assertSame(1, $first['version']);
        $this->assertSame('draft', $first['state']);
        $this->assertSame($deal->title, $first['title']);
        $this->assertSame(Proposal::today()->addDays(15)->toDateString(), $first['valid_until']);
        $this->assertSame(['deposit_percent' => 30, 'deposit_due_days' => 7, 'instalments' => 0, 'balance_due_days_before' => 30], $first['payment_terms']);
        // The default terms in the contact's language.
        $this->assertStringContainsString('proposta', mb_strtolower((string) $first['terms']));
        $this->assertSame(['edit' => true, 'send' => true, 'withdraw' => false, 'record_acceptance' => false, 'new_version' => false], $first['can']);

        Settings::set('proposals.number_prefix', 'OR');
        $second = $this->postJson("/api/admin/deals/{$deal->id}/proposals", ['title' => 'Option B'])->assertCreated()->json('data');
        $this->assertSame(sprintf('OR-%d-0002', $year), $second['number']);
    }

    public function test_only_a_draft_is_edited_and_a_new_version_keeps_the_number(): void
    {
        $this->seller();
        [, $deal] = $this->prospect();
        $v1 = $this->sent($deal);

        $this->patchJson("/api/admin/proposals/{$v1['id']}", ['title' => 'Changed'])
            ->assertStatus(409)->assertJsonPath('code', 'proposal_closed');
        $this->assertSame(['edit' => false, 'send' => false, 'withdraw' => true, 'record_acceptance' => true, 'new_version' => true], $v1['can']);

        $v2 = $this->postJson("/api/admin/proposals/{$v1['id']}/new-version")->assertCreated()->json('data');
        $this->assertSame([$v1['number'], 2, 'draft'], [$v2['number'], $v2['version'], $v2['state']]);
        $this->assertSame($v1['total'], $v2['total']);
        $this->assertCount(2, $v2['lines']);
        $this->assertNull($v2['files']['pdf']);

        // One draft per number at a time.
        $this->postJson("/api/admin/proposals/{$v1['id']}/new-version")
            ->assertStatus(409)->assertJsonPath('code', 'draft_exists');
        $this->postJson("/api/admin/proposals/{$v2['id']}/new-version")
            ->assertStatus(409)->assertJsonPath('code', 'proposal_closed');

        // Sending the new version withdraws the old one: one sent per deal.
        $this->send($v2['id'])->assertOk()->assertJsonPath('data.state', 'sent');
        $this->assertSame(Proposal::WITHDRAWN, Proposal::find($v1['id'])->state);
        $this->getJson("/api/admin/deals/{$deal->id}/proposals")->assertOk()
            ->assertJsonPath('data.0.version', 2)->assertJsonPath('data.1.state', 'withdrawn');
    }

    public function test_withdraw_applies_to_a_sent_proposal_only(): void
    {
        $this->seller();
        [, $deal] = $this->prospect();
        $draft = $this->draft($deal);

        $this->postJson("/api/admin/proposals/{$draft['id']}/withdraw")->assertStatus(409)->assertJsonPath('code', 'proposal_closed');
        $this->send($draft['id'])->assertOk();
        $this->postJson("/api/admin/proposals/{$draft['id']}/withdraw")->assertOk()->assertJsonPath('data.state', 'withdrawn');
        $this->assertNotNull(Proposal::find($draft['id'])->withdrawn_at);
    }

    public function test_the_list_filters_by_state_and_search_and_follows_the_row_rule(): void
    {
        $mine = $this->adminWith(['deal-read', 'deal-update', 'proposal-manage'], 'own-deals');
        $other = $this->adminWith(['deal-read', 'deal-update', 'proposal-manage'], 'own-deals');
        [, $myDeal] = $this->prospect('Bruno Costa', $mine);
        [, $theirDeal] = $this->prospect('Carla Dias', $other);

        Sanctum::actingAs($mine);
        $a = $this->draft($myDeal);
        Sanctum::actingAs($other);
        $b = $this->draft($theirDeal);
        $this->send($b['id'])->assertOk();

        // The other seller's deal: neither listed nor readable nor changeable.
        Sanctum::actingAs($mine);
        $list = $this->getJson('/api/admin/proposals')->assertOk();
        $this->assertSame([$a['id']], array_column($list->json('data'), 'id'));
        $this->assertSame(1, $list->json('pagination.total'));
        $this->assertSame(['id' => (string) $myDeal->id, 'title' => $myDeal->title], $list->json('data.0.deal'));
        $this->assertSame('Bruno Costa', $list->json('data.0.contact.name'));
        $this->getJson('/api/admin/proposals?q=Carla')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/admin/proposals/{$b['id']}")->assertForbidden();
        $this->getJson("/api/admin/proposals/{$b['id']}/pdf")->assertForbidden();
        $this->postJson("/api/admin/proposals/{$b['id']}/withdraw")->assertForbidden();

        // Someone who reads every deal sees both, and filters.
        $this->seller('reader-all');
        $this->getJson('/api/admin/proposals')->assertOk()->assertJsonPath('pagination.total', 2);
        $this->getJson('/api/admin/proposals?state=sent')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $b['id']);
        $this->getJson('/api/admin/proposals?q=Carla')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/proposals?q='.urlencode($a['number']))->assertOk()->assertJsonPath('data.0.id', $a['id']);

        // Expired is computed: a sent proposal past its date.
        Proposal::whereKey($b['id'])->update(['valid_until' => Proposal::today()->subDay()->toDateString()]);
        $this->getJson('/api/admin/proposals?state=expired')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.state', 'expired');
        $this->getJson('/api/admin/proposals?state=sent')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_changing_needs_proposal_manage_and_edit_rights_on_the_deal(): void
    {
        $this->seller();
        [, $deal] = $this->prospect();
        $draft = $this->draft($deal);

        // Reads the deal but may not manage proposals.
        Sanctum::actingAs($this->adminWith(['deal-read', 'deal-read-all', 'deal-update'], 'no-proposals'));
        $this->getJson("/api/admin/proposals/{$draft['id']}")->assertOk()->assertJsonPath('data.can.edit', false);
        $this->postJson("/api/admin/deals/{$deal->id}/proposals")->assertForbidden();
        $this->patchJson("/api/admin/proposals/{$draft['id']}", ['title' => 'X'])->assertForbidden();
        $this->send($draft['id'])->assertForbidden();

        // proposal-manage without deal-update.
        Sanctum::actingAs($this->adminWith(['deal-read', 'deal-read-all', 'proposal-manage'], 'no-deal-update'));
        $this->patchJson("/api/admin/proposals/{$draft['id']}", ['title' => 'X'])->assertForbidden();

        // No deal-read: nothing at all.
        Sanctum::actingAs($this->adminWith(['contact-read'], 'outsider'));
        $this->getJson('/api/admin/proposals')->assertForbidden();
        $this->getJson("/api/admin/deals/{$deal->id}/proposals")->assertForbidden();
    }

    public function test_the_document_escapes_every_value_and_builds_the_tables(): void
    {
        $this->seller();
        [, $deal] = $this->prospect('<b>Bruno</b> & Co');
        $draft = $this->draft($deal, header: ['title' => '<script>alert(1)</script>', 'terms' => "First <i>paragraph</i>.\n\nSecond."], lines: [
            ['kind' => 'custom', 'description' => '<img src=x onerror=alert(1)>', 'quantity' => 1, 'unit_price' => '10.00'],
        ]);

        $values = app(ProposalMergeContext::class)->values($draft['id']);

        $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $values['{proposal.title}']);
        $this->assertSame('&lt;b&gt;Bruno&lt;/b&gt; &amp; Co', $values['{contact.name}']);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $values['{proposal.lines}']);
        $this->assertStringNotContainsString('<img', $values['{proposal.lines}']);
        $this->assertSame('<p>First &lt;i&gt;paragraph&lt;/i&gt;.</p><p>Second.</p>', $values['{proposal.terms}']);
        $this->assertStringContainsString('€12.30', $values['{proposal.total}']);

        // The preview is a PDF, rendered and not stored.
        $preview = $this->get("/api/admin/proposals/{$draft['id']}/preview")->assertOk();
        $this->assertSame('application/pdf', $preview->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $preview->getContent());
        $this->assertNull(Proposal::find($draft['id'])->pdf_file_id);
    }

    public function test_the_system_templates_are_seeded_in_four_languages_and_the_document_uses_the_tenants(): void
    {
        Artisan::call('db:seed', ['--class' => SystemTemplateSeeder::class, '--force' => true]);

        foreach ([ProposalTemplates::DOCUMENT, ProposalTemplates::SENT, ProposalTemplates::ACCEPTED] as $key) {
            $rows = Template::query()->where('key', $key)->get();
            $this->assertEqualsCanonicalizing(['en', 'pt', 'es', 'fr'], $rows->pluck('locale')->all(), $key);
            $this->assertCount(1, $rows->pluck('translation_group_id')->unique(), $key);
        }

        $this->assertSame('pdf', Template::query()->where('key', ProposalTemplates::DOCUMENT)->value('type'));

        // Seeding again adds nothing.
        Artisan::call('db:seed', ['--class' => SystemTemplateSeeder::class, '--force' => true]);
        $this->assertSame(4, Template::query()->where('key', ProposalTemplates::DOCUMENT)->count());

        // The template field list for the proposal key offers its fields.
        Sanctum::actingAs($this->adminWith(['template-read'], 'template-reader'));
        $keys = collect($this->getJson('/api/admin/templates/fields?key=proposal_document')->assertOk()->json('data.groups'))
            ->flatMap(fn ($group) => array_column($group['fields'], 'key'))->all();
        $this->assertContains('proposal.lines', $keys);
        $this->assertContains('company', $keys);
    }

    public function test_settings_are_read_and_written_with_the_setting_permissions(): void
    {
        Sanctum::actingAs($this->adminWith(['setting-read'], 'settings-reader'));
        $this->getJson('/api/admin/proposal-settings')->assertOk()
            ->assertJsonPath('data.number_prefix', 'P')
            ->assertJsonPath('data.default_validity_days', 15)
            ->assertJsonPath('data.default_payment_terms.deposit_percent', 30);
        $this->putJson('/api/admin/proposal-settings', ['number_prefix' => 'X'])->assertForbidden();

        Sanctum::actingAs($this->adminWith(['setting-read', 'setting-update'], 'settings-writer'));
        $this->putJson('/api/admin/proposal-settings', ['number_prefix' => 'no spaces'])->assertUnprocessable();
        $data = $this->putJson('/api/admin/proposal-settings', [
            'number_prefix' => 'ORC',
            'default_validity_days' => 30,
            'default_payment_terms' => ['deposit_percent' => 50, 'deposit_due_days' => 3, 'instalments' => 2, 'balance_due_days_before' => 10],
            'default_terms' => ['en' => 'Our terms.', 'pt' => 'Os nossos termos.'],
        ])->assertOk()->json('data');

        $this->assertSame(['ORC', 30], [$data['number_prefix'], $data['default_validity_days']]);
        $this->assertSame(['deposit_percent' => 50, 'deposit_due_days' => 3, 'instalments' => 2, 'balance_due_days_before' => 10], $data['default_payment_terms']);
        $this->assertSame('Os nossos termos.', $data['default_terms']['pt']);
    }

    public function test_the_pipeline_names_where_an_accepted_proposal_moves_the_deal(): void
    {
        $this->seller();
        $pipeline = $this->defaultPipeline();
        $won = $this->grantingStage();

        // Null: automatic, the first stage that grants the portal.
        $this->getJson('/api/admin/pipelines')->assertOk()
            ->assertJsonPath('data.pipelines.0.proposal_accepted_stage_id', null)
            ->assertJsonPath('data.pipelines.0.proposal_accepted_stage.id', (string) $won->id);

        $proposal = $this->stage('Proposal');
        $this->patchJson("/api/admin/pipelines/{$pipeline->id}", ['proposal_accepted_stage_id' => (string) $proposal->id])->assertOk()
            ->assertJsonPath('data.proposal_accepted_stage_id', (string) $proposal->id)
            ->assertJsonPath('data.proposal_accepted_stage.name', 'Proposal');

        // A stage of another pipeline is refused.
        $other = $this->postJson('/api/admin/pipelines', ['name' => 'Corporate', 'stages' => [['name' => 'Open'], ['name' => 'Signed', 'outcome' => 'won']]])->assertCreated()->json('data');
        $this->patchJson("/api/admin/pipelines/{$pipeline->id}", ['proposal_accepted_stage_id' => $other['stages'][1]['id']])->assertUnprocessable();

        $this->patchJson("/api/admin/pipelines/{$pipeline->id}", ['proposal_accepted_stage_id' => null])->assertOk()
            ->assertJsonPath('data.proposal_accepted_stage_id', null);
    }
}
