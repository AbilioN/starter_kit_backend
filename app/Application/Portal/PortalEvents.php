<?php

namespace App\Application\Portal;

use App\Application\Menus\EventMenus;
use App\Application\Plans\PlanStore;
use App\Domain\Platform\PlatformRequestException;
use App\Domain\Plans\PlanOwner;
use App\Models\Deal;
use App\Models\EventGuest;
use App\Models\EventPlan;
use App\Models\ResourceBooking;
use App\Models\SeatAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * A client's events, and how they read in the portal (root docs/29 §5.7).
 *
 * **Self-scoped.** A client reaches only bookings made for deals whose
 * contact is theirs; anything else is a 404, never a 403, so ids cannot be
 * probed. A deleted deal's events are gone from here too.
 *
 * **A sold seat is `{ taken: true }`.** It never names the buyer — nor the
 * holder the box office wrote on it: such a guest is the box office's, not
 * the client's, so they are left out of the guest list and cannot be edited
 * or moved from the portal.
 */
class PortalEvents
{
    public function __construct(
        private PlanStore $store,
        private EventMenus $menus,
    ) {}

    /** @return Builder<ResourceBooking> */
    public function query(PortalClient $client): Builder
    {
        return ResourceBooking::query()
            ->with(['resource', 'plan', 'deal.pipeline'])
            ->whereIn('deal_id', Deal::query()->select('id')->where('contact_id', $client->contact->id));
    }

    /** Held and confirmed only — a released booking is history. */
    public function list(PortalClient $client): Collection
    {
        return $this->query($client)->blocking()->orderBy('starts_at')->get();
    }

    public function find(PortalClient $client, string $id): ResourceBooking
    {
        return $this->query($client)->whereKey($id)->first() ?? throw (new ModelNotFoundException)->setModel(ResourceBooking::class, [$id]);
    }

    /** A guest of one of this client's events, never the box office's. */
    public function findGuest(PortalClient $client, string $id): EventGuest
    {
        $guest = EventGuest::query()
            ->with(['assignment', 'plan.booking.resource'])
            ->whereKey($id)
            ->whereIn('event_plan_id', EventPlan::query()->select('id')->whereIn('booking_id', $this->query($client)->select('id')))
            ->first();

        if ($guest === null || $guest->assignment?->sale_id !== null) {
            throw (new ModelNotFoundException)->setModel(EventGuest::class, [$id]);
        }

        return $guest;
    }

    /**
     * Kept as docs/29 built it, for the clients that draw their tabs from
     * it; a module that is off reads as not allowed.
     *
     * @return array<string, bool>
     */
    public function can(ResourceBooking $booking): array
    {
        $open = $booking->plan !== null && $booking->effectiveState() !== ResourceBooking::RELEASED;
        $modules = PortalModules::for($booking);

        return [
            'guests' => $open && $modules->guests,
            'seat' => $open && $modules->seating,
            'rearrange' => $open && (bool) $booking->resource?->customer_can_rearrange,
        ];
    }

    /**
     * The client's tabs for this event (root docs/30 §3.3): only the modules
     * that are on, in this order. The plan, the guests and the seating need
     * the event to have a plan; the menu does not.
     *
     * @return array<int, array<string, mixed>>
     */
    public function modules(ResourceBooking $booking): array
    {
        $on = PortalModules::for($booking);
        $open = $booking->effectiveState() !== ResourceBooking::RELEASED;
        $modules = [];

        if ($booking->plan !== null) {
            $modules[] = ['type' => 'plan', 'editable' => $open && (bool) $booking->resource?->customer_can_rearrange];

            if ($on->guests) {
                $modules[] = ['type' => 'guests', 'editable' => $open];
            }

            if ($on->seating) {
                $modules[] = ['type' => 'seating', 'editable' => $open];
            }
        }

        if ($on->menu) {
            $menu = $this->menus->read($booking);

            $modules[] = [
                'type' => 'menu',
                'editable' => $open && ! $this->menus->lockedForClient($booking, $menu),
                'state' => $menu->state,
                'closes_at' => $this->menus->closesAt($booking, $menu)->toIso8601String(),
            ];
        }

        // Simulated payments (root docs/31 §4.3): after the menu, no plan needed.
        if ($on->payments) {
            $modules[] = ['type' => 'payments', 'editable' => $open];
        }

        return $modules;
    }

    /** 403 `module_off` when this event does not give the client that function. */
    public function assertModule(ResourceBooking $booking, string $module): void
    {
        $on = PortalModules::for($booking);

        $enabled = match ($module) {
            'guests' => $on->guests,
            'seating' => $on->seating,
            'menu' => $on->menu,
            'payments' => $on->payments,
        };

        if (! $enabled) {
            throw new PlatformRequestException('module_off', 403);
        }
    }

    /** @return array<string, mixed> */
    public function row(ResourceBooking $booking): array
    {
        $guests = $booking->plan === null ? null : $this->guests($booking->plan);

        return [
            'id' => (string) $booking->id,
            'title' => $booking->title,
            'resource' => ['name' => $booking->resource?->name],
            'starts_at' => $booking->starts_at->toIso8601String(),
            'ends_at' => $booking->ends_at->toIso8601String(),
            'state' => $booking->effectiveState(),
            'hold_expires_at' => $booking->state === ResourceBooking::HELD ? $booking->hold_expires_at?->toIso8601String() : null,
            'capacity_seated' => $booking->plan?->capacity_seated,
            'guest_count' => $guests?->count() ?? 0,
            'seated_count' => $guests?->filter(fn (EventGuest $g) => $g->assignment !== null)->count() ?? 0,
        ];
    }

    /** @return array<string, mixed> */
    public function detail(ResourceBooking $booking): array
    {
        $row = $this->row($booking) + ['can' => $this->can($booking), 'modules' => $this->modules($booking)];
        $plan = $booking->plan;
        $on = PortalModules::for($booking);

        if ($plan === null) {
            return $row + ['structure' => null, 'plan' => null, 'seats' => (object) [], 'guests' => []];
        }

        $structure = $this->store->structure($booking->resource);
        $latest = $this->store->latest(PlanOwner::EVENT, (string) $plan->id);
        $guests = $this->guests($plan);
        $names = $guests->pluck('name', 'id');

        $seats = SeatAssignment::query()->where('event_plan_id', $plan->id)->get()
            ->mapWithKeys(fn (SeatAssignment $a) => [$a->seat_id => $a->sale_id !== null
                ? ['taken' => true]
                : array_filter([
                    'guest_id' => $a->guest_id === null ? null : (string) $a->guest_id,
                    'guest_name' => $a->guest_id === null ? null : $names[(string) $a->guest_id] ?? null,
                ], fn ($v) => $v !== null)])
            ->filter(fn (array $seat) => $seat !== [])
            ->all();

        return $row + [
            'structure' => ['version' => $structure['version'], 'document' => $structure['document']],
            'plan' => [
                'version' => (int) $plan->current_version,
                'structure_version' => (int) $plan->structure_version,
                'document' => $latest === null
                    ? PlanOwner::emptyDocument((int) $structure['document']['bounds']['w'], (int) $structure['document']['bounds']['h'])
                    : PlanStore::withObjects($latest->document),
                'summary' => PlanStore::summaryWithObjects($latest?->summary),
                'extras_total' => (string) $plan->extras_total,
                'currency' => $plan->currency,
                'sells_seats' => (bool) $plan->sells_seats,
            ],
            // What an off module would show is left out (root docs/30 §3.3).
            'seats' => (object) ($on->seating ? $seats : []),
            'guests' => $on->guests
                ? $guests->map(fn (EventGuest $g) => $this->guest($g, $on->seating))->values()->all()
                : [],
        ];
    }

    /** @return array<string, mixed> */
    public function guest(EventGuest $guest, bool $withSeat = true): array
    {
        return [
            'id' => (string) $guest->id,
            'name' => $guest->name,
            'group_label' => $guest->group_label,
            'tags' => $guest->tags ?? [],
            'allergy_note' => $guest->allergy_note,
            'rsvp' => $guest->rsvp,
            'seat_id' => $withSeat ? $guest->assignment?->seat_id : null,
        ];
    }

    /** The client's own guests: everyone but the holders the box office named on sold seats. */
    private function guests(EventPlan $plan): Collection
    {
        return $plan->guests()->with('assignment')->get()
            ->reject(fn (EventGuest $g) => $g->assignment?->sale_id !== null)
            ->values();
    }
}
