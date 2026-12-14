<?php

namespace Tests\Feature\Sales;

use App\Application\UseCases\Crm\MoveDealToStageUseCase;
use App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase;
use App\Domain\CustomFields\CustomFieldStates;
use App\Infrastructure\CustomFields\CatalogueLoader;
use App\Models\Admin;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Resource;
use App\Models\ResourceBooking;
use App\Models\Role;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Crm\CrmTestCase;

/**
 * The sales dashboard (root docs/34 §5): whose deals it counts, the period
 * in the tenant's zone, where inquiries come from, conversion by stage,
 * money per currency, and the spaces' months ahead.
 */
class SalesDashboardTest extends CrmTestCase
{
    private const ZONE = 'America/Sao_Paulo';

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection('tenant')->table('settings')->insert([
            'id' => (string) Str::uuid(),
            'key' => 'app.timezone',
            'value' => self::ZONE,
            'type' => 'string',
            'group' => 'general',
            'label' => 'Timezone',
            'is_public' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->at('2026-12-14 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /** Sets the clock to a local time in the tenant's zone, held in UTC. */
    private function at(string $local): void
    {
        $utc = CarbonImmutable::parse($local, self::ZONE)->utc();
        Carbon::setTestNow($utc);
        CarbonImmutable::setTestNow($utc);
    }

    private function manager(array $extra = []): Admin
    {
        return $this->adminWith(['deal-read', 'deal-read-all', 'contact-read', ...$extra], 'manager');
    }

    /** @param array<string, mixed> $query */
    private function dashboard(Admin $as, array $query = []): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($as);

        return $this->getJson('/api/admin/sales-dashboard?'.http_build_query($query));
    }

    /** A deal created at a local time, in the default pipeline unless a stage says otherwise. */
    private function dealAt(string $local, string $title, ?Admin $owner, array $attributes = []): Deal
    {
        $this->at($local);
        $deal = $this->deal($title, $this->contact("Contact {$title}", $owner), $owner, $attributes);
        $this->at('2026-12-14 10:00');

        return $deal;
    }

    private function move(Deal $deal, string $stage, string $local, ?string $reason = null, ?Pipeline $pipeline = null): void
    {
        $this->at($local);
        app(MoveDealToStageUseCase::class)->execute($deal->refresh(), $this->stage($stage, $pipeline), $reason);
        $this->at('2026-12-14 10:00');
    }

    public function test_a_restricted_seller_sees_only_their_own_deals_and_a_manager_sees_everyone(): void
    {
        $ana = $this->salesperson();
        $bruno = $this->salesperson();
        $boss = $this->manager();

        $won = $this->dealAt('2026-11-02 10:00', 'Ana won', $ana, ['value' => '1000']);
        $this->dealAt('2026-11-03 10:00', 'Ana open', $ana, ['value' => '300']);
        $this->dealAt('2026-11-04 10:00', 'Ana unassigned', null, ['created_by_admin_id' => $ana->id, 'value' => '50']);
        $this->dealAt('2026-11-05 10:00', 'Bruno open', $bruno, ['value' => '5000']);
        $this->move($won, 'Won', '2026-11-20 10:00');

        $own = $this->dashboard($ana)->assertOk();
        $own->assertJsonPath('data.scope', 'own')
            ->assertJsonPath('data.people', null)
            ->assertJsonPath('data.headline.inquiries', 3)
            ->assertJsonPath('data.headline.won.count', 1)
            ->assertJsonPath('data.headline.open.totals', [['currency' => 'EUR', 'value' => '350.00']]);
        $this->assertSame(3, collect($own->json('data.funnel.stages'))->firstWhere('name', 'New')['reached']);
        $this->assertSame(3, array_sum(array_column($own->json('data.months'), 'inquiries')));

        // Someone else's figures are refused, not quietly dropped.
        $this->dashboard($ana, ['assigned_admin_id' => $bruno->id])->assertForbidden();

        $all = $this->dashboard($boss)->assertOk();
        $all->assertJsonPath('data.scope', 'all')
            ->assertJsonPath('data.headline.inquiries', 4)
            ->assertJsonPath('data.headline.open.totals', [['currency' => 'EUR', 'value' => '5350.00']]);
        $this->assertEqualsCanonicalizing(
            [$ana->name, $bruno->name, $boss->name],
            array_column($all->json('data.people'), 'name'),
        );

        // One person's figures are what that person reads as their own.
        $this->dashboard($boss, ['assigned_admin_id' => $ana->id])->assertOk()
            ->assertJsonPath('data.scope', 'person')
            ->assertJsonPath('data.headline.inquiries', 3)
            ->assertJsonPath('data.headline.open.totals', [['currency' => 'EUR', 'value' => '350.00']]);
    }

    public function test_the_period_and_its_months_are_in_the_tenants_zone(): void
    {
        $boss = $this->manager();

        // São Paulo is UTC-3: 23:30 local on the 30th is 02:30 UTC on the 1st.
        $this->dealAt('2026-10-31 23:50', 'Before', $boss);
        $this->dealAt('2026-11-01 00:05', 'First minute', $boss);
        $this->dealAt('2026-11-30 23:30', 'Last half hour', $boss);
        $this->dealAt('2026-12-01 00:10', 'After', $boss);

        $this->dashboard($boss, ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertOk()
            ->assertJsonPath('data.period', ['from' => '2026-11-01', 'to' => '2026-11-30', 'zone' => self::ZONE])
            ->assertJsonPath('data.headline.inquiries', 2)
            ->assertJsonPath('data.months', [['month' => '2026-11', 'inquiries' => 2, 'won' => 0, 'won_totals' => []]]);

        // The default: the month eleven months back to today.
        $default = $this->dashboard($boss)->assertOk()
            ->assertJsonPath('data.period.from', '2026-01-01')
            ->assertJsonPath('data.period.to', '2026-12-14');
        $this->assertCount(12, $default->json('data.months'));
        $this->assertSame('2026-12', $default->json('data.months.11.month'));
        $this->assertSame(2, $default->json('data.months.10.inquiries'), 'November keeps its last half hour, which UTC puts in December.');
        $this->assertSame(1, $default->json('data.months.11.inquiries'));
    }

    public function test_inquiries_group_by_their_channel_or_by_a_select_field_the_viewer_may_see(): void
    {
        // This fixture adds tenant columns by hand. On MySQL that ALTER
        // commits the test's transaction, and every later test then meets
        // its rows (docs/05, "The mysql-ddl group"). The grouping is plain
        // SQL on a cf_<n> column, so SQLite is enough here; the rest of this
        // file runs on both engines.
        if (DB::connection('tenant')->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Adds columns by hand: SQLite only, see the comment.');
        }

        $boss = $this->manager();
        $seller = $this->salesperson();

        Schema::connection('tenant')->table('deals', function ($table) {
            $table->string('cf_1', 64)->nullable();
            $table->string('cf_2', 64)->nullable();
            $table->string('cf_3', 190)->nullable();
        });
        $found = $this->field('select', 'How did they find us', ['items' => ['options' => [
            ['key' => 'instagram', 'labels' => ['en' => 'Instagram', 'pt' => 'Instagram']],
            ['key' => 'fair', 'labels' => ['en' => 'Wedding fair', 'pt' => 'Feira de casamentos']],
        ]]]);
        $secret = $this->field('select', 'Margin band', ['items' => ['options' => [['key' => 'high', 'labels' => ['en' => 'High']]]]],
            ['hidden' => [(string) Role::where('slug', 'sales')->value('id')]]);
        $text = $this->field('text', 'Notes');

        $a = $this->dealAt('2026-11-02 10:00', 'A', $seller, ['source' => 'platform', 'value' => '800']);
        $b = $this->dealAt('2026-11-03 10:00', 'B', $seller, ['source' => 'platform']);
        $c = $this->dealAt('2026-11-04 10:00', 'C', $seller, ['source' => 'manual']);
        // Tenant columns are not mass assignable; the forms write them through the validator.
        DB::connection('tenant')->table('deals')->whereIn('id', [$a->id, $b->id])->update(['cf_1' => 'instagram']);
        $this->move($a, 'Won', '2026-11-10 10:00');
        $this->move($c, 'Lost', '2026-11-11 10:00', 'Price');

        $bySource = $this->dashboard($boss)->assertOk();
        $this->assertSame([
            ['key' => 'platform', 'label' => null, 'inquiries' => 2, 'won' => 1, 'lost' => 0, 'win_rate' => 1, 'won_totals' => [['currency' => 'EUR', 'value' => '800.00']]],
            ['key' => 'manual', 'label' => null, 'inquiries' => 1, 'won' => 0, 'lost' => 1, 'win_rate' => 0, 'won_totals' => []],
        ], $bySource->json('data.sources.rows'));
        $this->assertSame(
            ['source', "field:{$found->num}", "field:{$secret->num}"],
            array_column($bySource->json('data.sources.options'), 'key'),
            'Select fields only; a text field is no group.',
        );

        $this->dashboard($boss, ['group_by' => "field:{$found->num}"])->assertOk()
            ->assertJsonPath('data.sources.group_by', "field:{$found->num}")
            ->assertJsonPath('data.sources.rows.0.key', 'instagram')
            ->assertJsonPath('data.sources.rows.0.label', 'Instagram')
            ->assertJsonPath('data.sources.rows.0.inquiries', 2)
            ->assertJsonPath('data.sources.rows.1.key', null)
            ->assertJsonPath('data.sources.rows.1.inquiries', 1);

        // A field hidden from the viewer is neither offered nor accepted.
        $sellerOptions = $this->dashboard($seller)->assertOk()->json('data.sources.options');
        $this->assertSame(['source', "field:{$found->num}"], array_column($sellerOptions, 'key'));
        $this->dashboard($seller, ['group_by' => "field:{$secret->num}"])->assertStatus(422)->assertJsonValidationErrors('group_by');
        $this->dashboard($boss, ['group_by' => "field:{$text->num}"])->assertStatus(422);
        $this->dashboard($boss, ['group_by' => 'field:99'])->assertStatus(422);
        $this->dashboard($boss, ['group_by' => 'cf_1'])->assertStatus(422);
    }

    public function test_conversion_counts_what_each_deal_reached_and_where_lost_deals_left_from(): void
    {
        $boss = $this->manager();

        $skipped = $this->dealAt('2026-11-02 10:00', 'Skipped', $boss, ['value' => '400']);
        $lost = $this->dealAt('2026-11-03 10:00', 'Lost', $boss);
        $won = $this->dealAt('2026-11-04 10:00', 'Won', $boss);
        $reopened = $this->dealAt('2026-11-05 10:00', 'Reopened', $boss, ['value' => '100']);
        $this->dealAt('2026-11-06 10:00', 'Fresh', $boss, ['value' => '50']);

        $this->move($skipped, 'Proposal', '2026-11-07 10:00');
        $this->move($lost, 'Contacted', '2026-11-07 11:00');
        $this->move($lost, 'Lost', '2026-11-08 10:00', 'Price');
        $this->move($won, 'Won', '2026-11-09 10:00');
        $this->move($reopened, 'Lost', '2026-11-09 11:00', 'price');
        $this->move($reopened, 'New', '2026-11-10 10:00');

        // Another pipeline's deal is not this pipeline's conversion.
        $events = Pipeline::create(['name' => 'Corporate', 'position' => 1, 'is_active' => true]);
        $first = PipelineStage::create(['pipeline_id' => $events->id, 'name' => 'New', 'position' => 0, 'outcome' => 'open', 'is_active' => true]);
        $this->dealAt('2026-11-06 10:00', 'Elsewhere', $boss, ['stage' => $first]);

        $funnel = $this->dashboard($boss)->assertOk()
            ->assertJsonPath('data.pipeline.name', 'Sales')
            ->json('data.funnel');

        $rows = collect($funnel['stages'])->keyBy('name');
        $this->assertSame(['New', 'Contacted', 'Proposal', 'Won'], $rows->keys()->all(), 'Lost stages are not steps.');
        $this->assertSame([5, 3, 2, 1], $rows->pluck('reached')->all(), 'A skipped stage counts as passed.');
        $this->assertNull($rows['New']['from_previous']);
        $this->assertSame(0.6, $rows['Contacted']['from_previous']);
        $this->assertSame(0.2, $rows['Won']['from_first']);
        $this->assertSame(2, $rows['New']['now']);
        $this->assertSame([['currency' => 'EUR', 'value' => '150.00']], $rows['New']['now_totals']);
        $this->assertSame(1, $rows['Proposal']['now']);
        $this->assertNull($rows['Won']['now'], 'A won stage has no "open now".');

        $this->assertSame(1, $funnel['lost']['count'], 'A reopened deal is not lost.');
        $this->assertSame([['stage_id' => (string) $this->stage('Contacted')->id, 'name' => 'Contacted', 'count' => 1]], $funnel['lost']['by_stage']);
        $this->assertSame([['reason' => 'Price', 'count' => 1]], $funnel['lost']['reasons']);

        // Every pipeline: the headline counts them all, and there is no funnel.
        $this->dashboard($boss, ['pipeline_id' => 'all'])->assertOk()
            ->assertJsonPath('data.pipeline', null)
            ->assertJsonPath('data.funnel', null)
            ->assertJsonPath('data.headline.inquiries', 6);
    }

    public function test_money_stays_in_its_currency_and_empty_figures_are_null(): void
    {
        $boss = $this->manager();

        $this->dashboard($boss)->assertOk()
            ->assertJsonPath('data.headline.win_rate', null)
            ->assertJsonPath('data.headline.median_days_to_win', null)
            ->assertJsonPath('data.headline.open.totals', [])
            ->assertJsonPath('data.funnel.stages.0.from_first', null);

        $this->dealAt('2026-10-01 10:00', 'Euro', $boss, ['value' => '100', 'currency' => 'EUR']);
        $this->dealAt('2026-10-01 10:00', 'Tenant currency', $boss, ['value' => '50.50']);
        $this->dealAt('2026-10-01 10:00', 'Dollar', $boss, ['value' => '200', 'currency' => 'usd']);
        $this->dealAt('2026-10-01 10:00', 'No value', $boss);

        $this->dashboard($boss)->assertOk()->assertJsonPath('data.headline.open.totals', [
            ['currency' => 'EUR', 'value' => '150.50'],
            ['currency' => 'USD', 'value' => '200.00'],
        ]);

        // Days to win is a median: 10, 20, 40 and 100 days give 30.
        foreach ([10, 20, 40, 100] as $days) {
            $deal = $this->dealAt('2026-06-01 10:00', "Won in {$days}", $boss);
            $this->move($deal, 'Won', CarbonImmutable::parse('2026-06-01 10:00')->addDays($days)->format('Y-m-d H:i'));
        }

        $this->dashboard($boss)->assertOk()
            ->assertJsonPath('data.headline.median_days_to_win', 30)
            ->assertJsonPath('data.headline.won.count', 4)
            ->assertJsonPath('data.headline.win_rate', 1);
    }

    public function test_occupancy_counts_the_dates_taken_per_space_in_the_months_ahead(): void
    {
        $hall = Resource::create(['name' => 'Main hall', 'kind' => Resource::SPACE, 'position' => 0]);
        $garden = Resource::create(['name' => 'Garden', 'kind' => Resource::SPACE, 'position' => 1]);
        $tent = Resource::create(['name' => 'Tent', 'kind' => Resource::ITEM]);
        Resource::create(['name' => 'Old room', 'kind' => Resource::SPACE, 'is_active' => false]);

        $book = fn (Resource $r, string $from, string $to, string $state, ?string $expires = null) => ResourceBooking::create([
            'resource_id' => $r->id,
            'starts_at' => "{$from} 00:00:00",
            'ends_at' => "{$to} 00:00:00",
            'state' => $state,
            'hold_expires_at' => $expires,
        ]);

        $book($hall, '2027-01-10', '2027-01-12', ResourceBooking::CONFIRMED);
        $book($hall, '2027-02-05', '2027-02-06', ResourceBooking::HELD, '2026-12-20 00:00:00');
        $book($hall, '2027-02-07', '2027-02-08', ResourceBooking::HELD, '2026-12-10 00:00:00');
        $book($hall, '2027-02-09', '2027-02-10', ResourceBooking::RELEASED);
        $book($hall, '2026-12-31', '2027-01-02', ResourceBooking::CONFIRMED);
        $book($garden, '2028-01-10', '2028-01-11', ResourceBooking::CONFIRMED);
        $book($tent, '2027-01-10', '2027-01-11', ResourceBooking::CONFIRMED);

        $occupancy = $this->dashboard($this->manager(['event-read']))->assertOk()->json('data.occupancy');

        $this->assertSame('2026-12', $occupancy['months'][0]);
        $this->assertSame('2027-11', $occupancy['months'][11]);
        $this->assertSame(['Main hall', 'Garden'], array_column($occupancy['spaces'], 'name'), 'Active spaces only, in order.');

        $hallCells = array_combine($occupancy['months'], $occupancy['spaces'][0]['cells']);
        $this->assertSame(['confirmed' => 1, 'held' => 0], $hallCells['2026-12'], 'New Year\'s Eve is in December.');
        $this->assertSame(['confirmed' => 3, 'held' => 0], $hallCells['2027-01']);
        $this->assertSame(['confirmed' => 0, 'held' => 1], $hallCells['2027-02'], 'A lapsed hold and a released date take nothing.');
        $this->assertSame(0, array_sum(array_merge(...array_map('array_values', $occupancy['spaces'][1]['cells']))), 'Beyond twelve months is not shown.');

        // Without event-read there is no occupancy at all.
        $reader = $this->adminWith(['deal-read', 'deal-read-all'], 'reader');
        $this->dashboard($reader)->assertOk()->assertJsonPath('data.occupancy', null);
    }

    public function test_the_filters_are_validated_and_reading_needs_deal_read(): void
    {
        $boss = $this->manager();

        $this->dashboard($boss, ['from' => '01/11/2026'])->assertStatus(422)->assertJsonValidationErrors('from');
        $this->dashboard($boss, ['from' => '2026-11-10', 'to' => '2026-11-01'])->assertStatus(422)->assertJsonValidationErrors('to');
        $this->dashboard($boss, ['from' => '2022-01-01', 'to' => '2026-01-01'])->assertStatus(422)->assertJsonValidationErrors('from');
        $this->dashboard($boss, ['pipeline_id' => (string) Str::uuid()])->assertStatus(422)->assertJsonValidationErrors('pipeline_id');
        $this->dashboard($boss, ['assigned_admin_id' => (string) Str::uuid()])->assertStatus(422)->assertJsonValidationErrors('assigned_admin_id');

        $this->dashboard($this->adminWith(['contact-read'], 'other'))->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $presentation
     * @param  array<string, array<int, string>>  $roleRules
     */
    private function field(string $type, string $label, array $presentation = [], array $roleRules = []): \App\Models\CustomFieldDefinition
    {
        $definition = app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: 'deals',
            fieldType: $type,
            labels: ['en' => ['label' => $label]],
            isFilterable: false,
            roleRules: $roleRules,
            presentation: $presentation,
        );

        // The columns exist in this fixture (the reconciler is MySQL-only).
        $definition->update(['state' => CustomFieldStates::LIVE]);
        CatalogueLoader::forget();

        return $definition->refresh();
    }
}
