<?php

namespace App\Application\UseCases\Platform;

use App\Application\UseCases\Leads\OpenInquiryUseCase;
use App\Domain\Platform\PlatformRequestException;
use App\Models\Admin;
use App\Models\Contact;
use App\Notifications\NewInquiryNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A person wrote to this business from the platform's directory
 * (root docs/29 §5.2).
 *
 * - The contact is found by `platform_account_id`, or created (source
 *   `platform`, consent recorded as given on the platform). A contact with
 *   the same e-mail and no account is NOT merged (docs/27 §5.7): a shared
 *   family address is exactly where auto-merging is wrong.
 * - A deal opens at the entry stage of the default pipeline, unassigned, and
 *   the message lands on it as an activity (`kind=message`, `direction=in`,
 *   `via=platform`). That part is OpenInquiryUseCase, shared with the
 *   tenant's own website forms (docs/35), so the two stay the same shape.
 * - The tenant owner is notified once the transaction commits.
 *
 * Idempotency is the controller's (PlatformIdempotency): this runs once per
 * key.
 */
class ReceiveInquiryUseCase
{
    public function __construct(private OpenInquiryUseCase $opener) {}

    /**
     * @param  array{name: string, email: string, phone?: ?string, message: string, locale?: ?string}  $data
     * @return array{contact_ref: string, deal_ref: string}
     */
    public function execute(string $accountId, array $data): array
    {
        return DB::transaction(function () use ($accountId, $data) {
            $contact = $this->contact($accountId, $data);
            $stage = $this->opener->entryStage() ?? throw new PlatformRequestException('no_pipeline', 409);

            $deal = $this->opener->execute($contact, $stage, [
                'title' => __('platform.inquiry_deal_title', ['name' => $contact->name]),
                'source' => 'platform',
                'via' => 'platform',
                'message' => $data['message'],
            ]);

            DB::afterCommit(fn () => $this->notifyOwner($contact, $data['message']));

            return ['contact_ref' => (string) $contact->id, 'deal_ref' => (string) $deal->id];
        });
    }

    /** @param array<string, mixed> $data */
    private function contact(string $accountId, array $data): Contact
    {
        /** @var Contact|null $contact */
        $contact = Contact::withTrashed()->where('platform_account_id', $accountId)->lockForUpdate()->first();

        if ($contact === null) {
            $contact = new Contact([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'locale' => $data['locale'] ?? null,
                'source' => 'platform',
                'consent_given_at' => now(),
                'consent_source' => 'platform',
            ]);
            $contact->platform_account_id = $accountId;
            $contact->save();

            return $contact;
        }

        // The same account is the same person: a contact an admin deleted
        // comes back rather than a second one being made.
        if ($contact->trashed()) {
            $contact->restore();
        }

        // What the admin already wrote wins; the platform only fills gaps.
        foreach (['email', 'phone', 'locale'] as $field) {
            if (($contact->{$field} === null || $contact->{$field} === '') && ! empty($data[$field] ?? null)) {
                $contact->{$field} = $data[$field];
            }
        }

        if ($contact->isDirty()) {
            $contact->save();
        }

        return $contact;
    }

    /**
     * Best effort, after the commit: a notification that fails must not undo
     * an inquiry the person was already told was sent. Logged, never silent
     * (the `notifiable_id` bug hid for months behind a swallowed failure).
     */
    private function notifyOwner(Contact $contact, string $message): void
    {
        try {
            Admin::query()->where('is_tenant_owner', true)->first()
                ?->notify(new NewInquiryNotification((string) $contact->id, (string) $contact->name, $message));
        } catch (Throwable $e) {
            Log::warning('New inquiry notification to the tenant owner failed', [
                'contact_id' => (string) $contact->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
