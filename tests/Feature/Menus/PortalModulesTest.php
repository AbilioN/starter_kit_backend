<?php

namespace Tests\Feature\Menus;

use App\Models\Pipeline;
use Laravel\Sanctum\Sanctum;

/**
 * Which functions a client gets for an event (root docs/30 §3): the
 * pipeline's default, the event's override, and 403 `module_off` on what is
 * off.
 */
class PortalModulesTest extends MenusTestCase
{
    public function test_a_pipeline_without_a_setting_gives_what_docs_29_built(): void
    {
        [, $deal, $account] = $this->client('Ana');
        [$space, $layout] = $this->venue(adaptable: true);
        $event = $this->book($space, $deal, '2027-06-12', $layout);

        $detail = $this->portal('GET', "/events/{$event->id}", $account)->assertOk()->json();

        $this->assertSame([
            ['type' => 'plan', 'editable' => true],
            ['type' => 'guests', 'editable' => true],
            ['type' => 'seating', 'editable' => true],
        ], $detail['modules']);
        $this->assertSame(['guests' => true, 'seat' => true, 'rearrange' => true], $detail['can']);
        $this->portal('GET', "/events/{$event->id}/menu", $account)->assertForbidden()->assertJsonPath('code', 'module_off');
    }

    public function test_the_pipeline_switches_the_menu_on_with_its_deadline(): void
    {
        [, $deal, $account] = $this->client('Ana');
        [$space, $layout] = $this->venue();
        $event = $this->book($space, $deal, '2027-06-12', $layout);

        $this->staff();
        $this->patchJson("/api/admin/pipelines/{$deal->pipeline_id}", ['portal_modules' => ['menu' => true, 'menu_close_days' => 20]])
            ->assertOk()
            ->assertJsonPath('data.portal_modules', ['guests' => true, 'seating' => true, 'menu' => true, 'payments' => false, 'menu_close_days' => 20]);

        $modules = $this->portal('GET', "/events/{$event->id}", $account)->json('modules');
        $this->assertSame(['plan', 'guests', 'seating', 'menu'], array_column($modules, 'type'));
        $this->assertSame(['type' => 'menu', 'editable' => true, 'state' => 'draft'], array_intersect_key($modules[3], array_flip(['type', 'editable', 'state'])));
        $this->assertSame($event->starts_at->copy()->subDays(20)->toIso8601String(), $modules[3]['closes_at']);

        // Every pipeline the panel lists reads with every key filled in.
        $pipelines = $this->getJson('/api/admin/pipelines')->assertOk()->json('data.pipelines');
        $this->assertSame(['guests', 'seating', 'menu', 'payments', 'menu_close_days'], array_keys($pipelines[0]['portal_modules']));

        // null goes back to the defaults.
        $this->patchJson("/api/admin/pipelines/{$deal->pipeline_id}", ['portal_modules' => null])->assertOk()
            ->assertJsonPath('data.portal_modules.menu', false);
        $this->assertNull(Pipeline::find($deal->pipeline_id)->portal_modules);

        // pipeline-manage is required.
        Sanctum::actingAs($this->salesperson());
        $this->patchJson("/api/admin/pipelines/{$deal->pipeline_id}", ['portal_modules' => ['menu' => true]])->assertForbidden();
        $this->patchJson("/api/admin/pipelines/{$deal->pipeline_id}", ['portal_modules' => ['menu_close_days' => -1]])->assertForbidden();
    }

    public function test_the_event_overrides_its_pipeline_key_by_key_and_null_goes_back(): void
    {
        [, $deal, $account] = $this->client('Ana');
        $this->menuOn($deal);
        [$space, $layout] = $this->venue();
        $event = $this->book($space, $deal, '2027-06-12', $layout);
        $this->portal('POST', "/events/{$event->id}/guests", $account, ['guests' => [['name' => 'Rui']]])->assertCreated();
        $rui = $this->portal('GET', "/events/{$event->id}", $account)->json('guests.0.id');
        $this->portal('PUT', "/events/{$event->id}/seats/t1.s1", $account, ['guest_id' => $rui])->assertOk();

        $this->staff();
        $detail = $this->patchJson("/api/admin/events/{$event->id}/portal-modules", ['guests' => false])->assertOk()->json('data.portal_modules');
        $this->assertEquals(['guests' => false], (array) $detail['override']);
        $this->assertTrue($detail['pipeline']['menu']);
        $this->assertSame(['guests' => false, 'seating' => false, 'menu' => true, 'payments' => false, 'menu_close_days' => 30], $detail['effective']);

        // Off: not in the tabs, not in the detail, and every endpoint says so.
        $client = $this->portal('GET', "/events/{$event->id}", $account)->assertOk()->json();
        $this->assertSame(['plan', 'menu'], array_column($client['modules'], 'type'));
        $this->assertSame(['guests' => false, 'seat' => false, 'rearrange' => false], $client['can']);
        $this->assertSame([], $client['guests']);
        $this->assertEquals([], (array) $client['seats']);
        $this->assertStringNotContainsString('Rui', json_encode($client));

        $this->portal('POST', "/events/{$event->id}/guests", $account, ['guests' => [['name' => 'X']]])->assertForbidden()->assertJsonPath('code', 'module_off');
        $this->portal('PATCH', "/guests/{$rui}", $account, ['name' => 'X'])->assertForbidden()->assertJsonPath('code', 'module_off');
        $this->portal('DELETE', "/guests/{$rui}", $account)->assertForbidden()->assertJsonPath('code', 'module_off');
        $this->portal('PUT', "/events/{$event->id}/seats/t1.s2", $account, ['guest_id' => $rui])->assertForbidden()->assertJsonPath('code', 'module_off');

        // Seating alone off: the list is kept, the seats are not shown.
        $this->patchJson("/api/admin/events/{$event->id}/portal-modules", ['seating' => false])->assertOk();
        $client = $this->portal('GET', "/events/{$event->id}", $account)->json();
        $this->assertSame(['plan', 'guests', 'menu'], array_column($client['modules'], 'type'));
        $this->assertSame('Rui', $client['guests'][0]['name']);
        $this->assertNull($client['guests'][0]['seat_id']);
        $this->assertEquals([], (array) $client['seats']);
        $this->portal('PATCH', "/guests/{$rui}", $account, ['name' => 'Rui Costa'])->assertOk();
        $this->portal('PUT', "/events/{$event->id}/seats/t1.s2", $account, ['guest_id' => $rui])->assertForbidden()->assertJsonPath('code', 'module_off');

        // The menu off on the event, though on in the pipeline.
        $this->patchJson("/api/admin/events/{$event->id}/portal-modules", ['menu' => false])->assertOk();
        foreach ([['GET', '/menu'], ['PUT', '/menu'], ['POST', '/menu/submit'], ['PUT', "/guests/{$rui}/dishes"]] as [$method, $path]) {
            $this->portal($method, "/events/{$event->id}{$path}", $account, ['base_version' => 0])->assertForbidden()->assertJsonPath('code', 'module_off');
        }

        // null (or {}) goes back to the pipeline's.
        $this->call('PATCH', "/api/admin/events/{$event->id}/portal-modules", [], [], [], $this->transformHeadersToServerVars(['Accept' => 'application/json', 'Content-Type' => 'application/json']), 'null')
            ->assertOk()
            ->assertJsonPath('data.portal_modules.override', null);
        $this->assertSame(['plan', 'guests', 'seating', 'menu'], array_column($this->portal('GET', "/events/{$event->id}", $account)->json('modules'), 'type'));
        $this->patchJson("/api/admin/events/{$event->id}/portal-modules", [])->assertOk()->assertJsonPath('data.portal_modules.override', null);
    }

    public function test_only_who_may_edit_the_event_overrides_it(): void
    {
        $rep = $this->salesperson();
        $colleague = $this->salesperson('colleagues');
        $contact = $this->contact('Ana', $rep);
        $deal = $this->deal('Wedding', $contact, $rep);
        [$space, $layout] = $this->venue();
        $event = $this->book($space, $deal, '2027-06-12', $layout);

        Sanctum::actingAs($colleague);
        $this->patchJson("/api/admin/events/{$event->id}/portal-modules", ['menu' => true])->assertForbidden();

        Sanctum::actingAs($this->adminWith(['deal-read'], 'readers'));
        $this->patchJson("/api/admin/events/{$event->id}/portal-modules", ['menu' => true])->assertForbidden();

        Sanctum::actingAs($rep);
        $this->patchJson("/api/admin/events/{$event->id}/portal-modules", ['menu' => 'yes please'])->assertStatus(422);
        $this->patchJson("/api/admin/events/{$event->id}/portal-modules", ['menu' => true, 'menu_close_days' => 10])->assertOk()
            ->assertJsonPath('data.portal_modules.effective.menu', true)
            ->assertJsonPath('data.portal_modules.effective.menu_close_days', 10);

        $this->getJson("/api/admin/events/{$event->id}")->assertOk()->assertJsonPath('data.portal_modules.effective.menu', true);
    }
}
