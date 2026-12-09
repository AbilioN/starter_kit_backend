<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Application\UseCases\CustomField\ValidateCustomFieldValuesUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Domain\Exceptions\CrmConflictException;
use App\Http\Controllers\Api\Admin\Concerns\HandlesCrmRecords;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The timeline: calls, e-mails, meetings and notes logged on a contact or on
 * one of their deals (root docs/27 §4.1).
 *
 * No permission slugs of its own. An entry is read by whoever may read its
 * contact — or its deal, so a deal's owner sees the deal's history even when
 * the contact is a colleague's. Logging needs `contact-update` on the
 * contact, or `deal-update` when it is logged on a deal. Changing or
 * deleting an entry is its author's alone, and a `message` (the customer
 * conversation) is never changed by anyone.
 */
class ActivityController extends Controller
{
    use HandlesCrmRecords;

    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private ProjectCustomFieldsUseCase $customFields,
        private FieldViewerFactory $viewers,
        private ValidateCustomFieldValuesUseCase $customFieldValidator,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['required_without:deal_id', 'nullable', 'string', 'max:36'],
            'deal_id' => ['required_without:contact_id', 'nullable', 'string', 'max:36'],
            'kind' => ['sometimes', 'nullable', Rule::in(Activity::KINDS)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Activity::query()->with(['deal:id,title', 'admin:id,name']);

        if (! empty($data['deal_id'])) {
            $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'deal-read');
            $deal = Deal::findOrFail($data['deal_id']);
            $this->ensureReadable($request, 'deals', $deal, __('crm.deal_not_readable'));
            $query->where('deal_id', $deal->id);
        } else {
            $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'contact-read');
            $contact = Contact::findOrFail($data['contact_id']);
            $this->ensureReadable($request, 'contacts', $contact, __('crm.contact_not_readable'));
            $query->where('contact_id', $contact->id);
        }

        $paginator = $query
            ->when($data['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->orderByDesc('occurred_at')
            ->orderByDesc('created_at')
            ->paginate((int) ($data['per_page'] ?? 50), ['*'], 'page', (int) ($data['page'] ?? 1));

        $me = (string) $request->user()->id;

        return response()->json([
            'success' => true,
            'data' => $paginator->getCollection()->map(fn (Activity $a) => $this->row($a, $me))->values()->all(),
            'pagination' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['required_without:deal_id', 'nullable', 'string', 'max:36'],
            'deal_id' => ['required_without:contact_id', 'nullable', 'string', 'max:36'],
            'kind' => ['required', Rule::in(Activity::LOGGABLE_KINDS)],
            ...$this->entryRules(),
        ]);

        $admin = AdminFactory::createFromModel($request->user());

        if (! empty($data['deal_id'])) {
            $this->authorize->execute($admin, 'deal-update');
            $deal = Deal::findOrFail($data['deal_id']);
            $this->ensureReadable($request, 'deals', $deal, __('crm.deal_not_readable'));
            // The deal decides the contact: an entry about a deal is always
            // on that deal's person's timeline.
            $contactId = (string) $deal->contact_id;
        } else {
            $this->authorize->execute($admin, 'contact-update');
            $contact = Contact::findOrFail($data['contact_id']);
            $this->ensureReadable($request, 'contacts', $contact, __('crm.contact_not_readable'));
            $contactId = (string) $contact->id;
        }

        $activity = Activity::create([
            ...collect($data)->except(['contact_id'])->all(),
            'contact_id' => $contactId,
            'deal_id' => $data['deal_id'] ?? null,
            'occurred_at' => $data['occurred_at'] ?? now(),
            'admin_id' => $request->user()->id,
            'via' => 'panel',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->row($activity->load(['deal:id,title', 'admin:id,name']), (string) $request->user()->id),
        ], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $activity = $this->ownEntry($request, $id);

        $data = $request->validate([
            'kind' => ['sometimes', Rule::in(Activity::LOGGABLE_KINDS)],
            ...$this->entryRules(),
        ]);

        $activity->update($data);

        return response()->json([
            'success' => true,
            'data' => $this->row($activity->fresh(['deal:id,title', 'admin:id,name']), (string) $request->user()->id),
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->ownEntry($request, $id)->delete();

        return response()->json(['success' => true, 'data' => ['message' => 'Activity deleted']]);
    }

    /**
     * An entry this person may change: theirs, never a message, and on a
     * contact (or deal) they may still read and update.
     */
    private function ownEntry(Request $request, string $id): Activity
    {
        $activity = Activity::findOrFail($id);
        $admin = AdminFactory::createFromModel($request->user());

        if ($activity->deal_id !== null) {
            $this->authorize->execute($admin, 'deal-update');
            $this->ensureReadable($request, 'deals', Deal::findOrFail($activity->deal_id), __('crm.deal_not_readable'));
        } else {
            $this->authorize->execute($admin, 'contact-update');
            $this->ensureReadable($request, 'contacts', Contact::findOrFail($activity->contact_id), __('crm.contact_not_readable'));
        }

        if ($activity->kind === 'message') {
            throw new CrmConflictException(__('crm.message_immutable'));
        }

        if ((string) $activity->admin_id !== (string) $request->user()->id) {
            throw new AuthorizationException(__('crm.activity_not_author'));
        }

        return $activity;
    }

    /** @return array<string, mixed> */
    private function entryRules(): array
    {
        return [
            'direction' => ['sometimes', 'nullable', Rule::in(Activity::DIRECTIONS)],
            'occurred_at' => ['sometimes', 'nullable', 'date'],
            'duration_seconds' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:86400'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'outcome' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, mixed> */
    private function row(Activity $activity, string $me): array
    {
        return [
            'id' => (string) $activity->id,
            'contact_id' => (string) $activity->contact_id,
            'deal_id' => $activity->deal_id,
            'deal_title' => $activity->deal?->title,
            'kind' => $activity->kind,
            'direction' => $activity->direction,
            'occurred_at' => $activity->occurred_at?->toIso8601String(),
            'duration_seconds' => $activity->duration_seconds,
            'subject' => $activity->subject,
            'body' => $activity->body,
            'outcome' => $activity->outcome,
            'admin_id' => $activity->admin_id,
            'admin_name' => $activity->admin instanceof Admin ? $activity->admin->name : null,
            'via' => $activity->via,
            'can_edit' => $activity->kind !== 'message' && (string) $activity->admin_id === $me,
            'created_at' => $activity->created_at?->toIso8601String(),
        ];
    }
}
