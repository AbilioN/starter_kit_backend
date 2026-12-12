<?php

namespace App\Http\Controllers\Api\Portal;

use App\Application\Events\EventAccess;
use App\Application\Plans\PlanStore;
use App\Application\Portal\PortalClient;
use App\Application\Portal\PortalEvents;
use App\Application\UseCases\Plans\SavePlanDocumentUseCase;
use App\Domain\Exceptions\EventConflictException;
use App\Domain\Platform\PlatformRequestException;
use App\Domain\Plans\PlanOwner;
use App\Http\Controllers\Controller;
use App\Models\EventPlan;
use App\Models\ResourceBooking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A client's events and, on an adaptable space, their plan
 * (root docs/29 §5.5, §5.7).
 *
 * Saving goes through the panel's own SavePlanDocumentUseCase::saveEvent —
 * the same normaliser, layers and 409s (`sold_seat`, `unseat_required`, a
 * version conflict) — never a second copy of those rules. The portal adds
 * two of its own: the space must be marked adaptable, and only the furniture
 * is the client's to change — the coordinator's annotations are kept as
 * they are, whatever the client sends.
 */
class PortalEventController extends Controller
{
    public function __construct(
        private PortalEvents $events,
        private EventAccess $access,
        private SavePlanDocumentUseCase $plans,
        private PlanStore $store,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(
            $this->events->list($this->client($request))->map(fn (ResourceBooking $b) => $this->events->row($b))->values()
        );
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json($this->events->detail($this->events->find($this->client($request), $id)));
    }

    public function savePlan(Request $request, string $id): JsonResponse
    {
        $booking = $this->events->find($this->client($request), $id);
        $this->access->assertOpen($booking);

        if ($booking->plan === null) {
            throw new EventConflictException(__('plans.not_a_space'), 'no_plan');
        }

        if (! $this->events->can($booking)['rearrange']) {
            throw new PlatformRequestException('not_adaptable', 403);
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
            $this->keepAnnotations($booking->plan, (array) $request->input('document')),
            isset($data['structure_version']) ? (int) $data['structure_version'] : null,
            (bool) ($data['unseat_confirmed'] ?? false),
            null,
        );

        return response()->json($this->events->detail($this->events->find($this->client($request), $id)));
    }

    /**
     * The furniture is what the client sends; the annotations are what the
     * current version has. An icon an annotation draws is kept under its
     * key, so a client cannot repaint the coordinator's markers either.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private function keepAnnotations(EventPlan $plan, array $document): array
    {
        $current = $this->store->latest(PlanOwner::EVENT, (string) $plan->id)?->document ?? [];

        $annotations = array_values(array_filter(
            (array) ($current['elements'] ?? []),
            fn ($element) => is_array($element) && ($element['layer'] ?? null) === 'annotation',
        ));

        $furniture = array_values(array_filter(
            is_array($document['elements'] ?? null) ? $document['elements'] : [],
            fn ($element) => ! is_array($element) || ($element['layer'] ?? null) !== 'annotation',
        ));

        $document['elements'] = [...$furniture, ...$annotations];
        $document['icons'] = array_merge(
            is_array($document['icons'] ?? null) ? $document['icons'] : [],
            (array) ($current['icons'] ?? []),
        );

        return $document;
    }

    private function client(Request $request): PortalClient
    {
        return $request->attributes->get(PortalClient::class);
    }
}
