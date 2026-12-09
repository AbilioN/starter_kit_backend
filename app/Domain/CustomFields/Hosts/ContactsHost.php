<?php

namespace App\Domain\CustomFields\Hosts;

use App\Domain\CustomFields\CustomFieldHostInterface;
use App\Domain\CustomFields\HostCeilings;
use App\Domain\CustomFields\Hosts\Concerns\OwnedByAssigneeOrCreator;
use App\Domain\CustomFields\RowScopedHostInterface;
use App\Models\Contact;

/**
 * Contacts as a custom-field host, with the agenda's row rule
 * (root `docs/27-contacts-deals-and-the-platform.md` §4.2).
 *
 * `contact-read-all` is granted to the full-access roles only: a role created
 * by the tenant starts restricted, and seeing every contact is the thing
 * somebody has to tick.
 */
final class ContactsHost implements CustomFieldHostInterface, RowScopedHostInterface
{
    use OwnedByAssigneeOrCreator;

    public function key(): string
    {
        return 'contacts';
    }

    public function table(): string
    {
        return 'contacts';
    }

    public function modelClass(): string
    {
        return Contact::class;
    }

    public function writePermission(): string
    {
        return 'contact-update';
    }

    public function featureFlag(): string
    {
        return 'features.custom_fields_contacts';
    }

    public function slots(): array
    {
        return [
            'row.secondary' => 'Under the name, in the contact list',
        ];
    }

    public function sections(): array
    {
        return [
            'general' => 'General',
            'contact' => 'Contact',
            'notes' => 'Notes',
        ];
    }

    public function reservedColumns(): array
    {
        return [
            'id',
            'name', 'email', 'phone', 'organization', 'locale',
            'source',
            // The platform's key and the match: integration, not data.
            'platform_account_id', 'user_id',
            'assigned_admin_id', 'created_by_admin_id',
            'consent_given_at', 'consent_source',
            'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public function readAllPermission(): string
    {
        return 'contact-read-all';
    }

    /**
     * Who it is assigned to and when it arrived survive; who the person is
     * does not. A masked contact in a list is a row saying "somebody else's".
     */
    public function keysVisibleWhenMasked(): array
    {
        return [
            'id',
            'source',
            'assigned_admin_id', 'assigned_to',
            'created_at',
        ];
    }

    public function ceilings(): HostCeilings
    {
        return new HostCeilings;
    }
}
