<?php

namespace App\Application\UseCases\Platform;

use App\Application\Platform\PlatformOutbox;
use App\Domain\Exceptions\CrmConflictException;
use App\Models\Contact;
use Illuminate\Support\Facades\DB;

/**
 * Ends a client's portal access on purpose (root docs/29 §5.4). The user row
 * stays — it holds the history of what they did — and the portal refuses
 * them from the next request on. A later match reopens it.
 */
class EndPortalAccessUseCase
{
    public function __construct(private PlatformOutbox $outbox) {}

    public function execute(Contact $contact): void
    {
        if (! $contact->hasPortalAccess()) {
            throw new CrmConflictException(__('platform.end.not_a_client'));
        }

        DB::transaction(function () use ($contact) {
            $contact->portal_ended_at = now();
            $contact->save();

            $this->outbox->record('relationship.ended', [
                'platform_account_id' => $contact->platform_account_id,
                'contact_ref' => (string) $contact->id,
            ]);
        });
    }
}
