<?php

namespace Tests\Feature\Crm;

use App\Models\Deal;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Deals (root docs/27 §4): where a new one lands, what a stage change writes,
 * and what the board shows of a colleague's work.
 */
class DealsTest extends CrmTestCase
{
    public function test_a_new_deal_lands_in_the_default_pipelines_entry_stage(): void
    {
        $rep = $this->salesperson();
        $contact = $this->contact('Inês', $rep);
        Sanctum::actingAs($rep);

        $response = $this->postJson('/api/admin/deals', [
            'contact_id' => $contact->id,
            'title' => 'Wedding — June 2027',
            'value' => '18500.50',
            'currency' => 'eur',
        ])->assertCreated();

        $response->assertJsonPath('data.stage.name', 'New')
            ->assertJsonPath('data.outcome', 'open')
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.value', '18500.50')
            ->assertJsonPath('data.contact.name', 'Inês');

        $deal = Deal::findOrFail($response->json('data.id'));
        $this->assertSame((string) $this->defaultPipeline()->id, (string) $deal->pipeline_id);
        $this->assertNotNull($deal->stage_changed_at);

        // Its first history row: from nowhere into New, by the person who made it.
        $history = DB::table('deal_stage_history')->where('deal_id', $deal->id)->get();
        $this->assertCount(1, $history);
        $this->assertNull($history[0]->from_label);
        $this->assertSame('New', $history[0]->to_label);
        $this->assertSame((string) $rep->id, (string) $history[0]->changed_by_admin_id);
    }

    public function test_moving_a_deal_keeps_its_outcome_timestamps_true(): void
    {
        $rep = $this->salesperson();
        $deal = $this->deal('Gala', $this->contact('Org', $rep), $rep);
        Sanctum::actingAs($rep);

        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->stage('Won')->id])
            ->assertOk()->assertJsonPath('data.outcome', 'won');
        $this->assertNotNull($deal->fresh()->won_at);

        // Reopened: no longer won. `won_at` says what is true now.
        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->stage('Proposal')->id])
            ->assertOk()->assertJsonPath('data.outcome', 'open');
        $this->assertNull($deal->fresh()->won_at);

        $this->patchJson("/api/admin/deals/{$deal->id}/stage", [
            'stage_id' => $this->stage('Lost')->id,
            'lost_reason' => 'Date unavailable',
        ])->assertOk()->assertJsonPath('data.outcome', 'lost')->assertJsonPath('data.lost_reason', 'Date unavailable');

        $fresh = $deal->fresh();
        $this->assertNotNull($fresh->lost_at);
        $this->assertNull($fresh->won_at);

        // One row per change, each with its labels copied. (Several land in
        // the same second here, so the set is compared, not the order.)
        $this->assertEqualsCanonicalizing(
            ['New', 'Won', 'Proposal', 'Lost'],
            DB::table('deal_stage_history')->where('deal_id', $deal->id)->pluck('to_label')->all(),
        );
        $this->assertSame(4, DB::table('deal_stage_history')->where('deal_id', $deal->id)->count());

        // The outcome filter reads those columns.
        $this->getJson('/api/admin/deals?outcome=lost')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/deals?outcome=won')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_deal_can_move_to_another_pipeline_through_one_of_its_stages(): void
    {
        $rep = $this->salesperson();
        $deal = $this->deal('Switch', $this->contact('X', $rep), $rep);

        Sanctum::actingAs($this->adminWith(['pipeline-manage', 'deal-read'], 'config'));
        $other = $this->postJson('/api/admin/pipelines', [
            'name' => 'Corporate events',
            'stages' => [['name' => 'Briefing'], ['name' => 'Signed', 'outcome' => 'won']],
        ])->assertCreated()->json('data');

        Sanctum::actingAs($rep);
        $this->patchJson("/api/admin/deals/{$deal->id}", ['stage_id' => $other['stages'][0]['id'], 'title' => 'Switched'])
            ->assertOk()->assertJsonPath('data.pipeline_id', $other['id'])->assertJsonPath('data.title', 'Switched');
    }

    public function test_the_board_counts_every_deal_but_sums_only_the_readable_ones(): void
    {
        $rep = $this->salesperson();
        $colleague = $this->salesperson();

        $mine = $this->contact('Mine', $rep);
        $theirs = $this->contact('Theirs', $colleague);

        $this->deal('A', $mine, $rep, ['value' => 1000]);
        $this->deal('B', $mine, $rep, ['value' => 500]);
        $this->deal('Secret', $theirs, $colleague, ['value' => 99999]);
        $this->deal('Elsewhere', $mine, $rep, ['stage' => $this->stage('Proposal'), 'value' => 7]);

        Sanctum::actingAs($rep);

        $board = $this->getJson('/api/admin/deals/board')->assertOk()->json('data');
        $columns = collect($board['columns'])->keyBy(fn ($c) => $c['stage']['name']);

        $this->assertSame(['New', 'Contacted', 'Proposal', 'Won', 'Lost'], $columns->keys()->all());

        $new = $columns['New'];
        $this->assertSame(3, $new['count']);
        // 1500, not 101499: the colleague's value would come back by subtraction.
        $this->assertSame([['currency' => null, 'value' => '1500.00']], $new['totals']);

        $secret = collect($new['deals'])->firstWhere('masked', true);
        $this->assertNull($secret['title']);
        $this->assertNull($secret['value']);
        $this->assertSame([], $secret['contact']);
        $this->assertSame('New', $secret['stage']['name']);

        $this->assertSame(1, $columns['Proposal']['count']);

        // A search narrows to readable rows only: "Secret" finds nothing.
        $this->getJson('/api/admin/deals/board?q=Secret')->assertOk()->assertJsonPath('data.columns.0.count', 0);

        // read-all sees and sums everything.
        Sanctum::actingAs($this->adminWith(['deal-read', 'deal-read-all'], 'manager'));
        $this->getJson('/api/admin/deals/board')->assertOk()
            ->assertJsonPath('data.columns.0.totals.0.value', '101499.00');
    }

    public function test_sorting_by_value_never_orders_a_colleagues_deal_by_its_value(): void
    {
        $rep = $this->salesperson();
        $colleague = $this->salesperson();

        $mine = $this->contact('Mine', $rep);
        $theirs = $this->contact('Theirs', $colleague);

        $this->deal('Small', $mine, $rep, ['value' => 400]);
        $this->deal('Big', $mine, $rep, ['value' => 900]);
        $this->deal('Cheap secret', $theirs, $colleague, ['value' => 10]);
        $this->deal('Dear secret', $theirs, $colleague, ['value' => 99999]);

        Sanctum::actingAs($rep);

        $asc = $this->getJson('/api/admin/deals?sort=value&direction=asc')->assertOk()->json('data');
        $desc = $this->getJson('/api/admin/deals?sort=value&direction=desc')->assertOk()->json('data');

        // Readable rows first, in value order; masked rows after them.
        $this->assertSame(['Small', 'Big', null, null], array_column($asc, 'title'));
        $this->assertSame(['Big', 'Small', null, null], array_column($desc, 'title'));

        // Flipping the direction does not move the masked rows: their value
        // played no part in where they landed.
        $masked = fn (array $rows) => array_column(array_slice($rows, 2), 'id');
        $this->assertSame($masked($asc), $masked($desc));

        // A date a masked row shows anyway still sorts every row.
        $byDate = $this->getJson('/api/admin/deals?sort=created_at&direction=asc')->assertOk()->json('data');
        $this->assertCount(4, $byDate);

        // read-all sorts everything by value.
        Sanctum::actingAs($this->adminWith(['deal-read', 'deal-read-all'], 'manager'));
        $this->assertSame(
            ['Cheap secret', 'Small', 'Big', 'Dear secret'],
            array_column($this->getJson('/api/admin/deals?sort=value&direction=asc')->json('data'), 'title'),
        );
    }

    public function test_a_deal_is_only_attached_to_a_contact_its_author_can_read(): void
    {
        $rep = $this->salesperson();
        $colleague = $this->salesperson();
        $theirs = $this->contact('Theirs', $colleague);

        Sanctum::actingAs($rep);

        $this->postJson('/api/admin/deals', ['contact_id' => $theirs->id, 'title' => 'Poach'])->assertForbidden();
        $this->assertSame(0, Deal::count());

        $deal = $this->deal('Theirs', $theirs, $colleague);
        $this->getJson("/api/admin/deals/{$deal->id}")->assertForbidden();
        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->stage('Won')->id])->assertForbidden();
        $this->deleteJson("/api/admin/deals/{$deal->id}")->assertForbidden();
    }

    public function test_a_retired_stage_cannot_receive_a_deal(): void
    {
        $rep = $this->salesperson();
        $deal = $this->deal('D', $this->contact('C', $rep), $rep);

        $contacted = $this->stage('Contacted');
        $contacted->update(['is_active' => false]);

        Sanctum::actingAs($rep);

        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $contacted->id])
            ->assertStatus(409)->assertJsonPath('message', 'That stage is retired. Choose an active one.');
    }

    public function test_the_deal_page_shows_its_history_and_deleting_is_soft(): void
    {
        $rep = $this->salesperson();
        $deal = $this->deal('Hist', $this->contact('C', $rep), $rep);
        Sanctum::actingAs($rep);

        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->stage('Contacted')->id])->assertOk();

        $this->getJson("/api/admin/deals/{$deal->id}")->assertOk()
            ->assertJsonPath('data.pipeline.name', 'Sales')
            ->assertJsonCount(2, 'stage_history');

        $this->deleteJson("/api/admin/deals/{$deal->id}")->assertOk();
        $this->assertSoftDeleted('deals', ['id' => $deal->id]);
        $this->getJson('/api/admin/deals')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_permissions_are_required(): void
    {
        $reader = $this->adminWith(['deal-read', 'contact-read'], 'reader');
        $contact = $this->contact('C', $reader);
        Sanctum::actingAs($reader);

        $this->postJson('/api/admin/deals', ['contact_id' => $contact->id, 'title' => 'x'])->assertForbidden();

        Sanctum::actingAs($this->adminWith([], 'nobody'));
        $this->getJson('/api/admin/deals')->assertForbidden();
        $this->getJson('/api/admin/deals/board')->assertForbidden();
    }
}
