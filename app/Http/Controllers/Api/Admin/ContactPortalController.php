<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Platform\PortalStatus;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Application\UseCases\Platform\EndPortalAccessUseCase;
use App\Application\UseCases\Platform\InviteContactToPortalUseCase;
use App\Http\Controllers\Api\Admin\Concerns\HandlesCrmRecords;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Giving a contact the customer portal, and taking it away
 * (root docs/29 §5.4). Both need `contact-update` on a contact the admin may
 * read — the contact page's own rule, not a second one.
 */
class ContactPortalController extends Controller
{
    use HandlesCrmRecords;

    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private ProjectCustomFieldsUseCase $customFields,
        private FieldViewerFactory $viewers,
        private InviteContactToPortalUseCase $invite,
        private EndPortalAccessUseCase $end,
        private PortalStatus $status,
    ) {}

    /** Asks the platform to e-mail the person an invitation. A new one every time. */
    public function invite(Request $request, string $id): JsonResponse
    {
        $contact = $this->contact($request, $id);

        $this->invite->execute($contact);

        return response()->json(['success' => true, 'data' => ['portal' => $this->status->of($contact->refresh())]]);
    }

    /** Ends the person's access. The user row stays; the platform is told. */
    public function end(Request $request, string $id): JsonResponse
    {
        $contact = $this->contact($request, $id);

        $this->end->execute($contact);

        return response()->json(['success' => true, 'data' => ['portal' => $this->status->of($contact->refresh())]]);
    }

    private function contact(Request $request, string $id): Contact
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'contact-update');

        $contact = Contact::findOrFail($id);
        $this->ensureReadable($request, 'contacts', $contact, __('crm.contact_not_readable'));

        return $contact;
    }
}
