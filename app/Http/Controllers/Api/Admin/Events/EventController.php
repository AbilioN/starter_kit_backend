<?php

namespace App\Http\Controllers\Api\Admin\Events;

use App\Application\Events\EventAccess;
use App\Application\Portal\PortalModules;
use App\Application\UseCases\Events\BookResourceUseCase;
use App\Application\UseCases\Events\ChangeBookingStateUseCase;
use App\Application\UseCases\Plans\SavePlanDocumentUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Domain\Exceptions\EventConflictException;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Deal;
use App\Models\Resource;
use App\Models\ResourceBooking;
use App\Models\SpaceLayout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Events: a resource booked for a deal or for the tenant itself, with its
 * own floor plan (root docs/28 §3, §6, §14).
 *
 * Who may do what is EventAccess's: a deal's event follows the deal, the
 * tenant's own event needs `event-*`. The calendar lists every booking in
 * range — one the reader may not see is masked, never hidden, because its
 * date is taken all the same.
 */
class EventController extends Controller
{
    public function __construct(
        private EventAccess $access,
        private EventPresenter $presenter,
        private BookResourceUseCase $book,
        private ChangeBookingStateUseCase $states,
        private SavePlanDocumentUseCase $plans,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $admin = $this->admin($request);

        if (! $this->access->any($admin, ['event-read', 'event-manage', 'seat-sell', 'deal-read'])) {
            throw new AuthorizationException('Unauthorized.');
        }

        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after:from'],
            'resource_id' => ['sometimes', 'string', 'max:36'],
            'deal_id' => ['sometimes', 'string', 'max:36'],
            'include_released' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['deal_id'])) {
            $deal = Deal::findOrFail($data['deal_id']);

            if (! $this->access->has($admin, 'deal-read') || ! $this->access->dealReadable($admin, $deal)) {
                throw new AuthorizationException(__('crm.deal_not_readable'));
            }
        }

        $from = isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : now()->subDays(31)->startOfDay();
        $to = isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : $from->copy()->addYears(2);

        $bookings = ResourceBooking::query()
            ->with(['resource', 'deal', 'plan'])
            ->when(isset($data['deal_id']), fn ($q) => $q->where('deal_id', $data['deal_id']), fn ($q) => $q
                ->where('starts_at', '<', $to)
                ->where('ends_at', '>', $from))
            ->when(isset($data['resource_id']), fn ($q) => $q->where('resource_id', $data['resource_id']))
            ->when(! ($data['include_released'] ?? false), fn ($q) => $q->blocking())
            ->orderBy('starts_at')
            ->limit(1000)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $bookings->map(fn (ResourceBooking $b) => $this->presenter->row($b, $admin))->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $admin = $this->admin($request);

        $data = $request->validate([
            'resource_id' => ['required', 'string', 'max:36'],
            'deal_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'title' => ['sometimes', 'nullable', 'string', 'max:160'],
            'date' => ['required_without:starts_at', 'date_format:Y-m-d'],
            'days' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'starts_at' => ['required_without:date', 'date'],
            'ends_at' => ['required_with:starts_at', 'date', 'after:starts_at'],
            'state' => ['sometimes', Rule::in([ResourceBooking::HELD, ResourceBooking::CONFIRMED])],
            'hold_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'layout_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'sells_seats' => ['sometimes', 'boolean'],
        ]);

        $resource = Resource::findOrFail($data['resource_id']);
        $deal = isset($data['deal_id']) ? Deal::findOrFail($data['deal_id']) : null;

        if (! $this->access->canBookFor($admin, $deal)) {
            throw new AuthorizationException(__($deal === null ? 'events.not_editable' : 'crm.deal_not_readable'));
        }

        if ($deal === null && empty($data['title'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['title' => __('events.title_required')]);
        }

        // A day is the wall-clock date at the venue: midnight to midnight.
        [$startsAt, $endsAt] = isset($data['date'])
            ? [Carbon::parse($data['date'])->startOfDay(), Carbon::parse($data['date'])->startOfDay()->addDays((int) ($data['days'] ?? 1))]
            : [Carbon::parse($data['starts_at']), Carbon::parse($data['ends_at'])];

        $layout = isset($data['layout_id']) ? SpaceLayout::findOrFail($data['layout_id']) : null;

        $booking = $this->book->execute($resource, $deal, $startsAt, $endsAt, [
            'title' => $data['title'] ?? null,
            'state' => $data['state'] ?? ResourceBooking::HELD,
            'hold_days' => $data['hold_days'] ?? null,
            'layout' => $layout,
            'sells_seats' => (bool) ($data['sells_seats'] ?? false),
        ], (string) $admin->id);

        return response()->json(['success' => true, 'data' => $this->presenter->detail($this->fresh($booking), $admin)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $admin = $this->admin($request);
        $booking = $this->find($id);
        $this->access->assertView($admin, $booking);

        return response()->json(['success' => true, 'data' => $this->presenter->detail($booking, $admin)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $admin = $this->admin($request);
        $booking = $this->find($id);
        $this->access->assertEdit($admin, $booking);
        $this->access->assertOpen($booking);

        $data = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:160'],
            'sells_seats' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('title', $data)) {
            $booking->update(['title' => $data['title']]);
        }

        if (array_key_exists('sells_seats', $data) && $booking->plan !== null) {
            $booking->plan->update(['sells_seats' => $data['sells_seats']]);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->detail($this->fresh($booking), $admin)]);
    }

    public function confirm(Request $request, string $id): JsonResponse
    {
        return $this->change($request, $id, fn (ResourceBooking $b) => $this->states->confirm($b));
    }

    public function extendHold(Request $request, string $id): JsonResponse
    {
        $days = (int) $request->validate(['days' => ['required', 'integer', 'min:1', 'max:365']])['days'];

        return $this->change($request, $id, fn (ResourceBooking $b) => $this->states->extendHold($b, $days));
    }

    public function release(Request $request, string $id): JsonResponse
    {
        return $this->change($request, $id, fn (ResourceBooking $b) => $this->states->release($b, 'manual'));
    }

    public function savePlan(Request $request, string $id): JsonResponse
    {
        $admin = $this->admin($request);
        $booking = $this->find($id);
        $this->access->assertEdit($admin, $booking);
        $this->access->assertOpen($booking);

        if ($booking->plan === null) {
            throw new EventConflictException(__('plans.not_a_space'), 'no_plan');
        }

        $data = $request->validate([
            'base_version' => ['required', 'integer', 'min:0'],
            'document' => ['required', 'array'],
            'structure_version' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'unseat_confirmed' => ['sometimes', 'boolean'],
        ]);

        $this->plans->saveEvent(
            $booking->plan,
            (int) $data['base_version'],
            $request->input('document'),
            isset($data['structure_version']) ? (int) $data['structure_version'] : null,
            (bool) ($data['unseat_confirmed'] ?? false),
            (string) $admin->id,
        );

        return response()->json(['success' => true, 'data' => $this->presenter->detail($this->fresh($booking), $admin)]);
    }

    /**
     * This event's override of its pipeline's portal modules (root docs/30
     * §3.2): an object with any of the keys, or `null` (or `{}`) to go back
     * to the pipeline's.
     */
    public function portalModules(Request $request, string $id): JsonResponse
    {
        $admin = $this->admin($request);
        $booking = $this->find($id);
        $this->access->assertEdit($admin, $booking);
        $this->access->assertOpen($booking);

        $body = $request->json()->all();
        validator(is_array($body) ? $body : [], PortalModules::rules(''))->validate();
        $override = PortalModules::clean($body);

        $booking->portal_modules = $override === [] ? null : $override;
        $booking->save();

        return response()->json(['success' => true, 'data' => $this->presenter->detail($this->fresh($booking), $admin)]);
    }

    /** @param callable(ResourceBooking): ResourceBooking $change */
    private function change(Request $request, string $id, callable $change): JsonResponse
    {
        $admin = $this->admin($request);
        $booking = $this->find($id);
        $this->access->assertEdit($admin, $booking);

        $change($booking);

        return response()->json(['success' => true, 'data' => $this->presenter->detail($this->fresh($booking), $admin)]);
    }

    private function find(string $id): ResourceBooking
    {
        return ResourceBooking::with(['resource', 'deal.pipeline', 'plan'])->findOrFail($id);
    }

    private function fresh(ResourceBooking $booking): ResourceBooking
    {
        return $this->find((string) $booking->id);
    }

    private function admin(Request $request): Admin
    {
        return $request->user();
    }
}
