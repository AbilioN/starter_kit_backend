<?php

namespace App\Application\Leads;

use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Models\Contact;

/**
 * Other contacts that may be the same person (root docs/35 §1.3): the same
 * e-mail, or the same phone. They are flagged and never merged: a public form
 * proves nothing about who filled it in, and a shared family address is a
 * normal state (docs/27 §5.7).
 *
 * Only contacts the viewer may read. A match they cannot open would tell them
 * that a contact hidden from them has this address.
 */
final class PossibleDuplicates
{
    public const EMAIL = 'email';

    public const PHONE = 'phone';

    public function __construct(private ProjectCustomFieldsUseCase $customFields) {}

    /** @return array<int, array{id: string, name: string, email: ?string, phone: ?string, matched_on: string}> */
    public function of(Contact $contact, FieldViewer $viewer, int $limit = 5): array
    {
        $email = $contact->email !== null && $contact->email !== '' ? (string) $contact->email : null;
        $digits = preg_replace('/\D+/', '', (string) $contact->phone) ?? '';

        if ($email === null && strlen($digits) < 6) {
            return [];
        }

        $query = Contact::query()
            ->whereKeyNot($contact->id)
            ->where(function ($q) use ($email, $digits, $contact) {
                if ($email !== null) {
                    // Stored lower-cased (Contact::setEmailAttribute), so this
                    // ignores case on every driver.
                    $q->orWhere('email', $email);
                }

                if (strlen($digits) >= 9) {
                    // The last nine digits: `912 345 678` and
                    // `+351 912 345 678` are one number.
                    $q->orWhere('phone', 'like', '%'.substr($digits, -9));
                } elseif (strlen($digits) >= 6) {
                    // Too short to compare by its tail without matching the
                    // end of somebody else's longer number.
                    $q->orWhere('phone', $contact->phone);
                }
            });

        $this->customFields->scopeReadable('contacts', $query, $viewer);

        return $query->orderBy('created_at')->limit($limit)->get()
            ->map(fn (Contact $other) => [
                'id' => (string) $other->id,
                'name' => (string) $other->name,
                'email' => $other->email,
                'phone' => $other->phone,
                'matched_on' => $email !== null && $other->email === $email ? self::EMAIL : self::PHONE,
            ])
            ->values()
            ->all();
    }
}
