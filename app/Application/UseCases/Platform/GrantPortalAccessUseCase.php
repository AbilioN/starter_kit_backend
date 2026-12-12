<?php

namespace App\Application\UseCases\Platform;

use App\Application\Platform\PlatformOutbox;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The match (root docs/29 §5.4, docs/27 §6.3): a contact becomes a client
 * when one of their deals enters a stage that grants the portal.
 *
 * - **With a platform account**, in one transaction: a tenant user (name,
 *   e-mail and locale from the contact, an unusable random password, e-mail
 *   verified) — or a user with that e-mail no other contact holds — goes on
 *   `contacts.user_id`, an ended access is reopened, and
 *   `relationship.became_client` is written to the outbox.
 * - **Without one but with an e-mail, never invited**: an invitation is
 *   requested, and the match completes when the account is linked.
 * - **Neither**: nothing. The panel says there is no e-mail to invite.
 *
 * Moving the deal out of the stage never removes access; ending it is its own
 * act (EndPortalAccessUseCase). Called from the Deal model's own hooks, so
 * every path that moves a deal — the board, an edit, a stage being retired —
 * makes the match.
 */
class GrantPortalAccessUseCase
{
    public const CLIENT = 'client';

    public const INVITED = 'invited';

    public const NOTHING = 'nothing';

    public function __construct(
        private PlatformOutbox $outbox,
        private InviteContactToPortalUseCase $invite,
    ) {}

    /** A deal entered a stage: the match, when that stage grants the portal. */
    public function dealEnteredStage(Deal $deal): string
    {
        $grants = PipelineStage::query()->whereKey($deal->stage_id)->where('grants_portal', true)->exists();

        if (! $grants) {
            return self::NOTHING;
        }

        $contact = Contact::query()->find($deal->contact_id);

        return $contact === null ? self::NOTHING : $this->forContact($contact);
    }

    /** Whether one of this contact's deals stands at a stage that grants the portal. */
    public function standsAtGrantingStage(Contact $contact): bool
    {
        return Deal::query()
            ->where('contact_id', $contact->id)
            ->whereIn('stage_id', PipelineStage::query()->select('id')->where('grants_portal', true))
            ->exists();
    }

    public function forContact(Contact $contact): string
    {
        if ($contact->platform_account_id !== null) {
            return $this->match($contact);
        }

        if ($contact->email !== null && $contact->portal_invited_at === null) {
            $this->invite->execute($contact);

            return self::INVITED;
        }

        return self::NOTHING;
    }

    private function match(Contact $contact): string
    {
        return DB::transaction(function () use ($contact) {
            /** @var Contact $locked */
            $locked = Contact::query()->whereKey($contact->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasPortalAccess() && User::query()->whereKey($locked->user_id)->exists()) {
                return self::CLIENT;
            }

            $user = $this->userFor($locked);

            $locked->user_id = (string) $user->id;
            $locked->portal_ended_at = null;
            $locked->save();

            $this->outbox->record('relationship.became_client', [
                'platform_account_id' => $locked->platform_account_id,
                'contact_ref' => (string) $locked->id,
            ]);

            // The caller's copy says what is now true.
            $contact->user_id = $locked->user_id;
            $contact->portal_ended_at = null;
            $contact->syncOriginalAttributes(['user_id', 'portal_ended_at']);

            return self::CLIENT;
        });
    }

    /**
     * The user this contact logs in as: their own from an earlier match, else
     * the one with their e-mail when no other contact holds it, else a new
     * one. `users.email` is unique; when the address belongs to another
     * contact's user (a shared family address), the new user gets a
     * placeholder no mail is ever sent to — a portal user signs in through
     * the platform, never with this address.
     */
    private function userFor(Contact $contact): User
    {
        if ($contact->user_id !== null) {
            $own = User::withTrashed()->find($contact->user_id);

            if ($own !== null) {
                $own->trashed() && $own->restore();

                return $own;
            }
        }

        $email = $contact->email;

        if ($email !== null) {
            $existing = User::withTrashed()->where('email', $email)->first();

            if ($existing !== null) {
                $heldByAnother = Contact::withTrashed()
                    ->where('user_id', $existing->id)
                    ->where('id', '!=', $contact->id)
                    ->exists();

                if (! $heldByAnother) {
                    $existing->trashed() && $existing->restore();

                    return $existing;
                }

                $email = null;
            }
        }

        return User::create([
            'name' => $contact->name,
            'email' => $email ?? strtolower((string) $contact->platform_account_id).'@portal.invalid',
            'locale' => $contact->locale,
            // Nobody knows it: a portal user signs in through the platform.
            'password' => Str::random(64),
            'email_verified_at' => now(),
        ]);
    }
}
