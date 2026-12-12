<?php

namespace Tests\Feature\Portal;

use App\Application\UseCases\Events\ChangeBookingStateUseCase;
use App\Application\UseCases\Events\SeatGuestsUseCase;
use App\Application\UseCases\Events\SellSeatsUseCase;
use App\Application\UseCases\Plans\SavePlanDocumentUseCase;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\EventGuest;
use App\Models\PlanElementType;
use App\Models\ResourceBooking;
use App\Models\User;

/**
 * The customer portal (root docs/29 §5.7): a client's events, guests,
 * seating and — on an adaptable space — furniture, through the panel's own
 * use cases and never past their rules.
 */
class PortalApiTest extends PortalTestCase
{
    public function test_me_and_home_describe_the_client_and_answer_in_their_language(): void
    {
        [$contact, $deal, $account] = $this->client('Ana Lima', 'pt');
        [$space, $layout] = $this->venue();
        $this->book($space, $deal, '2027-06-12', $layout);

        $this->portal('GET', '/me', $account)->assertOk()
            ->assertJsonPath('name', 'Ana Lima')
            ->assertJsonPath('email', 'ana-lima@example.com')
            ->assertJsonPath('locale', 'pt')
            ->assertJsonPath('contact.id', (string) $contact->id)
            ->assertJsonPath('business.name', 'Testing Tenant')
            ->assertJsonStructure(['business' => ['name', 'logo_url', 'primary_color']]);

        // The section title follows the client's language: the portal user
        // is authenticated before SetLocale reads them.
        $this->portal('GET', '/home', $account)->assertOk()
            ->assertExactJson(['sections' => [['type' => 'events', 'title' => 'Os seus eventos', 'count' => 1]]]);

        // A refusal speaks it too.
        $this->portal('GET', '/events/'.\Illuminate\Support\Str::uuid(), $account)->assertNotFound()
            ->assertJsonPath('message', 'Não encontrado.');
    }

    public function test_a_client_sees_their_own_held_and_confirmed_events_and_nobody_elses(): void
    {
        [, $deal, $account] = $this->client('Ana');
        [, $otherDeal, $otherAccount] = $this->client('Bia');
        [$space, $layout] = $this->venue();

        $mine = $this->book($space, $deal, '2027-06-12', $layout);
        $held = $this->book($space, $deal, '2027-06-19', $layout, ResourceBooking::HELD);
        $released = $this->book($space, $deal, '2027-06-26', $layout);
        app(ChangeBookingStateUseCase::class)->release($released, 'manual');
        $theirs = $this->book($space, $otherDeal, '2027-07-03', $layout);
        $gala = $this->book($space, null, '2027-07-10', $layout);

        $list = $this->portal('GET', '/events', $account)->assertOk()->json();
        $this->assertSame([(string) $mine->id, (string) $held->id], array_column($list, 'id'));
        $this->assertSame(['id', 'title', 'resource', 'starts_at', 'ends_at', 'state', 'hold_expires_at', 'capacity_seated', 'guest_count', 'seated_count'], array_keys($list[0]));
        $this->assertSame(['confirmed', 'held'], array_column($list, 'state'));
        $this->assertNull($list[0]['hold_expires_at']);
        $this->assertNotNull($list[1]['hold_expires_at']);
        $this->assertSame(8, $list[0]['capacity_seated']);

        // Another client's event, the tenant's own event: 404, never 403.
        $this->portal('GET', "/events/{$theirs->id}", $account)->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->portal('GET', "/events/{$gala->id}", $account)->assertNotFound();
        $this->portal('POST', "/events/{$theirs->id}/guests", $account, ['guests' => [['name' => 'X']]])->assertNotFound();
        $this->portal('GET', "/events/{$theirs->id}", $otherAccount)->assertOk();

        // A released event of theirs still reads, and changes nothing.
        $this->portal('GET', "/events/{$released->id}", $account)->assertOk()
            ->assertJsonPath('state', 'released')
            ->assertJsonPath('can', ['guests' => false, 'seat' => false, 'rearrange' => false]);
        $this->portal('POST', "/events/{$released->id}/guests", $account, ['guests' => [['name' => 'X']]])
            ->assertStatus(409)->assertJsonPath('code', 'released');
    }

    public function test_guests_are_kept_and_seated_through_the_panels_own_rules(): void
    {
        [, $deal, $account] = $this->client('Ana');
        [$space, $layout] = $this->venue();
        $event = $this->book($space, $deal, '2027-06-12', $layout);

        $created = $this->portal('POST', "/events/{$event->id}/guests", $account, ['guests' => [
            ['name' => 'Rui', 'group_label' => 'Family', 'tags' => ['child', 'vegan'], 'allergy_note' => 'Peanuts', 'rsvp' => 'yes'],
            ['name' => 'Sara'],
        ]])->assertCreated()->json();

        $this->assertSame(['Rui', 'Sara'], array_column($created, 'name'));
        $this->assertSame(['child', 'vegan'], $created[0]['tags']);
        $this->assertSame('Peanuts', $created[0]['allergy_note']);
        $this->assertSame(['portal', 'portal'], EventGuest::query()->orderBy('name')->pluck('created_via')->all());

        [$rui, $sara] = array_column($created, 'id');

        $this->portal('PATCH', "/guests/{$sara}", $account, ['rsvp' => 'no', 'tags' => ['high_chair']])->assertOk()
            ->assertJsonPath('rsvp', 'no')
            ->assertJsonPath('tags', ['high_chair']);
        $this->portal('PATCH', "/guests/{$sara}", $account, ['tags' => ['not-a-tag']])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        // Seat Rui; move him; empty the seat.
        $seated = $this->portal('PUT', "/events/{$event->id}/seats/t1.s1", $account, ['guest_id' => $rui])->assertOk()
            ->assertJsonPath('seated_count', 1);
        $this->assertSame(['guest_id' => $rui, 'guest_name' => 'Rui'], $seated->json('seats')['t1.s1']);
        $this->assertSame('t1.s1', collect($seated->json('guests'))->firstWhere('id', $rui)['seat_id']);
        $this->portal('PUT', "/events/{$event->id}/seats/t1.s2", $account, ['guest_id' => $rui])->assertOk();
        $this->portal('PUT', "/events/{$event->id}/seats/t1.s2", $account, ['guest_id' => $sara])
            ->assertStatus(409)->assertJsonPath('code', 'seat_taken');
        $this->portal('PUT', "/events/{$event->id}/seats/nowhere", $account, ['guest_id' => $sara])->assertStatus(422);
        $detail = $this->portal('PUT', "/events/{$event->id}/seats/t1.s2", $account, ['guest_id' => null])->assertOk()->json();
        $this->assertEquals((object) [], (object) $detail['seats']);

        // Delete: 204, and gone.
        $this->portal('DELETE', "/guests/{$sara}", $account)->assertNoContent();
        $this->assertNull(EventGuest::find($sara));

        // Somebody else's guest is not there at all.
        [, $otherDeal, $otherAccount] = $this->client('Bia');
        $other = $this->book($space, $otherDeal, '2027-07-03', $layout);
        $theirGuest = $this->portal('POST', "/events/{$other->id}/guests", $otherAccount, ['guests' => [['name' => 'Tiago']]])->json('0.id');
        $this->portal('PATCH', "/guests/{$theirGuest}", $account, ['name' => 'Hacked'])->assertNotFound();
        $this->portal('DELETE', "/guests/{$theirGuest}", $account)->assertNotFound();
        $this->portal('PUT', "/events/{$event->id}/seats/t1.s3", $account, ['guest_id' => $theirGuest])->assertNotFound();

        // The audit log names the client as the one who acted.
        $this->assertTrue(AuditLog::query()->where('user_type', 'User')->exists());
    }

    public function test_a_seat_sold_at_the_box_office_reads_taken_and_never_names_anyone(): void
    {
        [, $deal, $account] = $this->client('Ana');
        [$space, $layout] = $this->venue();
        $event = $this->book($space, $deal, '2027-06-12', $layout, sellsSeats: true);
        $plan = $event->plan;

        $buyer = $this->contact('Zé Comprador', null);
        app(SellSeatsUseCase::class)->setPrices($plan, [['section' => '', 'price' => 10]]);
        app(SellSeatsUseCase::class)->sell($plan, $buyer, ['t2.s1', 't2.s2'], 'paid', null, null);

        // The box office writes the holder's name on one of them.
        [$holder] = app(SeatGuestsUseCase::class)->add($plan, [['name' => 'Holder Name']]);
        app(SeatGuestsUseCase::class)->seat($plan, 't2.s2', $holder);

        $response = $this->portal('GET', "/events/{$event->id}", $account)->assertOk();
        $this->assertEquals(['taken' => true], $response->json('seats')['t2.s1']);
        $this->assertEquals(['taken' => true], $response->json('seats')['t2.s2']);
        $this->assertStringNotContainsString('Comprador', $response->getContent());
        $this->assertStringNotContainsString('Holder Name', $response->getContent());
        $this->assertSame([], $response->json('guests'));

        // Not the client's to give, nor to empty, nor to edit.
        [$guest] = $this->portal('POST', "/events/{$event->id}/guests", $account, ['guests' => [['name' => 'Rui']]])->json();
        $this->portal('PUT', "/events/{$event->id}/seats/t2.s1", $account, ['guest_id' => $guest['id']])->assertStatus(409)->assertJsonPath('code', 'seat_taken');
        $this->portal('PUT', "/events/{$event->id}/seats/t2.s2", $account, ['guest_id' => null])->assertStatus(409)->assertJsonPath('code', 'seat_taken');
        $this->portal('PATCH', "/guests/{$holder->id}", $account, ['name' => 'X'])->assertNotFound();
    }

    public function test_the_furniture_is_rearranged_only_on_an_adaptable_space(): void
    {
        [, $deal, $account] = $this->client('Ana');
        [$fixed, $fixedLayout] = $this->venue(adaptable: false);
        $event = $this->book($fixed, $deal, '2027-06-12', $fixedLayout);

        $detail = $this->portal('GET', "/events/{$event->id}", $account)->assertOk()
            ->assertJsonPath('can', ['guests' => true, 'seat' => true, 'rearrange' => false])
            ->json();
        $this->assertSame(['version', 'document'], array_keys($detail['structure']));
        $this->assertSame(['version', 'structure_version', 'document', 'summary', 'extras_total', 'currency', 'sells_seats'], array_keys($detail['plan']));

        $this->portal('PUT', "/events/{$event->id}/plan", $account, ['base_version' => $detail['plan']['version'], 'document' => $detail['plan']['document']])
            ->assertForbidden()->assertJsonPath('code', 'not_adaptable');

        // The admin marks the space adaptable.
        $this->manager();
        $this->patchJson("/api/admin/resources/{$fixed->id}", ['customer_can_rearrange' => true])->assertOk()
            ->assertJsonPath('data.customer_can_rearrange', true);

        $this->portal('GET', "/events/{$event->id}", $account)->assertJsonPath('can.rearrange', true);

        // The client moves table 2 and adds a third one.
        $document = $detail['plan']['document'];
        $document['elements'][1]['x'] = 1200;
        $document['elements'][] = $this->table('t3', 1500, 900, seats: 4);

        $saved = $this->portal('PUT', "/events/{$event->id}/plan", $account, ['base_version' => $detail['plan']['version'], 'document' => $document])
            ->assertOk()->json();
        $this->assertSame($detail['plan']['version'] + 1, $saved['plan']['version']);
        $this->assertSame(1200, (int) $saved['plan']['document']['elements'][1]['x']);
        $this->assertSame(12, $saved['capacity_seated']);

        // Saving over an older version: the panel's 409.
        $this->portal('PUT', "/events/{$event->id}/plan", $account, ['base_version' => $detail['plan']['version'], 'document' => $document])
            ->assertStatus(409)->assertJsonPath('code', 'version_conflict');

        // A guest on a table about to go: the panel's 409 first, then the save.
        $guest = $this->portal('POST', "/events/{$event->id}/guests", $account, ['guests' => [['name' => 'Rui']]])->json('0.id');
        $this->portal('PUT', "/events/{$event->id}/seats/t3.s1", $account, ['guest_id' => $guest])->assertOk();
        $withoutT3 = $saved['plan']['document'];
        array_pop($withoutT3['elements']);
        $this->portal('PUT', "/events/{$event->id}/plan", $account, ['base_version' => $saved['plan']['version'], 'document' => $withoutT3])
            ->assertStatus(409)->assertJsonPath('code', 'unseat_required');
        $this->portal('PUT', "/events/{$event->id}/plan", $account, ['base_version' => $saved['plan']['version'], 'document' => $withoutT3, 'unseat_confirmed' => true])
            ->assertOk()->assertJsonPath('seated_count', 0);
    }

    public function test_a_sold_seat_cannot_be_drawn_away_and_the_coordinators_annotations_stay(): void
    {
        [, $deal, $account] = $this->client('Ana');
        [$space, $layout] = $this->venue(adaptable: true);
        $event = $this->book($space, $deal, '2027-06-12', $layout, sellsSeats: true);
        $plan = $event->plan;

        // The coordinator adds a note on the plan.
        $current = $this->portal('GET', "/events/{$event->id}", $account)->json('plan');
        $note = ['id' => 'n1', 'kind' => 'text', 'layer' => 'annotation', 'x' => 300, 'y' => 300, 'w' => 200, 'h' => 40, 'rotation' => 0, 'text' => 'Stage here', 'font_size' => 30];
        app(SavePlanDocumentUseCase::class)->saveEvent($plan, $current['version'], [...$current['document'], 'elements' => [...$current['document']['elements'], $note]], null, false, null);

        $current = $this->portal('GET', "/events/{$event->id}", $account)->json('plan');

        // The client sends the plan without the note, and with a note of their own: the coordinator's stays, theirs does not.
        $mine = ['id' => 'n2', 'kind' => 'text', 'layer' => 'annotation', 'x' => 600, 'y' => 300, 'w' => 200, 'h' => 40, 'rotation' => 0, 'text' => 'Mine', 'font_size' => 30];
        $furniture = array_values(array_filter($current['document']['elements'], fn ($e) => $e['layer'] === 'furniture'));
        $saved = $this->portal('PUT', "/events/{$event->id}/plan", $account, ['base_version' => $current['version'], 'document' => [...$current['document'], 'elements' => [...$furniture, $mine]]])
            ->assertOk()->json('plan');
        $annotations = array_values(array_filter($saved['document']['elements'], fn ($e) => $e['layer'] === 'annotation'));
        $this->assertSame(['Stage here'], array_column($annotations, 'text'));

        // A sold seat cannot be drawn away.
        $buyer = $this->contact('Buyer', null);
        app(SellSeatsUseCase::class)->setPrices($plan, [['section' => '', 'price' => 10]]);
        app(SellSeatsUseCase::class)->sell($plan->refresh(), $buyer, ['t2.s1'], 'pending', null, null);
        $withoutT2 = array_values(array_filter($saved['document']['elements'], fn ($e) => $e['id'] !== 't2'));
        $this->portal('PUT', "/events/{$event->id}/plan", $account, ['base_version' => $saved['version'], 'document' => [...$saved['document'], 'elements' => $withoutT2]])
            ->assertStatus(409)->assertJsonPath('code', 'sold_seat');
    }

    public function test_the_palette_is_the_active_furniture_catalogue_in_the_readers_language(): void
    {
        [, , $account] = $this->client('Ana', 'fr');
        PlanElementType::query()->where('key', 'chair')->update(['is_active' => false]);

        $types = $this->portal('GET', '/element-types', $account)->assertOk()->json();

        $keys = array_column($types, 'key');
        $this->assertNotContains('chair', $keys);
        $this->assertNotContains('wall', $keys, 'structure is never the client\'s');
        $this->assertSame(
            PlanElementType::query()->where('is_active', true)->where('layer', 'furniture')->count(),
            count($types),
        );
        $this->assertSame(['key', 'label', 'category', 'kind', 'default_w', 'default_h', 'seat_rule', 'style', 'icon', 'defaults'], array_keys($types[0]));

        $round = collect($types)->firstWhere('key', 'round_table_10');
        $this->assertSame(PlanElementType::query()->where('key', 'round_table_10')->first()->label('fr'), $round['label']);
    }

    public function test_the_portal_user_is_not_an_admin_anywhere(): void
    {
        [$contact, , $account] = $this->client('Ana');
        $this->portal('GET', '/me', $account)->assertOk();

        $user = User::findOrFail($contact->user_id);
        $this->assertNull(Admin::query()->where('email', $user->email)->first());

        // The portal token opens nothing in the admin API.
        $this->getJson('/api/admin/contacts', ['Authorization' => 'Bearer '.$this->portalToken($account)])->assertUnauthorized();
    }
}
