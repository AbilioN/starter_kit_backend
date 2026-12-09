<?php

namespace Tests\Feature\Crm;

use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Pipelines and stages: the tenant's vocabulary, retired rather than deleted,
 * never left without somewhere for a deal to be.
 */
class PipelinesTest extends CrmTestCase
{
    private function manager(): void
    {
        Sanctum::actingAs($this->adminWith(['pipeline-manage', 'deal-read'], 'config'));
    }

    public function test_reading_needs_a_crm_permission_and_writing_needs_pipeline_manage(): void
    {
        Sanctum::actingAs($this->adminWith([], 'nobody'));
        $this->getJson('/api/admin/pipelines')->assertForbidden();

        Sanctum::actingAs($this->adminWith(['contact-read'], 'reader'));
        $this->getJson('/api/admin/pipelines')->assertOk()
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.pipelines.0.name', 'Sales')
            ->assertJsonPath('data.pipelines.0.stages.0.deal_count', 0);

        $this->postJson('/api/admin/pipelines', ['name' => 'x', 'stages' => [['name' => 'a']]])->assertForbidden();
        $this->patchJson('/api/admin/pipeline-stages/'.$this->stage('New')->id, ['name' => 'Fresh'])->assertForbidden();
    }

    public function test_exactly_one_pipeline_is_the_default(): void
    {
        $this->manager();

        $weddings = $this->postJson('/api/admin/pipelines', [
            'name' => 'Weddings',
            'is_default' => true,
            'stages' => [
                ['name' => 'Inquiry', 'color' => '#999999'],
                ['name' => 'Visit'],
                ['name' => 'Contract signed', 'outcome' => 'won', 'grants_portal' => true],
                ['name' => 'Lost', 'outcome' => 'lost'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.is_default', true)
            ->assertJsonPath('data.stages.2.grants_portal', true)
            ->assertJsonPath('data.stages.2.outcome', 'won')
            ->json('data');

        $this->assertSame(1, Pipeline::where('is_default', true)->count());
        $this->assertFalse(Pipeline::where('name', 'Sales')->first()->is_default);

        // Unmarking the default directly is refused: make another the default.
        $this->patchJson("/api/admin/pipelines/{$weddings['id']}", ['is_default' => false])->assertStatus(409);
        $this->deleteJson("/api/admin/pipelines/{$weddings['id']}")->assertStatus(409)
            ->assertJsonPath('message', 'This is the default pipeline. Make another one the default before retiring it.');

        $sales = Pipeline::where('name', 'Sales')->first();
        $this->patchJson("/api/admin/pipelines/{$sales->id}", ['is_default' => true])->assertOk();
        $this->deleteJson("/api/admin/pipelines/{$weddings['id']}")->assertOk()->assertJsonPath('data.is_active', false);

        // The last active pipeline stays.
        $this->deleteJson("/api/admin/pipelines/{$sales->id}")->assertStatus(409);

        // And a retired one comes back.
        $this->patchJson("/api/admin/pipelines/{$weddings['id']}", ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
    }

    public function test_a_stage_holding_deals_is_retired_only_with_somewhere_to_move_them(): void
    {
        $rep = $this->salesperson();
        $contact = $this->contact('C', $rep);
        $contacted = $this->stage('Contacted');
        $deals = collect(range(1, 3))->map(fn ($i) => $this->deal("D{$i}", $contact, $rep, ['stage' => $contacted]));

        $this->manager();

        $this->deleteJson("/api/admin/pipeline-stages/{$contacted->id}")->assertStatus(409)
            ->assertJsonPath('message', '3 deals are still in this stage. Choose a stage to move them to.');

        // Not into itself, and not into a retired stage.
        $this->deleteJson("/api/admin/pipeline-stages/{$contacted->id}", ['move_to' => $contacted->id])->assertStatus(409);

        $proposal = $this->stage('Proposal');
        $this->deleteJson("/api/admin/pipeline-stages/{$contacted->id}", ['move_to' => $proposal->id])
            ->assertOk()->assertJsonPath('data.moved_deals', 3)->assertJsonPath('data.is_active', false);

        foreach ($deals as $deal) {
            $this->assertSame((string) $proposal->id, (string) $deal->fresh()->stage_id);
            // Moved through the use case: each got its history row.
            $this->assertTrue(DB::table('deal_stage_history')->where('deal_id', $deal->id)->where('to_label', 'Proposal')->exists());
        }

        // Back again on request.
        $this->patchJson("/api/admin/pipeline-stages/{$contacted->id}", ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
    }

    public function test_the_last_active_stage_stays_and_reordering_must_name_every_stage(): void
    {
        $this->manager();

        $pipeline = $this->postJson('/api/admin/pipelines', ['name' => 'Tiny', 'stages' => [['name' => 'Only']]])->assertCreated()->json('data');
        $only = $pipeline['stages'][0]['id'];

        $this->deleteJson("/api/admin/pipeline-stages/{$only}")->assertStatus(409)
            ->assertJsonPath('message', 'This is the last active stage of its pipeline. Add another before retiring it.');

        $second = $this->postJson("/api/admin/pipelines/{$pipeline['id']}/stages", ['name' => 'Second', 'outcome' => 'won'])
            ->assertCreated()->assertJsonPath('data.position', 2)->json('data.id');

        $this->putJson("/api/admin/pipelines/{$pipeline['id']}/stage-order", ['stage_ids' => [$second]])->assertStatus(409);

        $this->putJson("/api/admin/pipelines/{$pipeline['id']}/stage-order", ['stage_ids' => [$second, $only]])
            ->assertOk()
            ->assertJsonPath('data.stages.0.name', 'Second')
            ->assertJsonPath('data.stages.1.name', 'Only');
    }

    public function test_changing_a_stages_outcome_does_not_rewrite_its_deals(): void
    {
        $rep = $this->salesperson();
        $deal = $this->deal('D', $this->contact('C', $rep), $rep, ['stage' => $this->stage('Proposal')]);

        $this->manager();
        $this->patchJson('/api/admin/pipeline-stages/'.$this->stage('Proposal')->id, ['outcome' => 'won', 'name' => 'Agreed'])
            ->assertOk()->assertJsonPath('data.name', 'Agreed');

        // A tenant correcting a flag has not just won every deal in the column.
        $this->assertNull($deal->fresh()->won_at);
        $this->assertSame('won', PipelineStage::find($deal->stage_id)->outcome);
        $this->assertSame(1, Deal::count());
    }
}
