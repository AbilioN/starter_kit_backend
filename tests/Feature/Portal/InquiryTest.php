<?php

namespace Tests\Feature\Portal;

use App\Models\Activity;
use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use Illuminate\Support\Facades\DB;

/**
 * An inquiry from the platform's directory (root docs/29 §5.2): a contact
 * found or created, a deal at the entry stage, the message on it, the owner
 * told — and never twice for one Idempotency-Key.
 */
class InquiryTest extends PortalTestCase
{
    public function test_an_inquiry_makes_a_contact_a_deal_and_a_message_and_tells_the_owner(): void
    {
        $owner = Admin::factory()->create(['is_tenant_owner' => true, 'is_active' => true]);

        $answer = $this->inquire('acc_ana', ['phone' => '+351 912 345 678', 'locale' => 'pt'])
            ->assertCreated()
            ->assertJsonStructure(['contact_ref', 'deal_ref'])
            ->json();

        $contact = Contact::findOrFail($answer['contact_ref']);
        $this->assertSame(['platform', 'acc_ana', 'ana@example.com', '+351912345678', 'pt'], [$contact->source, $contact->platform_account_id, $contact->email, $contact->phone, $contact->locale]);
        $this->assertNotNull($contact->consent_given_at);
        $this->assertSame('platform', $contact->consent_source);
        $this->assertNull($contact->assigned_admin_id);

        $deal = Deal::findOrFail($answer['deal_ref']);
        $this->assertSame((string) $contact->id, (string) $deal->contact_id);
        $this->assertSame((string) $this->defaultPipeline()->entryStage()->id, (string) $deal->stage_id);
        $this->assertNull($deal->assigned_admin_id);
        $this->assertSame('platform', $deal->source);

        $message = Activity::query()->where('deal_id', $deal->id)->sole();
        $this->assertSame(['message', 'in', 'platform', 'Do you have 12 June free?'], [$message->kind, $message->direction, $message->via, $message->body]);
        $this->assertNull($message->admin_id);

        $notification = json_decode(DB::table('notifications')->where('notifiable_id', $owner->id)->sole()->data, true);
        $this->assertSame('New inquiry from Ana Lima', $notification['title']);
        $this->assertSame('/contacts/'.$contact->id, $notification['action_url']);
    }

    public function test_a_repeated_key_returns_the_first_answer_and_opens_nothing_new(): void
    {
        $first = $this->inquire('acc_ana', key: 'key-1')->assertCreated()->json();
        $again = $this->inquire('acc_ana', ['message' => 'Hello?'], key: 'key-1')->assertCreated()->json();

        $this->assertSame($first, $again);
        $this->assertSame(1, Deal::count());
        $this->assertSame(1, Activity::count());

        // A new key is a new inquiry: the same person, a second deal.
        $second = $this->inquire('acc_ana', ['message' => 'Also 19 June?'], key: 'key-2')->assertCreated()->json();
        $this->assertSame($first['contact_ref'], $second['contact_ref']);
        $this->assertNotSame($first['deal_ref'], $second['deal_ref']);
        $this->assertSame(1, Contact::count());

        // Another person's client may pick the same key: it is theirs, not a replay.
        $other = $this->inquire('acc_bia', ['email' => 'bia@example.com'], key: 'key-1')->assertCreated()->json();
        $this->assertNotSame($first['contact_ref'], $other['contact_ref']);

        // After 24 hours the key is forgotten.
        $this->travel(25)->hours();
        $this->artisan('platform:deliver-outbox', ['--tenant' => 'crm'])->assertSuccessful();
        $this->assertSame(0, DB::table('platform_idempotency')->count());
    }

    public function test_an_existing_contact_with_the_same_email_and_no_account_is_never_merged(): void
    {
        $rep = $this->salesperson();
        $known = $this->contact('Ana (family address)', $rep, ['email' => 'ana@example.com']);

        $answer = $this->inquire('acc_ana')->assertCreated()->json();

        $this->assertNotSame((string) $known->id, $answer['contact_ref']);
        $this->assertNull($known->refresh()->platform_account_id);
        $this->assertSame(2, Contact::query()->where('email', 'ana@example.com')->count());
    }

    public function test_the_account_already_on_a_contact_finds_that_contact_and_fills_only_its_gaps(): void
    {
        $rep = $this->salesperson();
        $known = $this->contact('Ana Lima-Costa', $rep, ['phone' => '+351 900 000 000']);
        $known->platform_account_id = 'acc_ana';
        $known->save();
        $known->delete();

        $answer = $this->inquire('acc_ana', ['phone' => '+351 912 345 678', 'name' => 'Ana'])->assertCreated()->json();

        $this->assertSame((string) $known->id, $answer['contact_ref']);
        $known = Contact::findOrFail($known->id);
        $this->assertFalse($known->trashed(), 'the same account brings the same contact back');
        $this->assertSame('Ana Lima-Costa', $known->name);
        $this->assertSame('+351900000000', $known->phone);
        $this->assertSame('ana@example.com', $known->email);
    }

    public function test_a_regional_locale_is_kept_as_its_language_and_an_unknown_one_is_dropped(): void
    {
        $regional = $this->inquire('acc_ana', ['locale' => 'pt-PT'])->assertCreated()->json('contact_ref');
        $this->assertSame('pt', Contact::findOrFail($regional)->locale);

        $unknown = $this->inquire('acc_bia', ['email' => 'bia@example.com', 'locale' => 'de-DE'])->assertCreated()->json('contact_ref');
        $this->assertNull(Contact::findOrFail($unknown)->locale);
    }

    public function test_an_inquiry_needs_a_person_and_a_key_and_a_valid_body(): void
    {
        $this->platformCall('POST', '/api/platform/v1/inquiries', ['name' => 'A', 'email' => 'a@example.com', 'message' => 'Hi'], [], ['Idempotency-Key' => 'k'])
            ->assertStatus(401)->assertJsonPath('code', 'subject_required');

        $this->platformCall('POST', '/api/platform/v1/inquiries', ['name' => 'A', 'email' => 'a@example.com', 'message' => 'Hi'], ['sub' => 'acc_a'])
            ->assertStatus(422)->assertJsonPath('code', 'idempotency_key_required');

        $this->inquire('acc_a', ['message' => str_repeat('x', 2001)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['message', 'code', 'errors' => ['message']]);

        $this->assertSame(0, Contact::count());
    }
}
