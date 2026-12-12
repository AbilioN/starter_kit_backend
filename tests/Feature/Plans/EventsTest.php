<?php

namespace Tests\Feature\Plans;

use App\Models\AuditLog;
use App\Models\EventGuest;
use App\Models\ResourceBooking;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Events on a space (root docs/28 §3, §6, §9): the date never sold twice,
 * holds that lapse on their own, the plan copied from a layout, guests and
 * seating.
 */
class EventsTest extends PlansTestCase
{
    private function coordinator(string $role = 'sales'): \App\Models\Admin
    {
        return $this->adminWith([
            'contact-create', 'contact-read', 'contact-update',
            'deal-create', 'deal-read', 'deal-update',
            'resource-read',
        ], $role);
    }

    /** A space with a structure and a 2-table layout. */
    private function venue(): array
    {
        $space = $this->space('Hall');
        $layout = $this->layoutOf($space, 'Banquet');
        app(\App\Application\UseCases\Plans\SavePlanDocumentUseCase::class)
            ->saveLayout($layout, 0, $this->doc([$this->table('t1', 500, 500), $this->table('t2', 900, 500)]), null, null);

        return [$space, $layout->refresh()];
    }

    public function test_the_same_saturday_is_never_sold_twice_even_to_a_colleague_who_cannot_see_the_first(): void
    {
        [$space] = $this->venue();
        $alice = $this->coordinator('sales');
        $bob = $this->coordinator('sales');

        Sanctum::actingAs($alice);
        $aliceDeal = $this->deal('Wedding Silva', $this->contact('Silva', $alice), $alice);
        $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'deal_id' => $aliceDeal->id, 'date' => '2027-06-12'])
            ->assertCreated()
            ->assertJsonPath('data.state', 'held')
            ->assertJsonPath('data.title', 'Wedding Silva');

        Sanctum::actingAs($bob);
        $bobDeal = $this->deal('Wedding Costa', $this->contact('Costa', $bob), $bob);
        $refusal = $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'deal_id' => $bobDeal->id, 'date' => '2027-06-12'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'date_taken');

        // The refusal names the dates, never the colleague's deal; and a
        // one-day booking is named by its day, not by the midnight it ends at.
        $this->assertStringNotContainsString('Silva', $refusal->getContent());
        $this->assertStringContainsString('2027-06-12', $refusal->json('message'));
        $this->assertStringNotContainsString('2027-06-13', $refusal->json('message'));

        // The calendar shows the date taken, masked.
        $this->getJson('/api/admin/events?from=2027-06-01&to=2027-06-30')->assertOk()
            ->assertJsonPath('data.0.masked', true)
            ->assertJsonPath('data.0.title', null)
            ->assertJsonPath('data.0.state', 'held');

        // The next day is free.
        $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'deal_id' => $bobDeal->id, 'date' => '2027-06-13'])->assertCreated();
    }

    public function test_a_hold_stops_blocking_at_its_expiry_even_with_the_scheduler_stopped(): void
    {
        [$space] = $this->venue();
        $rep = $this->coordinator();
        Sanctum::actingAs($rep);
        $deal = $this->deal('W', $this->contact('C', $rep), $rep);

        $id = $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'deal_id' => $deal->id, 'date' => '2027-06-12', 'hold_days' => 3])
            ->assertCreated()->json('data.id');

        $this->travel(4)->days();

        // Nothing has run; the row still says `held`, but it blocks nobody.
        $this->assertSame('held', ResourceBooking::find($id)->state);
        $this->getJson("/api/admin/events/{$id}")->assertOk()->assertJsonPath('data.state', 'released');

        $other = $this->deal('W2', $this->contact('C2', $rep), $rep);
        $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'deal_id' => $other->id, 'date' => '2027-06-12'])->assertCreated();

        // A lapsed hold is released for every purpose, before any tidy-up:
        // it is not confirmed, extended or edited, so the same click never
        // works at 10:05 and fails at 11:05.
        $this->postJson("/api/admin/events/{$id}/confirm")->assertStatus(409)->assertJsonPath('code', 'released');
        $this->postJson("/api/admin/events/{$id}/extend-hold", ['days' => 3])->assertStatus(409)->assertJsonPath('code', 'released');
        $this->patchJson("/api/admin/events/{$id}", ['title' => 'Still ours?'])->assertStatus(409)->assertJsonPath('code', 'released');
        $this->postJson("/api/admin/events/{$id}/guests", ['guests' => [['name' => 'Ana']]])->assertStatus(409)->assertJsonPath('code', 'released');

        // The scheduled tidy-up makes the row say what was already true.
        Artisan::call('bookings:expire-holds', ['--tenant' => 'crm']);
        $this->assertSame('released', ResourceBooking::find($id)->state);
        $this->assertSame('expired', ResourceBooking::find($id)->release_reason);
    }

    public function test_losing_a_deal_frees_its_holds_but_never_its_confirmed_bookings(): void
    {
        [$space] = $this->venue();
        $rep = $this->coordinator();
        Sanctum::actingAs($rep);
        $deal = $this->deal('W', $this->contact('C', $rep), $rep);

        $held = $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'deal_id' => $deal->id, 'date' => '2027-06-12'])->json('data.id');
        $confirmed = $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'deal_id' => $deal->id, 'date' => '2027-06-19'])->json('data.id');
        $this->postJson("/api/admin/events/{$confirmed}/confirm")->assertOk()->assertJsonPath('data.state', 'confirmed');

        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->stage('Lost')->id])->assertOk();

        $this->assertSame(['released', 'lost'], [ResourceBooking::find($held)->state, ResourceBooking::find($held)->release_reason]);
        $this->assertSame('confirmed', ResourceBooking::find($confirmed)->state);

        // A lost deal books nothing new.
        $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'deal_id' => $deal->id, 'date' => '2027-07-03'])
            ->assertStatus(409)->assertJsonPath('code', 'deal_lost');
    }

    public function test_booking_copies_the_layout_and_the_two_are_edited_apart(): void
    {
        [$space, $layout] = $this->venue();
        $rep = $this->coordinator();
        Sanctum::actingAs($rep);
        $deal = $this->deal('W', $this->contact('C', $rep), $rep);

        $event = $this->postJson('/api/admin/events', [
            'resource_id' => $space->id, 'deal_id' => $deal->id, 'date' => '2027-06-12', 'layout_id' => $layout->id,
        ])->assertCreated()
            ->assertJsonPath('data.plan.capacity_seated', 20)
            ->assertJsonPath('data.plan.source_layout_version', 1)
            ->assertJsonPath('data.can.edit', true)
            ->json('data');

        // The coordinator places the DJ for this wedding only.
        $doc = $event['plan']['document'];
        $doc['elements'][] = ['id' => 'dj', 'kind' => 'rect', 'layer' => 'furniture', 'type' => 'dj_booth', 'x' => 1500, 'y' => 1000, 'w' => 200, 'h' => 100];

        $this->putJson("/api/admin/events/{$event['id']}/plan", ['base_version' => 1, 'document' => $doc])->assertOk()
            ->assertJsonPath('data.plan.current_version', 2)
            ->assertJsonPath('data.plan.summary.element_count', 3);

        Sanctum::actingAs($this->adminWith(['resource-read'], 'viewer'));
        $this->getJson("/api/admin/space-layouts/{$layout->id}")->assertOk()->assertJsonPath('data.element_count', 2);
    }

    public function test_guests_are_seated_moved_and_warned_about_before_a_table_goes(): void
    {
        [$space, $layout] = $this->venue();
        $rep = $this->coordinator();
        Sanctum::actingAs($rep);
        $deal = $this->deal('W', $this->contact('C', $rep), $rep);
        $event = $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'deal_id' => $deal->id, 'date' => '2027-06-12', 'layout_id' => $layout->id])->json('data');
        $id = $event['id'];

        $guests = $this->postJson("/api/admin/events/{$id}/guests", ['guests' => [
            ['name' => 'Ana', 'group_label' => "Bride's family", 'tags' => ['vegetarian', 'child'], 'allergy_note' => 'Peanuts'],
            ['name' => 'Rui'],
        ]])->assertCreated()
            ->assertJsonPath('data.0.tags', ['vegetarian', 'child'])
            ->json('data');

        // The tags are a fixed list (§9): nothing free-form about a third party.
        $this->postJson("/api/admin/events/{$id}/guests", ['guests' => [['name' => 'X', 'tags' => ['difficult']]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['guests.0.tags.0']);

        [$ana, $rui] = [$guests[0]['id'], $guests[1]['id']];

        $seated = $this->putJson("/api/admin/events/{$id}/seats/t2.s1", ['guest_id' => $ana])->assertOk()
            ->assertJsonPath('data.plan.seated_count', 1)
            ->json('data');
        $this->assertSame('Ana', $seated['seats']['t2.s1']['guest_name']);
        $this->assertSame('t2.s1', collect($seated['guests'])->firstWhere('id', $ana)['seat_id']);

        // One chair, one person.
        $this->putJson("/api/admin/events/{$id}/seats/t2.s1", ['guest_id' => $rui])->assertStatus(409)->assertJsonPath('code', 'seat_taken');

        // Moving Ana frees her old seat.
        $this->putJson("/api/admin/events/{$id}/seats/t2.s2", ['guest_id' => $ana])->assertOk();
        $this->putJson("/api/admin/events/{$id}/seats/t2.s1", ['guest_id' => $rui])->assertOk()->assertJsonPath('data.plan.seated_count', 2);
        $this->putJson("/api/admin/events/{$id}/seats/nope.s1", ['guest_id' => $rui])->assertUnprocessable();

        // Removing table 2 would unseat both: asked first, done only when confirmed.
        $doc = $event['plan']['document'];
        $doc['elements'] = [$doc['elements'][0]];

        $this->putJson("/api/admin/events/{$id}/plan", ['base_version' => 1, 'document' => $doc])
            ->assertStatus(409)
            ->assertJsonPath('code', 'unseat_required')
            ->assertJsonCount(2, 'data.guests');

        $this->putJson("/api/admin/events/{$id}/plan", ['base_version' => 1, 'document' => $doc, 'unseat_confirmed' => true])->assertOk()
            ->assertJsonPath('data.plan.seated_count', 0)
            ->assertJsonPath('data.plan.guest_count', 2);

        // Nobody was deleted; they are unseated.
        $this->assertSame(2, EventGuest::count());
    }

    public function test_guests_never_reach_the_audit_log_and_their_allergies_stay_with_the_editors(): void
    {
        [$space, $layout] = $this->venue();
        $rep = $this->coordinator();
        Sanctum::actingAs($rep);
        $deal = $this->deal('W', $this->contact('C', $rep), $rep);
        $id = $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'deal_id' => $deal->id, 'date' => '2027-06-12', 'layout_id' => $layout->id])->json('data.id');

        $this->postJson("/api/admin/events/{$id}/guests", ['guests' => [['name' => 'Guest-NEEDLE', 'allergy_note' => 'Shellfish-NEEDLE']]])->assertCreated();

        $audit = AuditLog::query()->get()->map(fn ($l) => json_encode([$l->old_values, $l->new_values]))->implode("\n");
        $this->assertStringNotContainsString('NEEDLE', $audit);
        $this->assertStringContainsString('guest_count', $audit);

        // Encrypted at rest.
        $this->assertStringNotContainsString('Shellfish', (string) DB::connection('tenant')->table('event_guests')->value('allergy_note'));

        // A reader of the deal sees the guest, not the health note.
        $reader = $this->adminWith(['deal-read', 'deal-read-all'], 'reader');
        Sanctum::actingAs($reader);
        $guest = $this->getJson("/api/admin/events/{$id}")->assertOk()->assertJsonPath('data.can.edit', false)->json('data.guests.0');
        $this->assertSame('Guest-NEEDLE', $guest['name']);
        $this->assertArrayNotHasKey('allergy_note', $guest);
        $this->postJson("/api/admin/events/{$id}/guests", ['guests' => [['name' => 'X']]])->assertForbidden();
    }

    public function test_whoever_may_book_may_choose_a_space_but_not_read_its_plan(): void
    {
        [$space] = $this->venue();
        Sanctum::actingAs($this->adminWith(['deal-read', 'deal-update'], 'seller'));

        // The catalogue is the palette of an event's plan, which they may edit.
        $this->getJson('/api/admin/plan-element-types')->assertOk();
        $this->postJson('/api/admin/plan-element-types', ['key' => 'x'])->assertForbidden();

        $this->getJson('/api/admin/resources')->assertOk()->assertJsonPath('data.0.name', 'Hall');
        $this->getJson("/api/admin/resources/{$space->id}")->assertOk()->assertJsonPath('data.layouts.0.name', 'Banquet');
        $this->getJson("/api/admin/resources/{$space->id}/structure")->assertForbidden();
    }

    public function test_the_tenants_own_event_needs_event_permissions(): void
    {
        [$space, $layout] = $this->venue();

        Sanctum::actingAs($this->coordinator());
        $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'title' => 'Jazz night', 'date' => '2027-09-01'])->assertForbidden();

        Sanctum::actingAs($this->adminWith(['event-read', 'event-manage', 'resource-read'], 'events'));
        $this->postJson('/api/admin/events', ['resource_id' => $space->id, 'date' => '2027-09-01'])->assertUnprocessable()->assertJsonValidationErrors(['title']);

        $id = $this->postJson('/api/admin/events', [
            'resource_id' => $space->id, 'title' => 'Jazz night', 'date' => '2027-09-01', 'state' => 'confirmed',
            'layout_id' => $layout->id, 'sells_seats' => true,
        ])->assertCreated()
            ->assertJsonPath('data.own_event', true)
            ->assertJsonPath('data.state', 'confirmed')
            ->assertJsonPath('data.plan.sells_seats', true)
            ->json('data.id');

        Sanctum::actingAs($this->adminWith(['event-read'], 'event-viewer'));
        $this->getJson("/api/admin/events/{$id}")->assertOk()->assertJsonPath('data.can', ['edit' => false, 'sell' => false]);
        $this->postJson("/api/admin/events/{$id}/release")->assertForbidden();
    }
}
