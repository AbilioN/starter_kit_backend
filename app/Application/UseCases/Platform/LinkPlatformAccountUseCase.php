<?php

namespace App\Application\UseCases\Platform;

use App\Domain\Platform\PlatformRequestException;
use App\Models\Contact;
use App\Models\PlatformOutboxEvent;
use Illuminate\Support\Facades\DB;

/**
 * Completes an invitation (root docs/29 §5.2): the person accepted it on the
 * platform, and their account is attached to the contact an admin invited.
 *
 * Linking does not by itself make a client — only the match does — but if
 * one of the contact's deals already stands at a stage that grants the
 * portal, the match happens now, in the same transaction.
 */
class LinkPlatformAccountUseCase
{
    public function __construct(private GrantPortalAccessUseCase $grant) {}

    /** @return array{contact_ref: string, is_client: bool} */
    public function execute(string $contactRef, string $accountId, string $invitationId): array
    {
        $contact = Contact::query()->find($contactRef) ?? throw new PlatformRequestException('not_found', 404);

        // The invitation id is one this CRM minted for THIS contact. A link
        // naming another contact's invitation is a platform mix-up, and
        // attaching an account to the wrong person is not recoverable by
        // the person it happened to.
        $requested = PlatformOutboxEvent::query()
            ->where('type', 'invitation.requested')
            ->where('payload->invitation_id', $invitationId)
            ->where('payload->contact_ref', (string) $contact->id)
            ->exists();

        if (! $requested) {
            throw new PlatformRequestException('invitation_not_found', 404);
        }

        return DB::transaction(function () use ($contact, $accountId) {
            /** @var Contact $locked */
            $locked = Contact::query()->whereKey($contact->id)->lockForUpdate()->firstOrFail();

            if ($locked->platform_account_id !== null && $locked->platform_account_id !== $accountId) {
                throw new PlatformRequestException('contact_linked', 409);
            }

            $elsewhere = Contact::withTrashed()
                ->where('platform_account_id', $accountId)
                ->where('id', '!=', $locked->id)
                ->exists();

            if ($elsewhere) {
                throw new PlatformRequestException('account_linked', 409);
            }

            if ($locked->platform_account_id === null) {
                $locked->platform_account_id = $accountId;
                $locked->save();
            }

            if (! $locked->hasPortalAccess() && $this->grant->standsAtGrantingStage($locked)) {
                $this->grant->forContact($locked);
            }

            return [
                'contact_ref' => (string) $locked->id,
                'is_client' => $locked->hasPortalAccess(),
            ];
        });
    }
}
