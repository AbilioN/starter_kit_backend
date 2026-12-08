<?php

namespace App\Domain\CustomFields\Hosts;

use App\Domain\CustomFields\CustomFieldHostInterface;
use App\Domain\CustomFields\HostCeilings;
use App\Domain\CustomFields\RowScopedHostInterface;
use App\Models\Appointment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Appointments — the first host, and the one the feature was really built for.
 *
 * The appointments migration says the starter kit has no "client" because
 * "every vertical brings its own noun", and gives the table a nullable morph
 * to point at whatever that noun turns out to be. Custom fields are the same
 * move one level down: the column's existence and shape are ours, what it
 * MEANS is the tenant's, and no code path asks.
 *
 * The agenda study already describes the payoff on the other product's card —
 * a "tenant-specific supplements list (extra fields a vertical adds — surface
 * areas, product strips…)". This is that list.
 */
final class AppointmentsHost implements CustomFieldHostInterface, RowScopedHostInterface
{
    public function key(): string
    {
        return 'appointments';
    }

    public function table(): string
    {
        return 'appointments';
    }

    public function modelClass(): string
    {
        return Appointment::class;
    }

    public function writePermission(): string
    {
        return 'appointment-update';
    }

    public function featureFlag(): string
    {
        return 'features.custom_fields_appointments';
    }

    public function slots(): array
    {
        return [
            'card.badges' => 'Chips along the bottom of the agenda card',
            'card.subtitle' => 'Beside the title, on the card',
        ];
    }

    public function sections(): array
    {
        return [
            'general' => 'General',
            'location' => 'Location',
            'notes' => 'Notes',
        ];
    }

    public function reservedColumns(): array
    {
        // Everything the code branches on. The reconciler already refuses any
        // name that is not cf_<digits>, so this list can never be the only
        // thing standing between a tenant and a dropped starts_at — it is
        // here so the frozen half of this table is written down somewhere a
        // reviewer reads, next to the reasons.
        return [
            'id',
            // The diary window, and the only compound index the table has.
            'starts_at', 'ends_at', 'all_day',
            // BuildAgendaUseCase::counts() branches on the status's
            // counts_as_confirmed to produce the sub-count the agenda exists for.
            'appointment_type_id', 'appointment_status_id',
            'assigned_admin_id', 'created_by_admin_id',
            // AddToCalendarAction substitutes the title into a third-party URL.
            'title', 'description',
            // scopeRoutable() and RouteFromHereAction read these.
            'location_address', 'location_postcode', 'location_city',
            'location_lat', 'location_lng',
            // The seam this whole feature complements.
            'subject_type', 'subject_id',
            // Superseded by custom fields, kept because dropping it is a
            // rebuild for no gain.
            'metadata',
            'created_at', 'updated_at', 'deleted_at',
        ];
    }

    /**
     * "Each person reads the appointments they are responsible for; whoever
     * holds this reads them all" — the rule the owner chose for Phase 2.
     *
     * Granted on upgrade to every role that could already read the agenda, so
     * nobody's screen changes until a tenant decides otherwise. A role
     * created afterwards starts without it: restricted is the default, and
     * full visibility is the thing somebody has to tick.
     */
    public function readAllPermission(): string
    {
        return 'appointment-read-all';
    }

    /**
     * Responsible for it — or, when nobody is, the person who wrote it.
     *
     * The second half is not a loophole. Without it, an appointment saved
     * with no assignee would vanish from its own author the moment they
     * saved it, and the next thing they would do is book it twice.
     */
    public function ownsRow(Model $record, string $adminId): bool
    {
        $assigned = $record->getAttribute('assigned_admin_id');

        if ($assigned !== null) {
            return (string) $assigned === $adminId;
        }

        return (string) $record->getAttribute('created_by_admin_id') === $adminId;
    }

    public function scopeOwnedRows(Builder $query, string $adminId): void
    {
        $table = $query->getModel()->getTable();

        $query->where(fn (Builder $q) => $q
            ->where("{$table}.assigned_admin_id", $adminId)
            ->orWhere(fn (Builder $unassigned) => $unassigned
                ->whereNull("{$table}.assigned_admin_id")
                ->where("{$table}.created_by_admin_id", $adminId)));
    }

    /**
     * What a colleague's appointment still shows: that something is there,
     * when, what kind, at which stage, and in whose agenda.
     *
     * Everything else — title, description, the address, what it is about,
     * every tenant-defined value, the row's menu — is replaced. The keys cover
     * both projections of this host: the agenda card and the assistant's
     * `list_appointments` row.
     */
    public function keysVisibleWhenMasked(): array
    {
        return [
            'id',
            'starts_at', 'ends_at', 'all_day', 'spans_days',
            'type', 'status', 'confirmed',
            'assigned_admin_id', 'assigned_to',
        ];
    }

    public function ceilings(): HostCeilings
    {
        // The table starts with 5 secondary indexes and 21 columns, so the
        // defaults already account for a real table rather than an empty one.
        return new HostCeilings;
    }
}
