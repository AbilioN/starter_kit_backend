<?php

namespace Tests\Feature\Crm;

use App\Models\Activity;
use Laravel\Sanctum\Sanctum;

/**
 * The timeline: read by whoever reads the contact (or the deal), changed only
 * by whoever wrote the entry, and a customer's message never changed at all.
 */
class ActivitiesTest extends CrmTestCase
{
    public function test_a_call_is_logged_on_a_contact_and_listed_newest_first(): void
    {
        $rep = $this->salesperson();
        $contact = $this->contact('Rita', $rep);
        Sanctum::actingAs($rep);

        $this->postJson('/api/admin/activities', [
            'contact_id' => $contact->id,
            'kind' => 'call',
            'direction' => 'out',
            'occurred_at' => '2026-12-01 10:00:00',
            'duration_seconds' => 420,
            'outcome' => 'Wants a visit in January',
        ])->assertCreated()->assertJsonPath('data.can_edit', true)->assertJsonPath('data.admin_id', (string) $rep->id);

        $this->postJson('/api/admin/activities', [
            'contact_id' => $contact->id,
            'kind' => 'note',
            'body' => 'Prefers e-mail.',
        ])->assertCreated();

        $list = $this->getJson("/api/admin/activities?contact_id={$contact->id}")->assertOk();
        $list->assertJsonCount(2, 'data')->assertJsonPath('data.0.kind', 'note')->assertJsonPath('data.1.kind', 'call');

        // The contact list shows when it was last touched.
        $this->getJson('/api/admin/contacts')->assertOk()->assertJsonPath('data.0.last_activity_at', fn ($v) => $v !== null);

        // A message is not something a person logs from the panel.
        $this->postJson('/api/admin/activities', ['contact_id' => $contact->id, 'kind' => 'message'])
            ->assertStatus(422)->assertJsonValidationErrors('kind');
    }

    public function test_an_entry_on_a_deal_lands_on_its_contacts_timeline_and_its_owner_reads_it(): void
    {
        $rep = $this->salesperson();
        $colleague = $this->salesperson();

        // The colleague's contact, my deal with them.
        $contact = $this->contact('Shared', $colleague);
        $deal = $this->deal('Mine', $contact, $rep);

        Sanctum::actingAs($rep);

        $this->postJson('/api/admin/activities', ['deal_id' => $deal->id, 'kind' => 'meeting', 'subject' => 'Tasting'])
            ->assertCreated()->assertJsonPath('data.contact_id', (string) $contact->id);

        // Through the deal: readable. Through the contact: not mine.
        $this->getJson("/api/admin/activities?deal_id={$deal->id}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.deal_title', 'Mine');
        $this->getJson("/api/admin/activities?contact_id={$contact->id}")->assertForbidden();

        // The colleague reads it on their contact's timeline.
        Sanctum::actingAs($colleague);
        $this->getJson("/api/admin/activities?contact_id={$contact->id}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.can_edit', false);
    }

    public function test_only_the_author_changes_an_entry_and_nobody_changes_a_message(): void
    {
        $rep = $this->salesperson();
        $teammate = $this->adminWith(['contact-read', 'contact-update', 'contact-read-all'], 'lead');
        $contact = $this->contact('C', $rep);

        Sanctum::actingAs($rep);
        $id = $this->postJson('/api/admin/activities', ['contact_id' => $contact->id, 'kind' => 'note', 'body' => 'v1'])->json('data.id');

        Sanctum::actingAs($teammate);
        $this->patchJson("/api/admin/activities/{$id}", ['body' => 'rewritten'])->assertForbidden()
            ->assertJsonPath('message', 'Only the person who logged this entry can change or delete it.');
        $this->deleteJson("/api/admin/activities/{$id}")->assertForbidden();

        Sanctum::actingAs($rep);
        $this->patchJson("/api/admin/activities/{$id}", ['body' => 'v2'])->assertOk()->assertJsonPath('data.body', 'v2');

        $message = Activity::create([
            'contact_id' => $contact->id,
            'kind' => 'message',
            'direction' => 'in',
            'occurred_at' => now(),
            'body' => 'Is the 12th of June free?',
            'via' => 'platform',
        ]);

        $this->patchJson("/api/admin/activities/{$message->id}", ['body' => 'edited'])->assertStatus(409);
        $this->deleteJson("/api/admin/activities/{$message->id}")->assertStatus(409);

        $this->deleteJson("/api/admin/activities/{$id}")->assertOk();
        $this->assertSame(1, Activity::count());
    }

    public function test_logging_needs_update_on_what_it_is_logged_on(): void
    {
        $reader = $this->adminWith(['contact-read', 'deal-read'], 'reader');
        $contact = $this->contact('C', $reader);
        $deal = $this->deal('D', $contact, $reader);

        Sanctum::actingAs($reader);

        $this->postJson('/api/admin/activities', ['contact_id' => $contact->id, 'kind' => 'note'])->assertForbidden();
        $this->postJson('/api/admin/activities', ['deal_id' => $deal->id, 'kind' => 'note'])->assertForbidden();
        $this->getJson("/api/admin/activities?contact_id={$contact->id}")->assertOk();
        $this->getJson('/api/admin/activities')->assertStatus(422);
    }
}
