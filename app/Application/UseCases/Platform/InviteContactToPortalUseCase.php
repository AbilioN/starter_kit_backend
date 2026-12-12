<?php

namespace App\Application\UseCases\Platform;

use App\Application\Platform\PlatformOutbox;
use App\Application\UseCases\Template\ResolveTemplateLocaleUseCase;
use App\Domain\Exceptions\CrmConflictException;
use App\Models\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Asks the platform to invite a contact (root docs/29 §5.4): it e-mails the
 * person, who creates an account or signs in, and the platform then links
 * the account to this contact (LinkPlatformAccountUseCase).
 *
 * Allowed again and again — each time is a new invitation — but not for a
 * contact who already has an account: there is nobody left to invite.
 */
class InviteContactToPortalUseCase
{
    public function __construct(
        private PlatformOutbox $outbox,
        private ResolveTemplateLocaleUseCase $locales,
    ) {}

    /**
     * @param  array{reason?: string, proposal_title?: string}  $context  why, when the invitation has a reason: a proposal waiting
     *                                                                    (root docs/32 §4.1), which the platform's e-mail then says
     * @return string the invitation id the platform will hand back at link time
     */
    public function execute(Contact $contact, array $context = []): string
    {
        if ($contact->email === null || $contact->email === '') {
            throw ValidationException::withMessages(['email' => __('platform.invite.no_email')]);
        }

        if ($contact->platform_account_id !== null) {
            throw new CrmConflictException(__('platform.invite.already_linked'));
        }

        return DB::transaction(function () use ($contact, $context) {
            $invitationId = (string) Str::uuid();

            $contact->portal_invited_at = now();
            $contact->save();

            $this->outbox->record('invitation.requested', [
                'contact_ref' => (string) $contact->id,
                'email' => $contact->email,
                'name' => $contact->name,
                'locale' => $this->locale($contact),
                'invitation_id' => $invitationId,
                ...array_filter([
                    'reason' => $context['reason'] ?? null,
                    'proposal_title' => isset($context['proposal_title']) ? mb_substr($context['proposal_title'], 0, 160) : null,
                ], fn ($v) => $v !== null && $v !== ''),
            ]);

            return $invitationId;
        });
    }

    /** The contact's language, else the tenant's; always one the platform speaks. */
    private function locale(Contact $contact): string
    {
        $supported = ['en', 'pt', 'es', 'fr'];

        foreach ([$contact->locale, $this->tenantDefault()] as $candidate) {
            $candidate = is_string($candidate) ? strtolower(substr($candidate, 0, 2)) : null;

            if ($candidate !== null && in_array($candidate, $supported, true)) {
                return $candidate;
            }
        }

        return 'en';
    }

    private function tenantDefault(): ?string
    {
        try {
            return $this->locales->tenantDefault();
        } catch (\Throwable) {
            return null;
        }
    }
}
