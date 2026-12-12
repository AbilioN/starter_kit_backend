<?php

namespace App\Http\Controllers\Api\Admin\Events;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Events\EventAccess;
use App\Application\Plans\PlanStore;
use App\Application\Portal\PortalModules;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\Plans\PlanOwner;
use App\Models\Admin;
use App\Models\EventGuest;
use App\Models\EventPlan;
use App\Models\ResourceBooking;
use App\Models\SeatAssignment;
use App\Models\SeatSale;
use App\Models\SeatSaleLine;

/**
 * How an event reads, for one person (root docs/28 §3.2, §9, §14).
 *
 * A booking the person may not see still shows its dates, its resource and
 * its state — the date IS taken — with everything else blanked and `masked`
 * set, the same stance as the Phase 2 list. Guests' allergy notes only reach
 * people who may edit the event; a buyer's name only people who may read
 * that contact.
 */
class EventPresenter
{
    public function __construct(
        private EventAccess $access,
        private PlanStore $store,
        private FieldViewerFactory $viewers,
        private ProjectCustomFieldsUseCase $fields,
    ) {}

    /** @return array<string, mixed> */
    public function row(ResourceBooking $booking, Admin $admin): array
    {
        $row = [
            'id' => (string) $booking->id,
            'resource' => ['id' => (string) $booking->resource_id, 'name' => $booking->resource?->name],
            'starts_at' => $booking->starts_at->toIso8601String(),
            'ends_at' => $booking->ends_at->toIso8601String(),
            'state' => $booking->effectiveState(),
            'hold_expires_at' => $booking->state === ResourceBooking::HELD ? $booking->hold_expires_at?->toIso8601String() : null,
        ];

        if (! $this->access->canView($admin, $booking)) {
            return $row + ['title' => null, 'deal' => null, 'own_event' => null, 'plan' => null, 'masked' => true];
        }

        $plan = $booking->plan;

        return $row + [
            'title' => $booking->title,
            'deal' => $booking->deal_id === null ? null : ['id' => (string) $booking->deal_id, 'title' => $booking->deal?->title],
            'own_event' => $booking->deal_id === null,
            'release_reason' => $booking->release_reason,
            'plan' => $plan === null ? null : [
                'id' => (string) $plan->id,
                'capacity_seated' => $plan->capacity_seated,
                'capacity_standing' => $plan->capacity_standing,
                'extras_total' => (string) $plan->extras_total,
                'sells_seats' => $plan->sells_seats,
                'currency' => $plan->currency,
                'guest_count' => $plan->guest_count,
                'seated_count' => $plan->seated_count,
                'sold_count' => $plan->sold_count,
            ],
            'created_at' => $booking->created_at?->toIso8601String(),
            'masked' => false,
        ];
    }

    /** @return array<string, mixed> the event screen: plan, room, seats, guests, prices, sales */
    public function detail(ResourceBooking $booking, Admin $admin): array
    {
        $row = $this->row($booking, $admin);
        $canEdit = $this->access->canEdit($admin, $booking);
        $canSell = $this->access->canSell($admin, $booking);
        $row['can'] = ['edit' => $canEdit, 'sell' => $canSell];

        // What the client gets in the portal (root docs/30 §3.2): this
        // event's own override, the pipeline's setting, and the result.
        $row['portal_modules'] = [
            'override' => $booking->portal_modules === null ? null : (object) PortalModules::clean($booking->portal_modules),
            'pipeline' => PortalModules::ofPipeline($booking->deal?->pipeline),
            'effective' => PortalModules::for($booking)->toArray(),
        ];

        $plan = $booking->plan;

        if ($plan === null) {
            return $row;
        }

        $structure = $this->store->structure($booking->resource);
        $latest = $this->store->latest(PlanOwner::EVENT, (string) $plan->id);

        $row['plan'] += [
            'current_version' => $plan->current_version,
            'structure_version' => $plan->structure_version,
            'stale' => $plan->current_version > 0 && $plan->structure_version < $structure['version'],
            'source_layout_id' => $plan->source_layout_id,
            'source_layout_version' => $plan->source_layout_version,
            'document' => $latest === null
                ? PlanOwner::emptyDocument((int) $structure['document']['bounds']['w'], (int) $structure['document']['bounds']['h'])
                : PlanStore::withObjects($latest->document),
            'summary' => PlanStore::summaryWithObjects($latest?->summary),
            'updated_by' => $this->store->author($latest?->created_by_admin_id),
        ];
        $row['structure'] = ['version' => $structure['version'], 'document' => $structure['document']];

        $guests = $plan->guests()->with('assignment')->get();
        $names = $guests->pluck('name', 'id');

        $row['seats'] = (object) SeatAssignment::where('event_plan_id', $plan->id)->get()
            ->mapWithKeys(fn (SeatAssignment $a) => [$a->seat_id => array_filter([
                'guest_id' => $a->guest_id === null ? null : (string) $a->guest_id,
                'guest_name' => $a->guest_id === null ? null : $names[(string) $a->guest_id] ?? null,
                'sale_id' => $a->sale_id === null ? null : (string) $a->sale_id,
            ], fn ($v) => $v !== null)])
            ->all();

        $row['guests'] = $guests->map(fn (EventGuest $g) => $this->guest($g, $canEdit))->values()->all();
        $row['prices'] = $plan->prices->map(fn ($p) => ['section' => $p->section, 'price' => (string) $p->price])->values()->all();
        $row['sales'] = $canSell || $canEdit
            ? $plan->sales()->with(['lines', 'contact'])->get()->map(fn (SeatSale $s) => $this->sale($s, $admin))->values()->all()
            : [];

        return $row;
    }

    /** @return array<string, mixed> */
    public function guest(EventGuest $guest, bool $canEdit): array
    {
        $row = [
            'id' => (string) $guest->id,
            'name' => $guest->name,
            'group_label' => $guest->group_label,
            'tags' => $guest->tags ?? [],
            'rsvp' => $guest->rsvp,
            'contact_id' => $guest->contact_id,
            'seat_id' => $guest->assignment?->seat_id,
        ];

        if ($canEdit) {
            $row['allergy_note'] = $guest->allergy_note;
        }

        return $row;
    }

    /** @return array<string, mixed> */
    public function sale(SeatSale $sale, Admin $admin): array
    {
        $contact = $sale->contact;
        $readable = $contact !== null && $this->fields->readable('contacts', $contact, $this->viewers->forAdmin($admin));

        return [
            'id' => (string) $sale->id,
            'event_plan_id' => (string) $sale->event_plan_id,
            'contact' => $readable ? ['id' => (string) $contact->id, 'name' => $contact->name] : null,
            'contact_masked' => ! $readable,
            'seat_count' => $sale->seat_count,
            'total' => (string) $sale->total,
            'currency' => $sale->currency,
            'payment_state' => $sale->payment_state,
            'paid_at' => $sale->paid_at?->toIso8601String(),
            'cancelled_at' => $sale->cancelled_at?->toIso8601String(),
            'note' => $sale->note,
            'created_at' => $sale->created_at?->toIso8601String(),
            'lines' => $sale->lines->map(fn (SeatSaleLine $l) => [
                'seat_id' => $l->seat_id,
                'seat_label' => $l->seat_label,
                'section' => $l->section,
                'price' => (string) $l->price,
            ])->values()->all(),
        ];
    }
}
