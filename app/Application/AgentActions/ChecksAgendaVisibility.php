<?php

namespace App\Application\AgentActions;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Models\Admin;
use App\Models\Appointment;

/**
 * The agenda's own rule (CRM roadmap 2.1): an appointment in someone else's
 * agenda is private unless the person may read every row. The same check the
 * appointment endpoints make (`AppointmentController::ensureReadable`), so the
 * helper cannot change or delete a record the screen shows as dots.
 *
 * The using class provides `$customFields` and `$viewers`.
 */
trait ChecksAgendaVisibility
{
    protected function readableBy(Appointment $appointment, string $actorId): bool
    {
        $actor = Admin::find($actorId);

        // Fail closed: forAdmin(null) is the system viewer, which reads everything.
        if ($actor === null) {
            return false;
        }

        return $this->customFields->readable('appointments', $appointment, $this->viewers->forAdmin($actor));
    }

    /**
     * The appointment the model named, by id or by exact title.
     *
     * A person says "the meeting with Acme", not an id, and a small model
     * passes that title where an id belongs. The title search only ever
     * considers rows this person can read, so neither a match nor "several
     * have that title" tells the model anything the agenda would not.
     * An id is taken as given; the refusal that follows covers a private one.
     */
    protected function findAppointment(string $reference, string $actorId): Appointment
    {
        $reference = trim($reference);

        if (($appointment = Appointment::find($reference)) !== null) {
            return $appointment;
        }

        $actor = Admin::find($actorId);
        $viewer = $actor === null ? null : $this->viewers->forAdmin($actor);
        $matches = $viewer === null ? collect() : Appointment::query()
            ->whereRaw('LOWER(title) = ?', [mb_strtolower($reference)])
            ->orderBy('starts_at')
            ->limit(50)
            ->get()
            ->filter(fn (Appointment $candidate) => $this->customFields->readable('appointments', $candidate, $viewer))
            ->values();

        if ($matches->count() === 1) {
            return $matches->first();
        }

        if ($matches->isEmpty()) {
            throw AgentToolFailure::validation(
                'No appointment this person can see has that id or that exact title. Find it with '
                .'list_appointments (it needs a date range) and pass its id. Never ask the person for an id: '
                .'they do not see ids.'
            );
        }

        throw AgentToolFailure::validation(sprintf(
            '%d appointments are titled "%s": %s. Ask the person which one they mean, by its date, then pass its id.',
            $matches->count(),
            $reference,
            $matches->take(10)->map(fn (Appointment $a) => $a->id.' ('.$a->starts_at?->format('Y-m-d H:i').')')->implode(', '),
        ));
    }

    protected static function appointmentSnapshot(Appointment $appointment): array
    {
        return [
            'title' => $appointment->title,
            'starts_at' => $appointment->starts_at?->format('Y-m-d H:i:s'),
            'ends_at' => $appointment->ends_at?->format('Y-m-d H:i:s'),
            'appointment_type_id' => $appointment->appointment_type_id,
            'appointment_status_id' => $appointment->appointment_status_id,
            'assigned_admin_id' => $appointment->assigned_admin_id,
            'location_address' => $appointment->location_address,
            'location_city' => $appointment->location_city,
            'description' => $appointment->description,
        ];
    }

    protected static function when(string $startsAt, string $endsAt): string
    {
        $starts = \Carbon\CarbonImmutable::parse($startsAt);
        $ends = \Carbon\CarbonImmutable::parse($endsAt);

        return $starts->format('Y-m-d H:i').' – '.$ends->format($starts->isSameDay($ends) ? 'H:i' : 'Y-m-d H:i');
    }
}
