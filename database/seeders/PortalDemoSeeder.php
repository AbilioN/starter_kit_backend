<?php

namespace Database\Seeders;

use App\Application\Events\EventSeats;
use App\Application\Menus\EventMenus;
use App\Application\Plans\PlanCatalogue;
use App\Application\Platform\ConnectedTenant;
use App\Application\UseCases\Crm\MoveDealToStageUseCase;
use App\Application\UseCases\Crm\SavePipelineUseCase;
use App\Application\UseCases\Events\BookResourceUseCase;
use App\Application\UseCases\Events\ChangeBookingStateUseCase;
use App\Application\UseCases\Events\SeatGuestsUseCase;
use App\Application\UseCases\Menus\ChangeEventMenuUseCase;
use App\Application\UseCases\Menus\SaveMenuUseCase;
use App\Application\UseCases\Payments\ManageChargesUseCase;
use App\Application\UseCases\Plans\SavePlanDocumentUseCase;
use App\Application\UseCases\Platform\PublicProfileUseCase;
use App\Application\UseCases\Platform\ReceiveInquiryUseCase;
use App\Application\UseCases\Proposals\ManageProposalsUseCase;
use App\Application\UseCases\Proposals\SendProposalUseCase;
use App\Domain\Exceptions\EventConflictException;
use App\Domain\Plans\PlanGenerators;
use App\Helpers\Settings;
use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\EventGuest;
use App\Models\EventMenu;
use App\Models\EventPlan;
use App\Models\Menu;
use App\Models\PaymentCharge;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Proposal;
use App\Models\ProposalLine;
use App\Models\Resource;
use App\Models\ResourceBooking;
use App\Models\SeatAssignment;
use App\Models\SpaceLayout;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Portal customers to try the portal with, so nobody creates them by hand
 * (root docs/29). The CRM half of a pair: `npm run db:seed` in
 * starter_kit_platform makes the accounts (password `password123`) and
 * their links, and the two sides meet on FIXED ids — the account ids below
 * are the contacts' `platform_account_id`, and the contact ids are the
 * links' `contact_ref`. Change one side, change the other.
 *
 * - **tenant-a, the showcase**: Ana is a client. Her deal enters a stage
 *   that grants the portal (the match), and her wedding is confirmed in an
 *   adaptable hall, with guests (half seated), a draft menu to finish and a
 *   payment plan whose deposit is paid.
 * - **tenant-b, interested**: Bruno wrote from the directory. His contact
 *   and deal are what an inquiry makes.
 * - Carla (novo@demo.test) has no CRM data anywhere: she sees the directory.
 *
 * Everything goes through the use cases the panel and the platform use, so
 * the outbox holds what the real flows write (`profile.published`,
 * `relationship.became_client`).
 *
 * **Idempotent.** Each piece is found by its fixed id or its name and kept
 * when it exists; only the profile and the pipeline's portal modules are
 * written again on every run. Re-running never duplicates, and never
 * touches anything else in the tenant.
 */
class PortalDemoSeeder extends Seeder
{
    public const ANA_ACCOUNT = 'd0000000-0000-4000-8000-000000000001';

    public const BRUNO_ACCOUNT = 'd0000000-0000-4000-8000-000000000002';

    public const CARLA_ACCOUNT = 'd0000000-0000-4000-8000-000000000003';

    public const ANA_CONTACT = 'c0000000-0000-4000-8000-0000000000a1';

    public const BRUNO_CONTACT = 'c0000000-0000-4000-8000-0000000000b2';

    /** Which tenant plays which part. */
    public const TENANTS = ['tenant-a' => 'client', 'tenant-b' => 'interested'];

    public const DEAL_TITLE = 'Casamento Ana & Rui';

    public const SPACE_NAME = 'Salão Principal';

    public const LAYOUT_NAME = 'Banquete (8 mesas de 10)';

    public const DEPOSIT_REFERENCE = 'TRF-DEMO-1';

    /** The room: 30 × 20 m, in the plans' centimetres. */
    private const ROOM_W = 3000;

    private const ROOM_H = 2000;

    /** Runs the part of the tenant the connection points at. */
    public function run(): void
    {
        // The same guard as the command: `db:seed --class` must not be a way round it.
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->error('PortalDemoSeeder only runs in the local and testing environments.');

            return;
        }

        $subdomain = app(ConnectedTenant::class)->get()?->subdomain;

        match (self::TENANTS[$subdomain] ?? null) {
            'client' => $this->client(),
            'interested' => $this->interested(),
            default => $this->command?->warn("  [{$subdomain}] not a portal demo tenant (".implode(', ', array_keys(self::TENANTS)).'); nothing done.'),
        };
    }

    /**
     * tenant-a: Ana, a client with a confirmed wedding.
     *
     * @return array<string, mixed> what was seeded, for the command's summary
     */
    public function client(): array
    {
        return DB::transaction(function () {
            $owner = $this->owner();

            $this->publish('venues', 'Lisboa', 'Quinta à beira-rio para casamentos e eventos, com um salão de 600 m² para até 80 convidados sentados, jardim e cozinha própria.');

            $pipeline = $this->defaultPipeline();
            app(SavePipelineUseCase::class)->updatePipeline($pipeline, [
                'portal_modules' => ['guests' => true, 'seating' => true, 'menu' => true, 'payments' => true],
            ]);
            $granting = $this->grantingStage($pipeline);

            $contact = $this->contact(self::ANA_CONTACT, self::ANA_ACCOUNT, 'Ana Cliente', 'cliente@demo.test', 'manual', $owner);
            $deal = $this->weddingDeal($contact, $pipeline, $owner);

            // The match: entering a stage that grants the portal makes the
            // tenant user and writes `relationship.became_client`.
            app(MoveDealToStageUseCase::class)->execute($deal, $granting);
            $contact->refresh();

            [$space, $layout] = $this->hall($owner);
            $booking = $this->event($space, $layout, $deal, $owner);
            $plan = $booking->plan()->firstOrFail();

            $guests = $this->guests($plan);
            $this->seat($plan, $guests);

            [$classic, , $kids] = $this->menus();
            $menu = $this->draftMenu($booking, $classic, $kids);

            $charges = $this->charges($booking, $owner);

            $plan->refresh();

            return [
                'contact' => (string) $contact->id,
                'is_client' => $contact->hasPortalAccess(),
                'deal' => $deal->title,
                'stage' => $granting->name,
                'space' => $space->name,
                'event_date' => $booking->starts_at->toDateString(),
                'event_state' => $booking->state,
                'guests' => (int) $plan->guest_count,
                'seated' => (int) $plan->seated_count,
                'menu_state' => $menu->state,
                'menu_closes_on' => app(EventMenus::class)->closesAt($booking, $menu)->toDateString(),
                'charges' => $charges,
            ];
        });
    }

    /**
     * tenant-b: Bruno, who asked about the venue from the directory.
     *
     * @return array<string, mixed>
     */
    public function interested(): array
    {
        return DB::transaction(function () {
            $this->publish('venues', 'Porto', 'Espaço para eventos de empresa e celebrações no centro do Porto, com sala modular e catering.');

            $contact = $this->contact(self::BRUNO_CONTACT, self::BRUNO_ACCOUNT, 'Bruno Interessado', 'interessado@demo.test', 'platform', null);

            $deal = Deal::query()->where('contact_id', $contact->id)->where('source', 'platform')->orderBy('created_at')->first();

            if ($deal === null) {
                // What the platform's POST /inquiries does: a deal at the
                // default pipeline's entry stage and the message on it.
                $refs = app(ReceiveInquiryUseCase::class)->execute(self::BRUNO_ACCOUNT, [
                    'name' => $contact->name,
                    'email' => $contact->email,
                    'locale' => 'pt',
                    'message' => 'Olá! Estamos a organizar um jantar de empresa para cerca de 80 pessoas em março '
                        .'e gostaríamos de saber a disponibilidade e os preços do vosso espaço. Obrigado, Bruno.',
                ]);
                $deal = Deal::query()->findOrFail($refs['deal_ref']);
            }

            $proposal = $this->proposal($deal->refresh(), $this->owner());
            $deal->refresh();

            return [
                'contact' => (string) $contact->id,
                'is_client' => $contact->refresh()->hasPortalAccess(),
                'deal' => $deal->title,
                'stage' => $deal->stage?->name,
                'proposal' => $proposal === null ? null : [
                    'number' => $proposal->number.' v'.$proposal->version,
                    'state' => $proposal->effectiveState(),
                    'total' => $proposal->total.' '.$proposal->currency,
                    'valid_until' => $proposal->valid_until->toDateString(),
                    'event_date' => $proposal->starts_on?->toDateString(),
                ],
            ];
        });
    }

    // -------------------------------------------------------------- proposal

    /**
     * tenant-b: the proposal waiting for Bruno (root docs/32): the hall for a
     * date in March, the classic menu per guest, the default payment terms —
     * SENT, so the portal shows a prospect's flow.
     *
     * Idempotent: an open or accepted proposal is left alone; a draft is
     * sent; an expired, declined or withdrawn one gets a new version, sent.
     */
    private function proposal(Deal $deal, Admin $owner): ?Proposal
    {
        $latest = Proposal::query()->where('deal_id', $deal->id)->orderByDesc('version')->orderByDesc('created_at')->first();

        if ($latest !== null && in_array($latest->effectiveState(), [Proposal::SENT, Proposal::ACCEPTED], true)) {
            return $latest;
        }

        $manage = app(ManageProposalsUseCase::class);

        if ($latest === null) {
            [$space] = $this->hall($owner);
            [$classic] = $this->menus();
            $date = $this->freeFriday($space, $deal);

            $latest = $manage->create($deal, [
                'title' => 'Jantar de empresa — '.self::SPACE_NAME,
                'resource_id' => (string) $space->id,
                'starts_on' => $date,
                'guests_estimate' => 80,
            ], $owner);

            $latest = $manage->update($latest, [
                'tax_rate' => '23.00',
                'lines' => [
                    ['kind' => ProposalLine::SPACE, 'ref' => (string) $space->id, 'description' => 'Aluguer do '.self::SPACE_NAME.' (noite)', 'quantity' => 1, 'unit_price' => '1800.00'],
                    ['kind' => ProposalLine::MENU, 'ref' => (string) $classic->id, 'description' => 'Menu Clássico (por pessoa)', 'per_guest' => true, 'unit_price' => (string) $classic->price_per_person],
                    ['kind' => ProposalLine::EXTRA, 'description' => 'Som e iluminação', 'quantity' => 1, 'unit_price' => '350.00'],
                    ['kind' => ProposalLine::DISCOUNT, 'description' => 'Desconto de reserva antecipada', 'unit_price' => '200.00'],
                ],
            ]);
        } elseif ($latest->state !== Proposal::DRAFT) {
            $latest = $manage->newVersion($latest, $owner);
        }

        return app(SendProposalUseCase::class)->execute($latest, $owner);
    }

    /** The first Friday from next March on with the hall free, for a dinner. */
    private function freeFriday(Resource $space, Deal $deal): string
    {
        $day = CarbonImmutable::create(Proposal::today()->year + 1, 3, 1)->startOfDay();

        while (! $day->isFriday()) {
            $day = $day->addDay();
        }

        for ($i = 0; $i < 52; $i++, $day = $day->addWeek()) {
            $taken = ResourceBooking::query()
                ->where('resource_id', $space->id)
                ->where('starts_at', '<', $day->addDay())
                ->where('ends_at', '>', $day)
                ->get()
                ->contains(fn (ResourceBooking $b) => $b->effectiveState() !== ResourceBooking::RELEASED && (string) $b->deal_id !== (string) $deal->id);

            if (! $taken) {
                return $day->toDateString();
            }
        }

        throw new RuntimeException('No free Friday for the demo proposal in the coming year.');
    }

    // ---------------------------------------------------------------- people

    /** The administrator the staff-side steps act as: the tenant owner, else the oldest active admin. */
    private function owner(): Admin
    {
        return Admin::query()->where('is_tenant_owner', true)->where('is_active', true)->orderBy('created_at')->first()
            ?? Admin::query()->where('is_active', true)->orderBy('created_at')->first()
            ?? throw new RuntimeException('The portal demo needs an active administrator in this tenant.');
    }

    /** The contact with its fixed id, linked to its platform account (what the platform's link records). */
    private function contact(string $id, string $account, string $name, string $email, string $source, ?Admin $owner): Contact
    {
        $holder = Contact::withTrashed()->where('platform_account_id', $account)->where('id', '!=', $id)->first();

        if ($holder !== null) {
            throw new RuntimeException("Platform account {$account} is already linked to another contact ({$holder->id}, {$holder->name}). End or remove that link first.");
        }

        $contact = Contact::withTrashed()->find($id);

        if ($contact === null) {
            $contact = new Contact([
                'source' => $source,
                'assigned_admin_id' => $owner?->id,
                'created_by_admin_id' => $owner?->id,
                'consent_given_at' => now(),
                'consent_source' => 'platform',
            ]);
            $contact->id = $id;
        } elseif ($contact->trashed()) {
            $contact->restore();
        }

        $contact->fill(['name' => $name, 'email' => $email, 'locale' => 'pt']);
        $contact->platform_account_id = $account;

        if (! $contact->exists || $contact->isDirty()) {
            $contact->save();
        }

        return $contact;
    }

    private function weddingDeal(Contact $contact, Pipeline $pipeline, Admin $owner): Deal
    {
        $deal = Deal::withTrashed()->where('contact_id', $contact->id)->where('title', self::DEAL_TITLE)->first();

        if ($deal !== null) {
            $deal->trashed() && $deal->restore();

            return $deal;
        }

        // As the deal form does: created at the pipeline's entry stage, then
        // moved on like any deal.
        return Deal::create([
            'contact_id' => $contact->id,
            'title' => self::DEAL_TITLE,
            'value' => '9000.00',
            'currency' => (string) Settings::get('crm.currency', 'EUR'),
            'assigned_admin_id' => $owner->id,
            'created_by_admin_id' => $owner->id,
            'source' => 'manual',
            ...app(MoveDealToStageUseCase::class)->initialState(
                $pipeline->entryStage() ?? throw new RuntimeException('The default pipeline has no active stage.'),
            ),
        ]);
    }

    // -------------------------------------------------------------- pipeline

    private function defaultPipeline(): Pipeline
    {
        return Pipeline::query()->where('is_default', true)->where('is_active', true)->first()
            ?? throw new RuntimeException('The tenant has no active default pipeline.');
    }

    /** An active stage that grants the portal; the "won" stage is made one when there is none. */
    private function grantingStage(Pipeline $pipeline): PipelineStage
    {
        $stages = PipelineStage::query()->where('pipeline_id', $pipeline->id)->where('is_active', true)->orderBy('position')->get();

        $granting = $stages->firstWhere('grants_portal', true);

        if ($granting !== null) {
            return $granting;
        }

        $won = $stages->firstWhere('outcome', PipelineStage::WON)
            ?? throw new RuntimeException('The default pipeline has no stage that grants the portal and no "won" stage to make one.');

        return app(SavePipelineUseCase::class)->updateStage($won, ['grants_portal' => true]);
    }

    private function publish(string $kind, string $city, string $description): void
    {
        $profiles = app(PublicProfileUseCase::class);

        // Every run publishes: the platform's directory is filled only by
        // `profile.published`, so a platform database seeded afresh still
        // gets its businesses.
        $profiles->save([
            'listed' => true,
            'name' => $profiles->current()['name'],
            'kind' => $kind,
            'city' => $city,
            'description' => $description,
        ], null);
    }

    // ----------------------------------------------------------------- space

    /** @return array{0: resource, 1: SpaceLayout} */
    private function hall(Admin $owner): array
    {
        $plans = app(SavePlanDocumentUseCase::class);

        $space = Resource::query()->where('kind', Resource::SPACE)->where('name', self::SPACE_NAME)->first()
            ?? Resource::create([
                'name' => self::SPACE_NAME,
                'kind' => Resource::SPACE,
                'description' => 'Salão de banquetes com luz natural, pista de dança e acesso direto ao jardim.',
                'position' => (int) Resource::query()->max('position') + 1,
            ]);

        // Adaptable: the client may rearrange the furniture of their event.
        $space->fill(['customer_can_rearrange' => true, 'is_active' => true]);
        $space->isDirty() && $space->save();

        if ((int) $space->structure_version === 0) {
            $plans->saveStructure($space, 0, $this->structure(), $owner->id);
            $space->refresh();
        }

        $layout = SpaceLayout::query()->where('resource_id', $space->id)->where('name', self::LAYOUT_NAME)->first()
            ?? SpaceLayout::create([
                'resource_id' => $space->id,
                'name' => self::LAYOUT_NAME,
                'position' => (int) SpaceLayout::query()->where('resource_id', $space->id)->max('position') + 1,
                'structure_version' => $space->structure_version,
            ]);

        if (! $layout->is_active) {
            $layout->update(['is_active' => true]);
        }

        if ((int) $layout->current_version === 0) {
            $plans->saveLayout($layout, 0, $this->banquet(), null, $owner->id);
        }

        return [$space->refresh(), $layout->refresh()];
    }

    /** @return array<string, mixed> four walls, an entrance and a service door */
    private function structure(): array
    {
        [$w, $h] = [self::ROOM_W, self::ROOM_H];

        return $this->document([
            $this->shape('room_outline', $w / 2, $h / 2, $w, $h, [
                'points' => [[-$w / 2, -$h / 2], [$w / 2, -$h / 2], [$w / 2, $h / 2], [-$w / 2, $h / 2]],
            ]),
            $this->shape('wall', $w / 2, 10, $w, 20, ['points' => [[-$w / 2, 0], [$w / 2, 0]], 'thickness' => 20]),
            $this->shape('wall', $w / 2, $h - 10, $w, 20, ['points' => [[-$w / 2, 0], [$w / 2, 0]], 'thickness' => 20]),
            $this->shape('wall', 10, $h / 2, 20, $h, ['points' => [[0, -$h / 2], [0, $h / 2]], 'thickness' => 20]),
            $this->shape('wall', $w - 10, $h / 2, 20, $h, ['points' => [[0, -$h / 2], [0, $h / 2]], 'thickness' => 20]),
            $this->shape('double_door', $w / 2, $h - 60, 160, 80, ['label' => 'Entrada']),
            $this->shape('door', $w - 65, 400, 90, 90, ['rotation' => 90]),
        ]);
    }

    /** @return array<string, mixed> eight round tables of ten from the generator, a dance floor, a bar and the cake */
    private function banquet(): array
    {
        $catalogue = app(PlanCatalogue::class);
        $table = $catalogue->typeData('round_table_10') ?? throw new RuntimeException('The plan catalogue has no round_table_10.');

        // 4 × 2 tables: each takes 3 m with its chairs, 60 cm apart.
        $tables = app(PlanGenerators::class)->banquet($table, [
            'area' => ['x' => self::ROOM_W / 2, 'y' => 650, 'w' => 1600, 'h' => 800],
            'gap' => 60,
            'start_number' => 1,
        ]);

        return $this->document([
            ...$tables,
            $this->shape('dance_floor', self::ROOM_W / 2, 1450, 600, 500),
            $this->shape('bar', 2550, 1500, 300, 80),
            $this->shape('cake_table', 500, 1450, 90, 90),
        ]);
    }

    /** @param array<int, array<string, mixed>> $elements */
    private function document(array $elements): array
    {
        return [
            'schema' => 1,
            'unit' => 'cm',
            'bounds' => ['w' => self::ROOM_W, 'h' => self::ROOM_H],
            'icons' => [],
            'elements' => $elements,
        ];
    }

    /**
     * An element of a catalogue type, styled as the editor places it.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function shape(string $key, float $x, float $y, float $w, float $h, array $extra = []): array
    {
        $type = app(PlanCatalogue::class)->typeData($key) ?? throw new RuntimeException("The plan catalogue has no {$key}.");

        return array_filter([
            'id' => PlanGenerators::id(),
            'kind' => $type['kind'],
            'layer' => $type['layer'],
            'type' => $type['key'],
            'x' => $x,
            'y' => $y,
            'w' => $w,
            'h' => $h,
            'rotation' => 0,
            'style' => $type['style'],
            ...(array) ($type['defaults'] ?? []),
            ...$extra,
        ], fn ($v) => $v !== null);
    }

    // ----------------------------------------------------------------- event

    /** The wedding: booked from the banquet layout on a Saturday about four months ahead, then confirmed. */
    private function event(Resource $space, SpaceLayout $layout, Deal $deal, Admin $owner): ResourceBooking
    {
        $states = app(ChangeBookingStateUseCase::class);

        $booking = ResourceBooking::query()
            ->where('deal_id', $deal->id)
            ->where('resource_id', $space->id)
            ->where('state', '!=', ResourceBooking::RELEASED)
            ->orderBy('starts_at')
            ->first();

        if ($booking !== null && $booking->effectiveState() === ResourceBooking::RELEASED) {
            $booking = null; // a lapsed hold: book again
        }

        if ($booking === null) {
            $date = CarbonImmutable::now()->addMonths(4)->next(CarbonImmutable::SATURDAY);

            // The first free Saturday from there: someone may have taken it.
            for ($week = 0; $booking === null; $week++) {
                try {
                    $booking = app(BookResourceUseCase::class)->execute($space, $deal, $date, $date->addDay(), [
                        'state' => ResourceBooking::HELD,
                        'layout' => $layout,
                    ], $owner->id);
                } catch (EventConflictException $e) {
                    if ($week >= 12) {
                        throw $e;
                    }

                    $date = $date->addWeek();
                }
            }
        }

        if ($booking->state === ResourceBooking::HELD) {
            $booking = $states->confirm($booking);
        }

        return $booking->fresh(['resource', 'plan']);
    }

    /**
     * Fourteen guests in three groups, added by name when missing.
     *
     * @return array<string, EventGuest> by name
     */
    private function guests(EventPlan $plan): array
    {
        $list = [
            ['name' => 'Maria Silva', 'group_label' => 'Família da noiva', 'rsvp' => 'yes'],
            ['name' => 'José Silva', 'group_label' => 'Família da noiva', 'rsvp' => 'yes'],
            ['name' => 'Inês Silva', 'group_label' => 'Família da noiva', 'rsvp' => 'yes', 'tags' => ['child']],
            ['name' => 'Teresa Costa', 'group_label' => 'Família da noiva', 'rsvp' => 'yes', 'tags' => ['vegetarian']],
            ['name' => 'Manuel Ferreira', 'group_label' => 'Família do noivo', 'rsvp' => 'yes'],
            ['name' => 'Luísa Ferreira', 'group_label' => 'Família do noivo', 'rsvp' => 'yes', 'tags' => ['vegan']],
            ['name' => 'Tomás Ferreira', 'group_label' => 'Família do noivo', 'rsvp' => 'yes', 'tags' => ['child', 'high_chair']],
            ['name' => 'Beatriz Ferreira', 'group_label' => 'Família do noivo', 'rsvp' => 'pending'],
            ['name' => 'João Pereira', 'group_label' => 'Amigos', 'rsvp' => 'yes'],
            ['name' => 'Sofia Martins', 'group_label' => 'Amigos', 'rsvp' => 'yes', 'allergy_note' => 'Alergia a frutos secos.'],
            ['name' => 'Pedro Almeida', 'group_label' => 'Amigos', 'rsvp' => 'pending'],
            ['name' => 'Catarina Rodrigues', 'group_label' => 'Amigos', 'rsvp' => 'yes', 'tags' => ['vegetarian']],
            ['name' => 'Miguel Sousa', 'group_label' => 'Amigos', 'rsvp' => 'no'],
            ['name' => 'Rita Gomes', 'group_label' => 'Amigos', 'rsvp' => 'pending'],
        ];

        $existing = EventGuest::query()->where('event_plan_id', $plan->id)->pluck('name')->all();
        $missing = array_values(array_filter($list, fn (array $g) => ! in_array($g['name'], $existing, true)));

        if ($missing !== []) {
            app(SeatGuestsUseCase::class)->add($plan, $missing);
        }

        return EventGuest::query()->where('event_plan_id', $plan->id)->get()->keyBy('name')->all();
    }

    /**
     * The bride's family at table 1 and the groom's parents at table 2;
     * everyone else is left for the client to seat. A guest already seated,
     * or a seat already taken, is left alone.
     *
     * @param  array<string, EventGuest>  $guests
     */
    private function seat(EventPlan $plan, array $guests): void
    {
        $byTable = [];

        foreach (app(EventSeats::class)->of($plan) as $seatId => $seat) {
            $byTable[(string) $seat['element']][] = $seatId;
        }

        $wanted = [
            '1' => ['Maria Silva', 'José Silva', 'Inês Silva', 'Teresa Costa'],
            '2' => ['Manuel Ferreira', 'Luísa Ferreira', 'Tomás Ferreira'],
        ];

        $taken = SeatAssignment::query()->where('event_plan_id', $plan->id)->whereNotNull('guest_id')->get();
        $seatedGuests = $taken->pluck('guest_id')->map(fn ($id) => (string) $id)->all();
        $takenSeats = $taken->pluck('seat_id')->all();

        foreach ($wanted as $table => $names) {
            foreach ($names as $i => $name) {
                $guest = $guests[$name] ?? null;
                $seatId = $byTable[$table][$i] ?? null;

                if ($guest === null || $seatId === null || in_array((string) $guest->id, $seatedGuests, true) || in_array($seatId, $takenSeats, true)) {
                    continue;
                }

                app(SeatGuestsUseCase::class)->seat($plan, $seatId, $guest);
            }
        }

        $plan->refreshCounts();
    }

    // ----------------------------------------------------------------- menus

    /**
     * Two adult menus and a children's one, in Portuguese and English. A
     * menu already there (found by its Portuguese name) is kept as it is.
     *
     * @return array{0: Menu, 1: Menu, 2: Menu}
     */
    private function menus(): array
    {
        $save = app(SaveMenuUseCase::class);
        $out = [];

        foreach ($this->menuCatalogue() as $data) {
            $out[] = Menu::query()->where('names->pt', $data['names']['pt'])->first()
                ?? $save->create($data);
        }

        return [$out[0]->fresh('groups.options'), $out[1]->fresh('groups.options'), $out[2]->fresh('groups.options')];
    }

    /** @return array<int, array<string, mixed>> */
    private function menuCatalogue(): array
    {
        $t = fn (string $pt, string $en) => ['pt' => $pt, 'en' => $en];
        $dish = fn (string $pt, string $en, array $tags = [], array $allergens = [], ?string $extra = null) => array_filter([
            'names' => $t($pt, $en), 'tags' => $tags, 'allergens' => $allergens, 'extra_price' => $extra,
        ], fn ($v) => $v !== null);

        return [
            [
                'names' => $t('Menu Clássico', 'Classic Menu'),
                'descriptions' => $t('O nosso menu de casamento tradicional, com produtos da época.', 'Our traditional wedding menu, with seasonal produce.'),
                'price_per_person' => '85.00', 'for_children' => false, 'is_active' => true,
                'groups' => [
                    ['names' => $t('Entradas', 'Starters'), 'min_choices' => 1, 'max_choices' => 3, 'per_guest' => false, 'options' => [
                        $dish('Creme de abóbora', 'Pumpkin cream soup', ['vegan', 'gluten_free']),
                        $dish('Salada de queijo de cabra com mel', 'Goat\'s cheese salad with honey', ['vegetarian'], ['milk', 'nuts']),
                        $dish('Camarão ao alho', 'Garlic prawns', [], ['crustaceans']),
                    ]],
                    ['names' => $t('Prato principal', 'Main course'), 'min_choices' => 1, 'max_choices' => 2, 'per_guest' => true, 'options' => [
                        $dish('Bacalhau à Lagareiro', 'Salt cod Lagareiro style', [], ['fish']),
                        $dish('Lombo de vitela com puré trufado', 'Veal loin with truffled mash', [], ['milk'], '6.00'),
                        $dish('Risotto de cogumelos', 'Mushroom risotto', ['vegetarian', 'gluten_free'], ['milk']),
                        $dish('Caril de legumes com arroz basmati', 'Vegetable curry with basmati rice', ['vegan', 'gluten_free']),
                    ]],
                    ['names' => $t('Sobremesa', 'Dessert'), 'min_choices' => 1, 'max_choices' => 1, 'per_guest' => false, 'options' => [
                        $dish('Pão de ló com gelado de baunilha', 'Sponge cake with vanilla ice cream', ['vegetarian'], ['eggs', 'milk', 'gluten']),
                        $dish('Bolo de casamento', 'Wedding cake', ['vegetarian'], ['eggs', 'milk', 'gluten'], '4.00'),
                    ]],
                ],
            ],
            [
                'names' => $t('Menu Mediterrâneo', 'Mediterranean Menu'),
                'descriptions' => $t('Sabores do Mediterrâneo: peixe grelhado, azeite e ervas aromáticas.', 'Flavours of the Mediterranean: grilled fish, olive oil and herbs.'),
                'price_per_person' => '95.00', 'for_children' => false, 'is_active' => true,
                'groups' => [
                    ['names' => $t('Entradas', 'Starters'), 'min_choices' => 1, 'max_choices' => 3, 'per_guest' => false, 'options' => [
                        $dish('Tábua de queijos e enchidos', 'Cheese and charcuterie board', [], ['milk']),
                        $dish('Bruschetta de tomate e manjericão', 'Tomato and basil bruschetta', ['vegan'], ['gluten']),
                        $dish('Polvo à galega', 'Galician-style octopus', ['gluten_free'], ['molluscs']),
                    ]],
                    ['names' => $t('Prato principal', 'Main course'), 'min_choices' => 1, 'max_choices' => 2, 'per_guest' => true, 'options' => [
                        $dish('Robalo grelhado com legumes', 'Grilled sea bass with vegetables', ['gluten_free'], ['fish']),
                        $dish('Cordeiro assado com ervas', 'Herb-roasted lamb', ['gluten_free']),
                        $dish('Lasanha de legumes', 'Vegetable lasagne', ['vegetarian'], ['milk', 'gluten']),
                        $dish('Caril de grão-de-bico', 'Chickpea curry', ['vegan']),
                    ]],
                    ['names' => $t('Sobremesa', 'Dessert'), 'min_choices' => 1, 'max_choices' => 1, 'per_guest' => false, 'options' => [
                        $dish('Tarte de amêndoa', 'Almond tart', ['vegetarian'], ['nuts', 'eggs', 'gluten']),
                        $dish('Salada de fruta da época', 'Seasonal fruit salad', ['vegan', 'gluten_free']),
                    ]],
                ],
            ],
            [
                'names' => $t('Menu Infantil', 'Children\'s Menu'),
                'descriptions' => $t('Para os mais pequenos, até aos 10 anos.', 'For the little ones, up to 10 years old.'),
                'price_per_person' => '30.00', 'for_children' => true, 'is_active' => true,
                'groups' => [
                    ['names' => $t('Prato principal', 'Main course'), 'min_choices' => 1, 'max_choices' => 1, 'per_guest' => true, 'options' => [
                        $dish('Panados de frango com batata frita', 'Breaded chicken with chips', [], ['gluten', 'eggs']),
                        $dish('Esparguete à bolonhesa', 'Spaghetti bolognese', [], ['gluten']),
                    ]],
                    ['names' => $t('Sobremesa', 'Dessert'), 'min_choices' => 1, 'max_choices' => 1, 'per_guest' => false, 'options' => [
                        $dish('Gelado de chocolate', 'Chocolate ice cream', ['vegetarian'], ['milk']),
                    ]],
                ],
            ],
        ];
    }

    /**
     * The event's menu as a draft the client can finish: the classic menu
     * with its starters and two mains picked, the children's main, and no
     * dessert yet — so it cannot be sent until the client chooses one.
     * A menu someone already chose is left alone.
     */
    private function draftMenu(ResourceBooking $booking, Menu $classic, Menu $kids): EventMenu
    {
        $current = EventMenu::query()->where('booking_id', $booking->id)->first();

        if ($current !== null && ($current->menu_id !== null || $current->state !== EventMenu::DRAFT)) {
            return $current;
        }

        $option = fn (Menu $menu, string $group, string $dish) => [
            $this->group($menu, $group)->id,
            (string) $this->group($menu, $group)->options->first(fn ($o) => ($o->names['pt'] ?? null) === $dish)?->id,
        ];

        [$starters, $soup] = $option($classic, 'Entradas', 'Creme de abóbora');
        [, $prawns] = $option($classic, 'Entradas', 'Camarão ao alho');
        [$mains, $cod] = $option($classic, 'Prato principal', 'Bacalhau à Lagareiro');
        [, $risotto] = $option($classic, 'Prato principal', 'Risotto de cogumelos');
        [$kidsMains, $nuggets] = $option($kids, 'Prato principal', 'Panados de frango com batata frita');

        return app(ChangeEventMenuUseCase::class)->save($booking, [
            'menu_id' => (string) $classic->id,
            'child_menu_id' => (string) $kids->id,
            'options' => [
                (string) $starters => [$soup, $prawns],
                (string) $mains => [$cod, $risotto],
                (string) $kidsMains => [$nuggets],
            ],
        ], (int) ($current?->version ?? 0), byClient: false);
    }

    private function group(Menu $menu, string $pt): \App\Models\MenuGroup
    {
        return $menu->groups->first(fn ($g) => $g->is_active && ($g->names['pt'] ?? null) === $pt)
            ?? throw new RuntimeException("Menu {$menu->id} has no group \"{$pt}\".");
    }

    // ------------------------------------------------------------- payments

    /**
     * 9 000,00 in four lines — a 30 % deposit due today and marked paid by
     * hand, two instalments and the balance two weeks before the date — so
     * the client sees paid, pending and future lines. Kept when the event
     * already has a plan.
     *
     * @return array<int, array{description: string, amount: string, due_on: ?string, state: string}>
     */
    private function charges(ResourceBooking $booking, Admin $owner): array
    {
        $exists = PaymentCharge::query()->where('booking_id', $booking->id)->where('state', '!=', PaymentCharge::CANCELLED)->exists();

        if (! $exists) {
            $payments = app(ManageChargesUseCase::class);
            $today = CarbonImmutable::now()->toDateString();

            $payments->plan($booking, [
                'total' => '9000.00',
                'deposit_percent' => 30,
                'deposit_due_on' => $today,
                'instalments' => 2,
                'balance_due_on' => $booking->starts_at->copy()->subDays(14)->toDateString(),
            ], $owner);

            $deposit = PaymentCharge::query()->where('booking_id', $booking->id)->orderBy('position')->firstOrFail();
            $payments->markPaid($deposit, self::DEPOSIT_REFERENCE, now(), $owner);
        }

        return PaymentCharge::query()->where('booking_id', $booking->id)->orderBy('position')->get()
            ->map(fn (PaymentCharge $c) => [
                'description' => $c->description,
                'amount' => (string) $c->amount,
                'due_on' => $c->due_on?->toDateString(),
                'state' => $c->state,
            ])->all();
    }
}
