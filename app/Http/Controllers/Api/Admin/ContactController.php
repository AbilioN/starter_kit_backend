<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\Crm\CrmRows;
use App\Application\Leads\PossibleDuplicates;
use App\Application\Platform\PortalStatus;
use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Admin\Authorization\CheckAdminPermissionUseCase;
use App\Application\UseCases\Crm\ListContactsUseCase;
use App\Application\UseCases\CustomField\FilterByCustomFieldsUseCase;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Application\UseCases\CustomField\ValidateCustomFieldValuesUseCase;
use App\Domain\Exceptions\CrmConflictException;
use App\Http\Controllers\Api\Admin\Concerns\HandlesCrmRecords;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Contact;
use App\Models\Deal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Contacts (root docs/27 §4). Every read goes through the row rule: a contact
 * assigned to someone else is listed masked and refused when opened, unless
 * the reader holds `contact-read-all`.
 */
class ContactController extends Controller
{
    use HandlesCrmRecords;

    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private CheckAdminPermissionUseCase $checkPermission,
        private ProjectCustomFieldsUseCase $customFields,
        private FieldViewerFactory $viewers,
        private ValidateCustomFieldValuesUseCase $customFieldValidator,
        private FilterByCustomFieldsUseCase $customFieldFilter,
        private ListContactsUseCase $listContacts,
        private CrmRows $rows,
        private PortalStatus $portalStatus,
        private PossibleDuplicates $duplicates,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'contact-read');

        $validated = $request->validate($this->listRules(ListContactsUseCase::SORTABLE) + [
            'source' => ['sometimes', 'nullable', Rule::in(Contact::SOURCES)],
            'is_client' => ['sometimes', 'nullable', 'boolean'],
        ]);

        $custom = $this->customFieldFilter->parse('contacts', (array) $request->input('custom', []), $this->viewer($request));

        $result = $this->listContacts->execute(
            $this->viewer($request),
            [
                'assigned' => $validated['assigned'] ?? null,
                'source' => $validated['source'] ?? null,
                'is_client' => isset($validated['is_client']) ? (bool) $validated['is_client'] : null,
                'custom' => $custom,
            ],
            $this->listQuery($validated),
            (int) ($validated['page'] ?? 1),
            (int) ($validated['per_page'] ?? 25),
        );

        return response()->json([
            'success' => true,
            'data' => $result['data'],
            'pagination' => $result['pagination'],
            // The list's own slot, so the screen can label its chips.
            'custom_fields' => $this->customFields->context('contacts', $this->viewer($request), 'row.secondary'),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'contact-read');

        $contact = Contact::query()
            ->withCount(['deals as open_deals_count' => fn ($q) => $q->whereNull('won_at')->whereNull('lost_at')])
            ->withMax('activities as last_activity_at', 'occurred_at')
            ->findOrFail($id);

        $this->ensureReadable($request, 'contacts', $contact, __('crm.contact_not_readable'));

        $viewer = $this->viewer($request);
        $deals = Deal::query()->where('contact_id', $contact->id)->with(['stage', 'contact'])->latest()->get();
        $names = $this->rows->assigneeNames([$contact, ...$deals->all()]);

        return response()->json([
            'success' => true,
            'data' => $this->rows->contact($contact, $viewer, $names, null) + [
                'consent_given_at' => $contact->consent_given_at?->toIso8601String(),
                'consent_source' => $contact->consent_source,
                // The customer portal (root docs/29 §5.4).
                'portal' => $this->portalStatus->of($contact),
                // Same e-mail or phone (root docs/35 §1.3): flagged, never
                // merged, and only contacts this reader may open.
                'possible_duplicates' => $this->duplicates->of($contact, $viewer),
            ],
            // Each deal under its own rule: a contact can be mine while one
            // of their deals is a colleague's.
            'deals' => $deals->map(fn (Deal $d) => $this->rows->deal($d, $viewer, $names))->values()->all(),
            'appointments' => $this->appointments($contact, $deals->pluck('id')->all(), $request),
            ...$this->customFieldPayload($request, 'contacts', $contact),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'contact-create');

        $data = $request->validate($this->rules(partial: false));
        $this->validateCustomFields($request, 'contacts', partial: false);

        $contact = Contact::create([
            ...collect($data)->except('custom')->all(),
            'source' => 'manual',
            'created_by_admin_id' => $request->user()->id,
        ]);

        $ignored = $this->writeCustomFields($request, 'contacts', $contact);

        return response()->json([
            'success' => true,
            'data' => $this->rows->contact($contact->fresh(), $this->viewer($request), $this->rows->assigneeNames([$contact]), null),
            ...$this->customFieldPayload($request, 'contacts', $contact->fresh(), $ignored),
        ], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'contact-update');

        $contact = Contact::findOrFail($id);
        $this->ensureReadable($request, 'contacts', $contact, __('crm.contact_not_readable'));

        $data = $request->validate($this->rules(partial: true));
        $this->validateCustomFields($request, 'contacts', partial: true);

        $contact->update(collect($data)->except('custom')->all());
        $ignored = $this->writeCustomFields($request, 'contacts', $contact);
        $fresh = $contact->fresh();

        return response()->json([
            'success' => true,
            'data' => $this->rows->contact($fresh, $this->viewer($request), $this->rows->assigneeNames([$fresh]), null),
            ...$this->customFieldPayload($request, 'contacts', $fresh, $ignored),
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'contact-delete');

        $contact = Contact::findOrFail($id);
        $this->ensureReadable($request, 'contacts', $contact, __('crm.contact_not_readable'));

        // A client keeps their record: they have a portal, documents and a
        // contract behind it (docs/27 §6.3). Removing access is its own act.
        if ($contact->user_id !== null) {
            throw new CrmConflictException(__('crm.contact_is_client'));
        }

        // Refused rather than cascaded: some of those deals may be a
        // colleague's, and deleting this contact must not delete work the
        // person deleting it cannot even read.
        $deals = Deal::query()->where('contact_id', $contact->id)->count();

        if ($deals > 0) {
            throw new CrmConflictException(trans_choice('crm.contact_has_deals', $deals, ['count' => $deals]));
        }

        $contact->delete();

        return response()->json(['success' => true, 'data' => ['message' => 'Contact deleted']]);
    }

    /** @return array<string, mixed> */
    private function rules(bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/\d/'],
            'organization' => ['sometimes', 'nullable', 'string', 'max:255'],
            'locale' => ['sometimes', 'nullable', Rule::in(config('app.available_locales', ['en']))],
            'assigned_admin_id' => ['sometimes', 'nullable', 'string', Rule::exists('admins', 'id')],
            'consent_given_at' => ['sometimes', 'nullable', 'date'],
            'consent_source' => ['sometimes', 'nullable', 'string', 'max:32'],
            'custom' => ['sometimes', 'array'],
        ];
    }

    /**
     * Appointments about this contact or one of their deals — through the
     * agenda's own row rule, so a colleague's visit shows as a masked slot.
     *
     * @param  array<int, string>  $dealIds
     * @return array<int, array<string, mixed>>
     */
    private function appointments(Contact $contact, array $dealIds, Request $request): array
    {
        if (! $this->checkPermission->execute(AdminFactory::createFromModel($request->user()), 'appointment-read')) {
            return [];
        }

        $viewer = $this->viewer($request);

        return Appointment::query()
            ->with(['status', 'type'])
            ->where(fn ($q) => $q
                ->where(fn ($c) => $c->where('subject_type', 'contact')->where('subject_id', $contact->id))
                ->orWhere(fn ($d) => $d->where('subject_type', 'deal')->whereIn('subject_id', $dealIds)))
            ->orderByDesc('starts_at')
            ->limit(20)
            ->get()
            ->map(fn (Appointment $a) => $this->customFields->mask('appointments', $a, $viewer, [
                'id' => (string) $a->id,
                'title' => $a->title,
                'starts_at' => $a->starts_at?->toIso8601String(),
                'ends_at' => $a->ends_at?->toIso8601String(),
                'all_day' => $a->all_day,
                'type' => $a->type?->label,
                'status' => $a->status?->label,
                'assigned_admin_id' => $a->assigned_admin_id,
            ]))
            ->values()
            ->all();
    }
}
