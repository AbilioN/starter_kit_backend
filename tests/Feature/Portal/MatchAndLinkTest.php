<?php

namespace Tests\Feature\Portal;

use App\Models\Contact;
use App\Models\PlatformOutboxEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

/**
 * The match, the invitation and ending access (root docs/29 §5.2, §5.4).
 */
class MatchAndLinkTest extends PortalTestCase
{
    public function test_entering_a_granting_stage_makes_a_linked_contact_a_client(): void
    {
        $rep = $this->salesperson();
        Sanctum::actingAs($rep);
        $contact = $this->contact('Ana Lima', $rep, ['email' => 'ana@example.com', 'locale' => 'fr']);
        $contact->platform_account_id = 'acc_ana';
        $contact->save();
        $deal = $this->deal('Wedding', $contact, $rep);

        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->grantingStage()->id])->assertOk();

        $user = $this->userOf($contact);
        $this->assertNotNull($user);
        $this->assertSame(['Ana Lima', 'ana@example.com', 'fr'], [$user->name, $user->email, $user->locale]);
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse(Hash::check('', $user->password));

        [$event] = $this->outbox('relationship.became_client');
        // assertEquals: MySQL's JSON column does not keep key order.
        $this->assertEquals(['platform_account_id' => 'acc_ana', 'contact_ref' => (string) $contact->id], $event->payload);

        // The panel reads it on the contact.
        $this->getJson("/api/admin/contacts/{$contact->id}")->assertOk()
            ->assertJsonPath('data.portal.status', 'client')
            ->assertJsonPath('data.portal.client', true)
            ->assertJsonPath('data.portal.linked', true)
            ->assertJsonPath('data.is_client', true);

        // Out of the stage and back: access stays, nothing is announced twice.
        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->stage('Proposal')->id])->assertOk();
        $this->assertSame((string) $user->id, (string) $contact->refresh()->user_id);
        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->grantingStage()->id])->assertOk();
        $this->assertCount(1, $this->outbox('relationship.became_client'));
        $this->assertSame(1, User::count());
    }

    public function test_a_contact_with_an_email_and_no_account_is_invited_once_and_one_without_either_gets_nothing(): void
    {
        $rep = $this->salesperson();
        Sanctum::actingAs($rep);

        $withEmail = $this->contact('Bia', $rep, ['email' => 'bia@example.com', 'locale' => 'es']);
        $deal = $this->deal('Gala', $withEmail, $rep);
        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->grantingStage()->id])->assertOk();

        [$invitation] = $this->outbox('invitation.requested');
        $this->assertSame((string) $withEmail->id, $invitation->payload['contact_ref']);
        $this->assertSame(['bia@example.com', 'Bia', 'es'], [$invitation->payload['email'], $invitation->payload['name'], $invitation->payload['locale']]);
        $this->assertNotEmpty($invitation->payload['invitation_id']);
        $this->assertNotNull($withEmail->refresh()->portal_invited_at);
        $this->assertNull($withEmail->user_id);

        $this->getJson("/api/admin/contacts/{$withEmail->id}")->assertOk()
            ->assertJsonPath('data.portal.status', 'invited')
            ->assertJsonPath('data.portal.pending_match', true);

        // Back and forth does not mail the person again.
        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->stage('Proposal')->id])->assertOk();
        $this->patchJson("/api/admin/deals/{$deal->id}/stage", ['stage_id' => $this->grantingStage()->id])->assertOk();
        $this->assertCount(1, $this->outbox('invitation.requested'));

        $nobody = $this->contact('Caio', $rep);
        $this->deal('Concert', $nobody, $rep, ['stage' => $this->grantingStage()]);
        $this->assertCount(1, $this->outbox('invitation.requested'));
        $this->getJson("/api/admin/contacts/{$nobody->id}")->assertOk()
            ->assertJsonPath('data.portal.status', 'none')
            ->assertJsonPath('data.portal.pending_match', true)
            ->assertJsonPath('data.email', null);
    }

    public function test_linking_at_a_granting_stage_completes_the_match(): void
    {
        $rep = $this->salesperson();
        Sanctum::actingAs($rep);
        $contact = $this->contact('Bia', $rep, ['email' => 'bia@example.com']);
        $this->deal('Gala', $contact, $rep, ['stage' => $this->grantingStage()]);
        [$invitation] = $this->outbox('invitation.requested');

        $this->platformCall('POST', "/api/platform/v1/contacts/{$contact->id}/link", [
            'platform_account_id' => 'acc_bia', 'invitation_id' => $invitation->payload['invitation_id'],
        ])->assertOk()->assertExactJson(['contact_ref' => (string) $contact->id, 'is_client' => true]);

        $this->assertSame('acc_bia', $contact->refresh()->platform_account_id);
        $this->assertNotNull($this->userOf($contact));
        $this->assertCount(1, $this->outbox('relationship.became_client'));

        // Accepting twice is harmless.
        $this->platformCall('POST', "/api/platform/v1/contacts/{$contact->id}/link", [
            'platform_account_id' => 'acc_bia', 'invitation_id' => $invitation->payload['invitation_id'],
        ])->assertOk()->assertJsonPath('is_client', true);
        $this->assertCount(1, $this->outbox('relationship.became_client'));
    }

    public function test_link_refuses_to_move_an_account_or_a_contact_and_unknown_invitations(): void
    {
        $rep = $this->salesperson();
        Sanctum::actingAs($rep);
        $bia = $this->contact('Bia', $rep, ['email' => 'bia@example.com']);
        $caio = $this->contact('Caio', $rep, ['email' => 'caio@example.com']);
        $biaInvitation = $this->postJson("/api/admin/contacts/{$bia->id}/portal-invite")->assertOk()->json('data.portal');
        $this->assertSame('invited', $biaInvitation['status']);
        $this->postJson("/api/admin/contacts/{$caio->id}/portal-invite")->assertOk();
        [$forBia, $forCaio] = array_map(fn (PlatformOutboxEvent $e) => $e->payload['invitation_id'], $this->outbox('invitation.requested'));

        // Linking does not make a client without a granting stage.
        $this->platformCall('POST', "/api/platform/v1/contacts/{$bia->id}/link", ['platform_account_id' => 'acc_bia', 'invitation_id' => $forBia])
            ->assertOk()->assertJsonPath('is_client', false);
        $this->assertNull($bia->refresh()->user_id);
        $this->getJson("/api/admin/contacts/{$bia->id}")->assertJsonPath('data.portal.status', 'linked');

        // The contact holds another account.
        $this->platformCall('POST', "/api/platform/v1/contacts/{$bia->id}/link", ['platform_account_id' => 'acc_other', 'invitation_id' => $forBia])
            ->assertStatus(409)->assertJsonPath('code', 'contact_linked');

        // The account is on another contact.
        $this->platformCall('POST', "/api/platform/v1/contacts/{$caio->id}/link", ['platform_account_id' => 'acc_bia', 'invitation_id' => $forCaio])
            ->assertStatus(409)->assertJsonPath('code', 'account_linked');

        // Someone else's invitation, or none.
        $this->platformCall('POST', "/api/platform/v1/contacts/{$caio->id}/link", ['platform_account_id' => 'acc_caio', 'invitation_id' => $forBia])
            ->assertNotFound()->assertJsonPath('code', 'invitation_not_found');
        $this->assertNull($caio->refresh()->platform_account_id);
    }

    public function test_the_match_reuses_a_free_user_with_the_email_and_never_one_another_contact_holds(): void
    {
        $existing = User::factory()->create(['email' => 'ana@example.com']);

        [$ana] = $this->client('Ana', null);
        $ana->update(['email' => 'ana@example.com']);
        $ana->user_id = null;
        $ana->save();
        $this->deal('Second', $ana, null, ['stage' => $this->grantingStage()]);
        $this->assertSame((string) $existing->id, (string) $ana->refresh()->user_id);

        // A second person with the same family address gets their own user,
        // with an address nobody mails.
        $contact = $this->contact('Ana (sister)', null, ['email' => 'ana@example.com']);
        $contact->platform_account_id = 'acc_sister';
        $contact->save();
        $this->deal('Third', $contact, null, ['stage' => $this->grantingStage()]);

        $user = $this->userOf($contact);
        $this->assertNotSame((string) $existing->id, (string) $user->id);
        $this->assertSame('acc_sister@portal.invalid', $user->email);
    }

    public function test_the_user_and_its_outbox_row_commit_with_the_stage_change_or_not_at_all(): void
    {
        $rep = $this->salesperson();
        $contact = $this->contact('Ana', $rep, ['email' => 'ana@example.com']);
        $contact->platform_account_id = 'acc_ana';
        $contact->save();
        $deal = $this->deal('Wedding', $contact, $rep);

        try {
            DB::transaction(function () use ($deal) {
                app(\App\Application\UseCases\Crm\MoveDealToStageUseCase::class)->execute($deal, $this->grantingStage());
                $this->assertCount(1, $this->outbox('relationship.became_client'), 'written inside the transaction');

                throw new RuntimeException('something later in the same transaction fails');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, PlatformOutboxEvent::count());
        $this->assertSame(0, User::count());
        $this->assertNull($contact->refresh()->user_id);
        $this->assertSame((string) $this->stage('New')->id, (string) $deal->refresh()->stage_id);
    }

    public function test_an_admin_invites_and_ends_access_on_contacts_they_may_read(): void
    {
        [$client, , $account] = $this->client('Ana');
        $client->update(['assigned_admin_id' => null]);
        $rep = $this->salesperson();
        $colleague = $this->salesperson('colleagues');
        $mine = $this->contact('Bia', $rep);
        $theirs = $this->contact('Caio', $colleague, ['email' => 'caio@example.com']);

        // contact-update is required; a contact the admin cannot read is refused.
        Sanctum::actingAs($this->adminWith(['contact-read']));
        $this->postJson("/api/admin/contacts/{$mine->id}/portal-invite")->assertForbidden();
        Sanctum::actingAs($rep);
        $this->postJson("/api/admin/contacts/{$theirs->id}/portal-invite")->assertForbidden();

        // No e-mail: 422. A contact who already has an account: 409.
        $this->postJson("/api/admin/contacts/{$mine->id}/portal-invite")->assertStatus(422)->assertJsonValidationErrors('email');
        Sanctum::actingAs($this->adminWith(['contact-read', 'contact-read-all', 'contact-update', 'contact-delete'], 'manager'));
        $this->postJson("/api/admin/contacts/{$client->id}/portal-invite")->assertStatus(409);

        // A new invitation every time it is asked for.
        $this->postJson("/api/admin/contacts/{$theirs->id}/portal-invite")->assertOk()->assertJsonPath('data.portal.status', 'invited');
        $this->postJson("/api/admin/contacts/{$theirs->id}/portal-invite")->assertOk();
        $ids = array_map(fn ($e) => $e->payload['invitation_id'], $this->outbox('invitation.requested'));
        $this->assertCount(2, array_unique($ids));

        // Ending access: the portal refuses them from then on, the user stays.
        $this->portal('GET', '/me', $account)->assertOk();
        $this->postJson("/api/admin/contacts/{$theirs->id}/portal-end")->assertStatus(409);
        $this->postJson("/api/admin/contacts/{$client->id}/portal-end")->assertOk()
            ->assertJsonPath('data.portal.status', 'ended')
            ->assertJsonPath('data.portal.client', false);
        $this->portal('GET', '/me', $account)->assertForbidden()->assertJsonPath('code', 'not_a_client');
        $this->assertNotNull($this->userOf($client));
        [$ended] = $this->outbox('relationship.ended');
        $this->assertEquals(['platform_account_id' => $account, 'contact_ref' => (string) $client->id], $ended->payload);

        // A client keeps their record, ended or not.
        $this->deleteJson("/api/admin/contacts/{$client->id}")->assertStatus(409);
    }

    public function test_a_new_match_reopens_access_that_was_ended(): void
    {
        [$client, $deal, $account] = $this->client('Ana');
        app(\App\Application\UseCases\Platform\EndPortalAccessUseCase::class)->execute($client);
        $this->portal('GET', '/me', $account)->assertForbidden();

        $other = $this->deal('Anniversary', $client->refresh(), null);
        app(\App\Application\UseCases\Crm\MoveDealToStageUseCase::class)->execute($other, $this->grantingStage());

        $this->portal('GET', '/me', $account)->assertOk();
        $this->assertNull($client->refresh()->portal_ended_at);
        $this->assertCount(2, $this->outbox('relationship.became_client'));
    }

    public function test_a_linked_contact_who_is_not_a_client_is_a_prospect_and_anyone_else_is_refused(): void
    {
        $contact = $this->contact('Bia', null);
        $contact->platform_account_id = 'acc_bia';
        $contact->save();

        // A prospect (root docs/32 §5.1): /me and /home, never a client's routes.
        $this->portal('GET', '/me', 'acc_bia')->assertOk()->assertJsonPath('relationship', 'prospect');
        $this->portal('GET', '/events', 'acc_bia')->assertForbidden()->assertJsonPath('code', 'not_a_client');

        // No contact holds the account: nothing at all.
        $this->portal('GET', '/me', 'acc_nobody')->assertForbidden()->assertJsonPath('code', 'not_a_client');

        // Ended access is not a prospect either.
        $contact->portal_ended_at = now();
        $contact->save();
        $this->portal('GET', '/me', 'acc_bia')->assertForbidden()->assertJsonPath('code', 'not_a_client');
    }
}
