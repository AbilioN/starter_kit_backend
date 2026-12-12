<?php

namespace Tests\Feature\Menus;

use App\Application\UseCases\Events\ChangeBookingStateUseCase;
use App\Models\EventMenu;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * An event's menu (root docs/30 §4.2–§4.4, §4.6, §4.7): the client chooses
 * and submits, staff approve or reopen; the deadline and the approval lock
 * the client, never staff; a stale version is a 409.
 */
class EventMenuTest extends MenusTestCase
{
    public function test_the_client_reads_the_offer_and_reading_writes_nothing(): void
    {
        [$classic, $kids] = $this->catalogue();
        $this->createMenu(['name' => 'Old menu', 'is_active' => false, 'groups' => []]);
        [, , $account, $event] = $this->clientEvent();

        $view = $this->portal('GET', "/events/{$event->id}/menu", $account)->assertOk()->json();

        $this->assertSame(['state', 'version', 'editable', 'closes_at', 'locked', 'submitted_at', 'approved_at', 'currency', 'menus', 'selection', 'guests', 'summary'], array_keys($view));
        $this->assertSame(['draft', 0, true, false, 'EUR'], [$view['state'], $view['version'], $view['editable'], $view['locked'], $view['currency']]);
        $this->assertSame('2027-05-13T00:00:00+00:00', $view['closes_at']);
        $this->assertSame(['Classic', 'Little ones'], array_column($view['menus'], 'name'));
        $this->assertSame(['menu_id' => null, 'child_menu_id' => null, 'options' => []], $view['selection']);
        $this->assertSame(['adults' => 0, 'children' => 0, 'plates' => [], 'estimated_total' => null], $view['summary']);
        $this->assertArrayNotHasKey('settings', $view);
        $this->assertSame(0, EventMenu::count());
    }

    public function test_an_invalid_selection_is_never_saved(): void
    {
        [$classic, $kids] = $this->catalogue();
        [, , $account, $event] = $this->clientEvent();
        $mains = $this->groupId($classic, 'Main course');
        $starters = $this->groupId($classic, 'Starters');

        $save = fn (array $body) => $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 0, ...$body]);

        // A dish from another course.
        $save(['menu_id' => $classic['id'], 'options' => [$mains => [$this->optionId($classic, 'Starters', 'Prawns')]]])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors("options.{$mains}");
        // More than max_choices.
        $save(['menu_id' => $classic['id'], 'options' => [$starters => array_column(collect($classic['groups'])->firstWhere('name', 'Starters')['options'], 'id')]])
            ->assertStatus(422)->assertJsonValidationErrors("options.{$starters}");
        // A course of a menu not chosen.
        $save(['menu_id' => $classic['id'], 'options' => [$this->groupId($kids, 'Main course') => [$this->optionId($kids, 'Main course', 'Chicken nuggets')]]])
            ->assertStatus(422)->assertJsonValidationErrors('options.'.$this->groupId($kids, 'Main course'));
        // The children's menu as the adult one, and the other way round.
        $save(['menu_id' => $kids['id']])->assertStatus(422)->assertJsonValidationErrors('menu_id');
        $save(['menu_id' => $classic['id'], 'child_menu_id' => $classic['id']])->assertStatus(422)->assertJsonValidationErrors('child_menu_id');
        // A menu that does not exist, or is not offered to this event.
        $save(['menu_id' => (string) Str::uuid()])->assertStatus(422)->assertJsonValidationErrors('menu_id');

        $this->staff();
        $this->patchJson("/api/admin/events/{$event->id}/menu/settings", ['offered_menu_ids' => [$kids['id']]])->assertOk()
            ->assertJsonPath('data.settings.offered_menu_ids', [$kids['id']]);
        $save(['base_version' => 1, 'menu_id' => $classic['id']])->assertStatus(422)->assertJsonValidationErrors('menu_id');

        $this->assertSame(0, DB::table('event_menu_choices')->count());
        $this->assertNull(EventMenu::sole()->menu_id);
    }

    public function test_draft_submit_approve_reopen_and_the_versions(): void
    {
        [$classic, $kids] = $this->catalogue();
        [$contact, $deal, $account, $event] = $this->clientEvent();
        $owner = $this->salesperson();
        $owner->update(['locale' => 'pt']);
        $deal->update(['assigned_admin_id' => $owner->id]);
        $mains = $this->groupId($classic, 'Main course');

        // An incomplete draft saves; it does not submit.
        $draft = $this->portal('PUT', "/events/{$event->id}/menu", $account, [
            'base_version' => 0, 'menu_id' => $classic['id'],
            'options' => [$mains => [$this->optionId($classic, 'Main course', 'Veal')]],
        ])->assertOk()->json();
        $this->assertSame(['draft', 1], [$draft['state'], $draft['version']]);

        $this->portal('POST', "/events/{$event->id}/menu/submit", $account, ['base_version' => 1])
            ->assertStatus(422)
            ->assertJsonPath('code', 'menu_incomplete')
            ->assertJsonValidationErrors(['options.'.$this->groupId($classic, 'Starters'), 'options.'.$this->groupId($classic, 'Dessert')]);

        // A stale version is a 409 with the current one.
        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 0] + $this->fullSelection($classic))
            ->assertStatus(409)->assertJsonPath('code', 'version_conflict')->assertJsonPath('data.version', 1);

        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 1] + $this->fullSelection($classic, $kids))->assertOk()
            ->assertJsonPath('version', 2);
        $submitted = $this->portal('POST', "/events/{$event->id}/menu/submit", $account, ['base_version' => 2])->assertOk()->json();
        $this->assertSame(['submitted', 3, true], [$submitted['state'], $submitted['version'], $submitted['editable']]);
        $this->assertNotNull($submitted['submitted_at']);

        // The deal's owner is told, in their language.
        $notification = json_decode(DB::table('notifications')->where('notifiable_id', $owner->id)->sole()->data, true);
        $this->assertSame('Menu enviado para aprovação: Wedding Ana Lima', $notification['title']);
        $this->assertSame('/events/'.$event->id, $notification['action_url']);
        $this->assertStringContainsString('Ana Lima', $notification['message']);

        // Changing a submitted menu takes it back to draft: send it again.
        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 3] + $this->fullSelection($classic, $kids))->assertOk()
            ->assertJsonPath('state', 'draft')
            ->assertJsonPath('submitted_at', null);
        $this->portal('POST', "/events/{$event->id}/menu/submit", $account, ['base_version' => 4])->assertOk();

        // Staff approve: the client is locked out, staff are not.
        $staff = $this->staff();
        $approved = $this->postJson("/api/admin/events/{$event->id}/menu/approve", ['base_version' => 5])->assertOk()->json('data');
        $this->assertSame(['approved', 6, true, true], [$approved['state'], $approved['version'], $approved['locked'], $approved['editable']]);
        $this->assertSame((string) $staff->id, (string) EventMenu::sole()->approved_by_admin_id);

        $client = $this->portal('GET', "/events/{$event->id}/menu", $account)->json();
        $this->assertSame([true, false], [$client['locked'], $client['editable']]);
        $this->assertSame(['type' => 'menu', 'editable' => false, 'state' => 'approved'], array_intersect_key(
            collect($this->portal('GET', "/events/{$event->id}", $account)->json('modules'))->firstWhere('type', 'menu'),
            array_flip(['type', 'editable', 'state']),
        ));
        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 6] + $this->fullSelection($classic))
            ->assertStatus(409)->assertJsonPath('code', 'menu_locked');
        $this->portal('POST', "/events/{$event->id}/menu/submit", $account, ['base_version' => 6])->assertStatus(409)->assertJsonPath('code', 'menu_locked');

        $this->putJson("/api/admin/events/{$event->id}/menu", ['base_version' => 6] + $this->fullSelection($classic))->assertOk()
            ->assertJsonPath('data.state', 'approved')
            ->assertJsonPath('data.selection.child_menu_id', null);

        // Reopen: a draft again, the client's to change.
        $this->postJson("/api/admin/events/{$event->id}/menu/reopen", ['base_version' => 7])->assertOk()
            ->assertJsonPath('data.state', 'draft')
            ->assertJsonPath('data.approved_at', null);
        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 8] + $this->fullSelection($classic, $kids))->assertOk();
    }

    public function test_staff_may_approve_a_draft_agreed_by_phone_but_only_a_complete_one(): void
    {
        [$classic] = $this->catalogue();
        [, , , $event] = $this->clientEvent();
        $this->staff();

        $this->putJson("/api/admin/events/{$event->id}/menu", ['base_version' => 0, 'menu_id' => $classic['id']])->assertOk();
        $this->postJson("/api/admin/events/{$event->id}/menu/approve", ['base_version' => 1])->assertStatus(422)->assertJsonPath('code', 'menu_incomplete');

        $this->putJson("/api/admin/events/{$event->id}/menu", ['base_version' => 1] + $this->fullSelection($classic))->assertOk();
        $this->postJson("/api/admin/events/{$event->id}/menu/approve", ['base_version' => 2])->assertOk()->assertJsonPath('data.state', 'approved');

        // A dish retired since the approval: the next approval asks for a new choice.
        $this->postJson("/api/admin/events/{$event->id}/menu/reopen", ['base_version' => 3])->assertOk();
        $body = $this->classic();
        $saved = $this->getJson('/api/admin/menus')->json('data.0');
        foreach ($body['groups'] as $g => &$group) {
            $group['id'] = $saved['groups'][$g]['id'];
            foreach ($group['options'] as $o => &$option) {
                $option['id'] = $saved['groups'][$g]['options'][$o]['id'];
            }
        }
        unset($group, $option);
        array_pop($body['groups'][0]['options']);
        array_shift($body['groups'][0]['options']);
        $this->putJson("/api/admin/menus/{$classic['id']}", $body)->assertOk();
        $this->postJson("/api/admin/events/{$event->id}/menu/approve", ['base_version' => 4])
            ->assertStatus(422)->assertJsonValidationErrors('options.'.$this->groupId($classic, 'Starters'));
    }

    public function test_the_deadline_locks_the_client_and_never_staff(): void
    {
        [$classic, $kids] = $this->catalogue();
        [, , $account, $event] = $this->clientEvent();
        $rui = $this->guest($event, 'Rui');

        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 0] + $this->fullSelection($classic))->assertOk();

        $this->travelTo($event->starts_at->copy()->subDays(30));
        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 1] + $this->fullSelection($classic))
            ->assertStatus(409)->assertJsonPath('code', 'menu_locked');
        $this->portal('PUT', "/events/{$event->id}/guests/{$rui->id}/dishes", $account, [$this->groupId($classic, 'Main course') => $this->optionId($classic, 'Main course', 'Veal')])
            ->assertStatus(409)->assertJsonPath('code', 'menu_locked');
        $this->assertTrue($this->portal('GET', "/events/{$event->id}/menu", $account)->json('locked'));

        $this->staff();
        $this->putJson("/api/admin/events/{$event->id}/menu", ['base_version' => 1] + $this->fullSelection($classic, $kids))->assertOk();
        $this->putJson("/api/admin/events/{$event->id}/guests/{$rui->id}/dishes", [$this->groupId($classic, 'Main course') => $this->optionId($classic, 'Main course', 'Veal')])->assertOk();

        // Staff move the deadline: the client may change it again.
        $this->patchJson("/api/admin/events/{$event->id}/menu/settings", ['closes_at' => '2027-06-01T00:00:00+00:00'])->assertOk()
            ->assertJsonPath('data.settings.closes_at', '2027-06-01T00:00:00+00:00')
            ->assertJsonPath('data.settings.closes_at_effective', '2027-06-01T00:00:00+00:00');
        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 3] + $this->fullSelection($classic))->assertOk();

        // null goes back to the pipeline's days.
        $this->patchJson("/api/admin/events/{$event->id}/menu/settings", ['closes_at' => null])->assertOk()
            ->assertJsonPath('data.settings.closes_at', null)
            ->assertJsonPath('data.closes_at', '2027-05-13T00:00:00+00:00');
    }

    public function test_a_chosen_menu_cannot_be_taken_out_of_the_offer(): void
    {
        [$classic, $kids] = $this->catalogue();
        [, , $account, $event] = $this->clientEvent();
        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 0, 'menu_id' => $classic['id']])->assertOk();

        $this->staff();
        $this->patchJson("/api/admin/events/{$event->id}/menu/settings", ['offered_menu_ids' => [$kids['id']]])
            ->assertStatus(422)->assertJsonValidationErrors('offered_menu_ids');
        $this->patchJson("/api/admin/events/{$event->id}/menu/settings", ['offered_menu_ids' => [(string) Str::uuid()]])
            ->assertStatus(422)->assertJsonValidationErrors('offered_menu_ids.0');

        $view = $this->patchJson("/api/admin/events/{$event->id}/menu/settings", ['offered_menu_ids' => [$classic['id']]])->assertOk()->json('data');
        $this->assertSame(['Classic'], array_column($view['menus'], 'name'));
        $this->assertSame(['Classic'], array_column($this->portal('GET', "/events/{$event->id}/menu", $account)->json('menus'), 'name'));

        // A retired chosen menu still reads.
        $this->deleteJson("/api/admin/menus/{$classic['id']}")->assertOk();
        $menus = $this->portal('GET', "/events/{$event->id}/menu", $account)->json('menus');
        $this->assertSame([['Classic', false]], array_map(fn ($m) => [$m['name'], $m['is_active']], $menus));
    }

    public function test_a_released_event_changes_nothing_for_anyone(): void
    {
        [$classic] = $this->catalogue();
        [, , $account, $event] = $this->clientEvent();
        app(ChangeBookingStateUseCase::class)->release($event, 'manual');

        $this->portal('PUT', "/events/{$event->id}/menu", $account, ['base_version' => 0] + $this->fullSelection($classic))
            ->assertStatus(409)->assertJsonPath('code', 'released');
        $this->portal('GET', "/events/{$event->id}/menu", $account)->assertOk()->assertJsonPath('editable', false);

        $this->staff();
        $this->putJson("/api/admin/events/{$event->id}/menu", ['base_version' => 0] + $this->fullSelection($classic))->assertStatus(409)->assertJsonPath('code', 'released');
        $this->postJson("/api/admin/events/{$event->id}/menu/approve", ['base_version' => 0])->assertStatus(409)->assertJsonPath('code', 'released');
        $this->patchJson("/api/admin/events/{$event->id}/menu/settings", ['closes_at' => null])->assertStatus(409)->assertJsonPath('code', 'released');
        $this->getJson("/api/admin/events/{$event->id}/menu")->assertOk()->assertJsonPath('data.editable', false);
    }

    public function test_another_clients_event_and_guests_are_not_there(): void
    {
        [$classic] = $this->catalogue();
        [, , $account, $event] = $this->clientEvent('Ana');
        [, , $other, $theirs] = $this->clientEvent('Bia', '2027-07-03');
        $theirGuest = $this->guest($theirs, 'Tiago');

        foreach ([['GET', '/menu'], ['PUT', '/menu'], ['POST', '/menu/submit']] as [$method, $path]) {
            $this->portal($method, "/events/{$theirs->id}{$path}", $account, ['base_version' => 0, 'menu_id' => null])->assertNotFound()->assertJsonPath('code', 'not_found');
        }

        $this->portal('PUT', "/events/{$event->id}/guests/{$theirGuest->id}/dishes", $account, [$this->groupId($classic, 'Main course') => null])->assertNotFound();
        $this->portal('PUT', "/events/{$theirs->id}/guests/{$theirGuest->id}/dishes", $account, [$this->groupId($classic, 'Main course') => null])->assertNotFound();
        $this->portal('GET', "/events/{$theirs->id}/menu", $other)->assertOk();
    }

    public function test_staff_need_the_events_rights(): void
    {
        [$classic] = $this->catalogue();
        $rep = $this->salesperson();
        $contact = $this->contact('Ana', $rep);
        $deal = $this->deal('Wedding', $contact, $rep);
        [$space, $layout] = $this->labelledVenue();
        $event = $this->book($space, $deal, '2027-06-12', $layout);

        Sanctum::actingAs($this->salesperson('colleagues'));
        $this->getJson("/api/admin/events/{$event->id}/menu")->assertForbidden();

        Sanctum::actingAs($this->adminWith(['deal-read', 'deal-read-all'], 'readers'));
        $this->getJson("/api/admin/events/{$event->id}/menu")->assertOk()->assertJsonPath('data.editable', false)
            ->assertJsonStructure(['data' => ['settings' => ['offered_menu_ids', 'closes_at', 'closes_at_effective']]]);
        $this->putJson("/api/admin/events/{$event->id}/menu", ['base_version' => 0, 'menu_id' => $classic['id']])->assertForbidden();
        $this->postJson("/api/admin/events/{$event->id}/menu/approve", ['base_version' => 0])->assertForbidden();
        $this->getJson("/api/admin/events/{$event->id}/menu/sheet")->assertForbidden();

        Sanctum::actingAs($rep);
        $this->putJson("/api/admin/events/{$event->id}/menu", ['base_version' => 0, 'menu_id' => $classic['id']])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.editable', true);
    }
}
