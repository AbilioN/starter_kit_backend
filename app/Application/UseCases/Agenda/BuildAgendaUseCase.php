<?php

namespace App\Application\UseCases\Agenda;

use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\FilterByCustomFieldsUseCase;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\Agenda\AppointmentActionRegistry;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Admin;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Builds a whole agenda screen: the window, the grid, the counts and the cards.
 *
 * Two shapes are taken straight from the MADCRM study.
 *
 * **One loader, one flat list.** Every dated thing is read once into a single
 * ordered collection, and every view — day, week, month — is a projection of
 * that same list. Four views, one query path. There it needed a UNION per date
 * column to achieve this; here the appointments table gives it for free, which
 * is most of the reason for the table.
 *
 * **The server computes the grid; the client renders it.** Every call returns
 * the whole screen state rather than a diff, including counts per axis. It
 * costs bandwidth and buys the absence of a class of bug where the client and
 * the server disagree about what is on screen.
 */
class BuildAgendaUseCase
{
    /** The hours a working day is drawn between; outside is clamped into the edges. */
    private const DAY_START_HOUR = 7;
    private const DAY_END_HOUR = 20;

    public function __construct(
        private AppointmentActionRegistry $actions,
        private ProjectCustomFieldsUseCase $customFields,
        private FilterByCustomFieldsUseCase $customFieldFilter,
    ) {}

    /**
     * @param  callable(?string): bool  $allows  whether the viewer may use an
     *         action requiring a given slug
     * @param  FieldViewer  $viewer  who is reading, for tenant-defined fields.
     *         Threaded explicitly rather than held on the instance, matching
     *         how $allows is already passed — and because a viewer stored on
     *         a service is one container binding away from crossing tenants.
     */
    public function execute(
        string $view,
        CarbonImmutable $date,
        array $filters,
        ?string $groupBy,
        callable $allows,
        FieldViewer $viewer,
    ): array {
        [$from, $to] = $this->window($view, $date);

        $appointments = $this->load($from, $to, $filters, $viewer);
        $lookups = $this->lookups();

        $groups = $groupBy
            ? $this->group($appointments, $groupBy, $viewer)
            : ['' => $appointments];

        $assigneeNames = array_column($lookups['assignees'], 'name', 'id');

        return [
            'view' => $view,
            'date' => $date->toDateString(),
            'from' => $from->toDateTimeString(),
            'to' => $to->toDateTimeString(),
            'iso_week' => (int) $date->isoWeek(),
            'group_by' => $groupBy,
            'filters' => $filters,

            // Sent once, with the screen that needs it, so the panel does not
            // make a second request to find out what the chips on the cards
            // mean. Resolved for this reader: a field they may not see is not
            // described here either.
            // Every slot the host declares, not one hardcoded name. The card
            // decides where each value goes by reading the descriptor's own
            // `slot`; hardcoding one here is what left `card.subtitle`
            // offered in the dialog and drawn by nothing.
            'custom_fields' => $this->customFields->context(
                'appointments', $viewer, ProjectCustomFieldsUseCase::ANY_SLOT,
            ),
            // What the card's inline controls offer — the tenant's active
            // types and the people an appointment can be handed to. Sent ONCE
            // per screen rather than on each card: a week is a hundred cards,
            // and the same twenty names on every one of them would be most of
            // the payload (CRM roadmap 2.4).
            'lookups' => $lookups,
            'totals' => $this->counts($appointments),
            'groups' => collect($groups)->map(fn (Collection $rows, string $key) => [
                // Never a blank heading: an unlabelled bucket reads as a bug.
                'key' => $key === '' ? null : $key,
                'label' => $this->groupLabel($key, $groupBy, $assigneeNames),
                'totals' => $this->counts($rows),
                ...$this->project($view, $from, $to, $rows, $allows, $viewer),
            ])->values()->all(),
        ];
    }

    /**
     * Window boundaries per view. Week starts on Monday; month is the whole
     * month regardless of which day was asked for.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function window(string $view, CarbonImmutable $date): array
    {
        return match ($view) {
            'day' => [$date->startOfDay(), $date->endOfDay()],
            'month' => [$date->startOfMonth()->startOfDay(), $date->endOfMonth()->endOfDay()],
            default => [$date->startOfWeek()->startOfDay(), $date->endOfWeek()->endOfDay()],
        };
    }

    /**
     * @param  array{type_id?: string, status_id?: string,
     *         assigned_admin_ids?: array<int, string>, q?: string,
     *         custom?: array<int, array<string, mixed>>}  $filters
     */
    private function load(CarbonImmutable $from, CarbonImmutable $to, array $filters, FieldViewer $viewer): Collection
    {
        $search = (new ListQuery(search: $filters['q'] ?? null))->containsPattern();
        $custom = $filters['custom'] ?? [];

        $query = Appointment::query()
            ->with(['type', 'status'])
            ->overlapping($from, $to)
            ->when($filters['type_id'] ?? null, fn ($q, $v) => $q->where('appointment_type_id', $v))
            ->when($filters['status_id'] ?? null, fn ($q, $v) => $q->where('appointment_status_id', $v))
            // Several people at once — "my team" is a list of assignees, and a
            // saved filter for it is what a supervisor opens the day with.
            ->when($filters['assigned_admin_ids'] ?? null, fn ($q, $ids) => $q->whereIn('assigned_admin_id', $ids))
            // Free text over what a person would type from memory. A contains
            // match, so it scans the window it is given; the window is a day,
            // a week or a month, never the table.
            ->when($search, fn ($q, $pattern) => $q->where(fn ($w) => $w
                ->whereRaw(ListQuery::likeClause('appointments.title'), [$pattern])
                ->orWhereRaw(ListQuery::likeClause('appointments.description'), [$pattern])
                ->orWhereRaw(ListQuery::likeClause('appointments.location_address'), [$pattern])
                ->orWhereRaw(ListQuery::likeClause('appointments.location_city'), [$pattern])))
            // The tenant's own fields, already validated and narrowed to what
            // this reader may see and filter. Every column name here came out
            // of the catalogue and has matched /^cf_\d+$/ on its way in.
            ->tap(fn ($q) => $this->customFieldFilter->apply($q, $custom));

        // A filter that reads CONTENT matches only rows the viewer may read.
        // Otherwise a colleague's appointment appearing for "Smith" and not
        // for "Jones" says what it is about without ever returning it. The
        // structural filters — type, status, assignee — read nothing a masked
        // row does not already show, so they leave masked rows in place.
        if ($search !== null || $custom !== []) {
            $this->customFields->scopeReadable('appointments', $query, $viewer);
        }

        return $query->orderBy('starts_at')->get();
    }

    /**
     * The filter bar's and the inline controls' vocabulary: active types and
     * statuses, and the admins an appointment can be handed to.
     *
     * @return array{types: array<int, array<string, mixed>>, statuses: array<int, array<string, mixed>>, assignees: array<int, array{id: string, name: string}>}
     */
    private function lookups(): array
    {
        return [
            'statuses' => AppointmentStatus::query()
                ->where('is_active', true)
                ->orderBy('position')
                ->get(['id', 'label', 'color'])
                ->map(fn (AppointmentStatus $s) => ['id' => $s->id, 'label' => $s->label, 'color' => $s->color])
                ->all(),
            'types' => AppointmentType::query()
                ->where('is_active', true)
                ->orderBy('position')
                ->get(['id', 'label', 'color', 'icon'])
                ->map(fn (AppointmentType $t) => [
                    'id' => $t->id, 'label' => $t->label, 'color' => $t->color, 'icon' => $t->icon,
                ])
                ->all(),
            'assignees' => Admin::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Admin $a) => ['id' => (string) $a->id, 'name' => $a->name])
                ->all(),
        ];
    }

    /**
     * A bucket's heading. Grouped by assignee the key is an id, and a column
     * of UUIDs for headings told a supervisor nothing about whose day it was.
     *
     * @param  array<string, string>  $assigneeNames
     */
    private function groupLabel(string $key, ?string $groupBy, array $assigneeNames): ?string
    {
        return match (true) {
            $key === '' => null,
            $key === '__none__' => '[Unassigned]',
            $key === '__private__' => '[Private]',
            $groupBy === 'assigned_admin' => $assigneeNames[$key] ?? '[Inactive admin]',
            default => $key,
        };
    }

    /**
     * Counts sit next to every axis — per day, per hour, per group. The agenda
     * doubles as the daily dashboard, which is why "12 appointments, 8
     * confirmed" belongs in the payload rather than being recomputed by whoever
     * draws it.
     */
    private function counts(Collection $appointments): array
    {
        return [
            'count' => $appointments->count(),
            'confirmed' => $appointments->filter(
                fn (Appointment $a) => (bool) ($a->status?->counts_as_confirmed)
            )->count(),
        ];
    }

    private function group(Collection $appointments, string $groupBy, FieldViewer $viewer): array
    {
        $key = match ($groupBy) {
            'assigned_admin' => fn (Appointment $a) => $a->assigned_admin_id ?? '__none__',
            'type' => fn (Appointment $a) => $a->type?->label ?? '__none__',
            'status' => fn (Appointment $a) => $a->status?->label ?? '__none__',
            // The city is CONTENT. A colleague's appointment filed under
            // "Porto" would print, in the heading, the very address its card
            // hides — so it gets a bucket of its own instead.
            'city' => fn (Appointment $a) => $this->customFields->readable('appointments', $a, $viewer)
                ? ($a->location_city ?? '__none__')
                : '__private__',
            default => fn (Appointment $a) => '',
        };

        return $appointments->groupBy($key)->all();
    }

    /** Day view is columns of hours; week and month are columns of days. */
    private function project(
        string $view,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Collection $rows,
        callable $allows,
        FieldViewer $viewer,
    ): array {
        return $view === 'day'
            ? ['hours' => $this->hours($from, $rows, $allows, $viewer)]
            : ['days' => $this->days($view, $from, $to, $rows, $allows, $viewer)];
    }

    private function days(string $view, CarbonImmutable $from, CarbonImmutable $to, Collection $rows, callable $allows, FieldViewer $viewer): array
    {
        $days = [];

        for ($day = $from; $day->lessThan($to); $day = $day->addDay()) {
            $dayStart = $day->startOfDay();
            $dayEnd = $day->endOfDay();

            // Overlap again, not equality on the start date: a two-day
            // appointment belongs to both of its days.
            $onThisDay = $rows->filter(fn (Appointment $a) =>
                $a->starts_at < $dayEnd && $a->ends_at > $dayStart);

            $days[] = [
                'date' => $day->toDateString(),
                'is_today' => $day->isToday(),
                ...$this->counts($onThisDay),
                // A month view carries counts only. It is the cheapest of the
                // views and the one people navigate with; rendering every card
                // of a month is a wall nobody reads.
                'appointments' => $view === 'month'
                    ? null
                    : $onThisDay->map(fn (Appointment $a) => $this->card($a, $allows, $viewer))->values()->all(),
            ];
        }

        return $days;
    }

    private function hours(CarbonImmutable $day, Collection $rows, callable $allows, FieldViewer $viewer): array
    {
        $hours = [];

        for ($hour = self::DAY_START_HOUR; $hour <= self::DAY_END_HOUR; $hour++) {
            // Everything before the first hour and after the last is clamped
            // into the edge buckets rather than dropped: an 06:00 appointment
            // must still be visible on the day it belongs to.
            $inBucket = $rows->filter(function (Appointment $a) use ($hour) {
                $startHour = (int) $a->starts_at->format('G');
                $clamped = max(self::DAY_START_HOUR, min(self::DAY_END_HOUR, $startHour));

                return $clamped === $hour;
            });

            $hours[] = [
                'hour' => $hour,
                'label' => match ($hour) {
                    self::DAY_START_HOUR => '≤ '.self::DAY_START_HOUR.'h',
                    self::DAY_END_HOUR => '≥ '.self::DAY_END_HOUR.'h',
                    default => $hour.'h',
                },
                ...$this->counts($inBucket),
                'appointments' => $inBucket->map(fn (Appointment $a) => $this->card($a, $allows, $viewer))->values()->all(),
            ];
        }

        return $hours;
    }

    /**
     * The card is a small dossier plus its menu — built once, on the server, so
     * the client has nothing to assemble and no rule to re-implement.
     */
    private function card(Appointment $appointment, callable $allows, FieldViewer $viewer): array
    {
        // Masked AFTER it is built, against an allow-list the host owns: a
        // key added to the card later is hidden on a colleague's row until
        // someone decides otherwise in AppointmentsHost — never shown until
        // someone remembers (CRM roadmap 2.1).
        return $this->customFields->mask('appointments', $appointment, $viewer, $this->fullCard($appointment, $allows, $viewer));
    }

    /** @return array<string, mixed> */
    private function fullCard(Appointment $appointment, callable $allows, FieldViewer $viewer): array
    {
        return [
            'id' => $appointment->id,
            'title' => $appointment->title,
            'description' => $appointment->description,
            'starts_at' => $appointment->starts_at->toIso8601String(),
            'ends_at' => $appointment->ends_at->toIso8601String(),
            'all_day' => $appointment->all_day,
            'spans_days' => ! $appointment->starts_at->isSameDay($appointment->ends_at),
            'type' => $appointment->type ? [
                'slug' => $appointment->type->slug,
                'label' => $appointment->type->label,
                'color' => $appointment->type->color,
                'icon' => $appointment->type->icon,
            ] : null,
            'status' => $appointment->status ? [
                'slug' => $appointment->status->slug,
                'label' => $appointment->status->label,
                'color' => $appointment->status->color,
                'confirmed' => $appointment->status->counts_as_confirmed,
            ] : null,
            'assigned_admin_id' => $appointment->assigned_admin_id,
            'location' => [
                'address' => $appointment->location_address,
                'postcode' => $appointment->location_postcode,
                'city' => $appointment->location_city,
                'lat' => $appointment->location_lat,
                'lng' => $appointment->location_lng,
                'geocoded' => $appointment->location_lat !== null,
            ],
            'subject' => $appointment->subject_type ? [
                'type' => $appointment->subject_type,
                'id' => $appointment->subject_id,
            ] : null,
            'actions' => $this->actions->menuFor($appointment, $allows),
            // Whether the card may offer its inline controls — title, type,
            // assignee. Decided here, like the menu, so the card never offers
            // an edit the server would refuse.
            'editable' => $allows('appointment-update'),

            // The tenant's own values — the "supplements" list the MADCRM
            // agenda study describes ("extra fields a vertical adds — surface
            // areas, product strips…"), and the reason appointments was the
            // first host.
            //
            // COMPACT on purpose: {field, key, value, text} and nothing else.
            // How each field looks travels once, in `custom_fields` at the top
            // of the response. A week is around a hundred cards, and repeating
            // a label, an icon and two colours on each of them would make the
            // tenant's presentation config most of the payload.
            //
            // Slotted fields only: a card is a scan-many surface, and a field
            // with no slot belongs on the form rather than on every card of
            // the week.
            'custom' => $this->customFields->values(
                'appointments', $appointment, $viewer, ProjectCustomFieldsUseCase::ANY_SLOT,
            ),
        ];
    }
}
