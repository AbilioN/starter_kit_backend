<?php

namespace App\Application\AgentActions;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Domain\Exceptions\AgentActionRefusedException;
use App\Models\Admin;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Proposes a change to an appointment: move it, retitle it, reassign it,
 * change its type, status, place or notes. Moving keeps the length unless a
 * new one is given, the way dragging a card on the agenda does.
 */
class UpdateAppointmentTool extends ChangingTool
{
    use ChecksAgendaVisibility;
    use ResolvesAgendaChoices;

    private const NOBODY = ['none', 'nobody', 'no one', 'ninguém', 'ninguem', 'nadie', 'personne', 'unassigned'];

    public function __construct(
        private ProjectCustomFieldsUseCase $customFields,
        private FieldViewerFactory $viewers,
    ) {}

    public function name(): string
    {
        return 'update_appointment';
    }

    public function effect(): string
    {
        return 'update';
    }

    public function description(): string
    {
        return 'Prepare a change to an existing appointment: move it (date, start_time, duration_minutes), retitle, '
            .'reassign, or change its type, status, place or description. Cannot be undone; the person confirms on '
            .'a card. `appointment` is its id from list_appointments or its exact title. Pass only the fields that change; '
            .'`assignee` is "me", an e-mail, a full name, or "none" to unassign.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'appointment' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Its id (from list_appointments) or its exact title'],
                'title' => ['type' => 'string', 'maxLength' => 255],
                'date' => ['type' => 'string', 'format' => 'date', 'description' => 'YYYY-MM-DD'],
                'start_time' => ['type' => 'string', 'maxLength' => 5, 'description' => 'HH:MM, 24-hour'],
                'duration_minutes' => ['type' => 'integer', 'minimum' => 5, 'maximum' => 1440],
                'type' => ['type' => 'string', 'maxLength' => 100],
                'status' => ['type' => 'string', 'maxLength' => 100],
                'assignee' => ['type' => 'string', 'maxLength' => 255],
                'location_address' => ['type' => 'string', 'maxLength' => 255],
                'location_city' => ['type' => 'string', 'maxLength' => 120],
                'description' => ['type' => 'string', 'maxLength' => 2000],
            ],
            'required' => ['appointment'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'appointment-update';
    }

    protected function locate(string $id): ?Model
    {
        return Appointment::find($id);
    }

    protected function snapshot(Model $record): array
    {
        return self::appointmentSnapshot($record);
    }

    protected function refusal(Model $record, string $actorId, array $changes): ?string
    {
        return $this->readableBy($record, $actorId) ? null : 'refuse_not_readable';
    }

    protected function normalize(array $arguments, AgentToolContext $context): array
    {
        $appointment = $this->findAppointment($arguments['appointment'], $context->actorId);
        $this->refuseToModel($appointment, $context->actorId);

        $before = self::appointmentSnapshot($appointment);
        $after = $before;

        if (trim((string) ($arguments['title'] ?? '')) !== '') {
            $after['title'] = trim($arguments['title']);
        }

        if (isset($arguments['date']) || isset($arguments['start_time']) || isset($arguments['duration_minutes'])) {
            [$after['starts_at'], $after['ends_at']] = $this->moved($appointment, $arguments);
        }

        $labels = ['type' => null, 'status' => null, 'assignee' => null];
        if (trim((string) ($arguments['type'] ?? '')) !== '') {
            $type = $this->resolveType($arguments['type']);
            $after['appointment_type_id'] = $type->id;
            $labels['type'] = $type->label;
        }
        if (trim((string) ($arguments['status'] ?? '')) !== '') {
            $status = $this->resolveStatus($arguments['status']);
            $after['appointment_status_id'] = $status->id;
            $labels['status'] = $status->label;
        }
        if (array_key_exists('assignee', $arguments)) {
            $wanted = trim((string) $arguments['assignee']);
            $assignee = in_array(mb_strtolower($wanted), self::NOBODY, true) || $wanted === ''
                ? null
                : $this->resolveAssignee($wanted, $context->actorId);
            $after['assigned_admin_id'] = $assignee?->id;
            $labels['assignee'] = $assignee?->name;
        }
        foreach (['location_address', 'location_city', 'description'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $after[$key] = trim((string) $arguments[$key]) ?: null;
            }
        }

        $changes = array_filter($after, fn ($value, $key) => $value !== $before[$key], ARRAY_FILTER_USE_BOTH);

        if ($changes === []) {
            throw AgentToolFailure::validation('Nothing would change in that appointment. Ask the person what to change.');
        }

        return [
            'target_id' => (string) $appointment->id,
            'label' => $appointment->title,
            'before' => $before,
            'changes' => $changes,
            'display' => [
                'type_before' => $appointment->type?->label,
                'type_after' => $labels['type'],
                'status_before' => $appointment->status?->label,
                'status_after' => $labels['status'],
                'assignee_before' => $appointment->assignedAdmin?->name,
                'assignee_after' => $labels['assignee'],
            ],
        ];
    }

    /** @return array{0: string, 1: string} the new starts_at and ends_at */
    private function moved(Appointment $appointment, array $arguments): array
    {
        $time = trim((string) ($arguments['start_time'] ?? $appointment->starts_at->format('H:i')));
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            throw AgentToolFailure::validation('start_time must be HH:MM in 24-hour form, e.g. 09:30 or 14:00.');
        }

        $date = $arguments['date'] ?? $appointment->starts_at->format('Y-m-d');
        $starts = CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.$time)
            ?: throw AgentToolFailure::validation('date must be YYYY-MM-DD.');
        $minutes = (int) ($arguments['duration_minutes'] ?? $appointment->starts_at->diffInMinutes($appointment->ends_at)) ?: 60;

        return [$starts->format('Y-m-d H:i:00'), $starts->addMinutes($minutes)->format('Y-m-d H:i:00')];
    }

    public function summarize(array $arguments): array
    {
        $before = $arguments['before'];
        $changes = $arguments['changes'];
        $display = $arguments['display'];
        $lines = [[
            'label' => __('agent_actions.appointment'),
            'value' => $before['title'].' ('.self::when($before['starts_at'], $before['ends_at']).')',
        ]];

        if (isset($changes['title'])) {
            $lines[] = ['label' => __('agent_actions.title'), 'value' => self::change($before['title'], $changes['title'])];
        }
        if (isset($changes['starts_at']) || isset($changes['ends_at'])) {
            $lines[] = ['label' => __('agent_actions.when'), 'value' => self::change(
                self::when($before['starts_at'], $before['ends_at']),
                self::when($changes['starts_at'] ?? $before['starts_at'], $changes['ends_at'] ?? $before['ends_at']),
            )];
        }
        if (isset($changes['appointment_type_id'])) {
            $lines[] = ['label' => __('agent_actions.type'), 'value' => self::change($display['type_before'], $display['type_after'])];
        }
        if (isset($changes['appointment_status_id'])) {
            $lines[] = ['label' => __('agent_actions.status'), 'value' => self::change($display['status_before'], $display['status_after'])];
        }
        if (array_key_exists('assigned_admin_id', $changes)) {
            $lines[] = ['label' => __('agent_actions.assignee'), 'value' => self::change(
                $display['assignee_before'] ?? __('agent_actions.unassigned'),
                $display['assignee_after'] ?? __('agent_actions.unassigned'),
            )];
        }
        if (array_key_exists('location_address', $changes) || array_key_exists('location_city', $changes)) {
            $place = fn (array $values) => implode(', ', array_filter([$values['location_address'] ?? null, $values['location_city'] ?? null]));
            $lines[] = ['label' => __('agent_actions.location'), 'value' => self::change($place($before), $place([...$before, ...$changes]))];
        }
        if (array_key_exists('description', $changes)) {
            $lines[] = ['label' => __('agent_actions.description'), 'value' => self::change($before['description'], $changes['description'])];
        }

        return $lines;
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $appointment = $this->confirmable($arguments, $actorId);
        $changes = $arguments['changes'];

        // A type, status or assignee chosen at the proposal may have been
        // retired since.
        if ((isset($changes['appointment_type_id']) && ! AppointmentType::whereKey($changes['appointment_type_id'])->where('is_active', true)->exists())
            || (isset($changes['appointment_status_id']) && ! AppointmentStatus::whereKey($changes['appointment_status_id'])->where('is_active', true)->exists())
            || (($changes['assigned_admin_id'] ?? null) !== null && ! Admin::whereKey($changes['assigned_admin_id'])->where('is_active', true)->exists())) {
            throw new AgentActionRefusedException(__('agent_actions.no_longer_available'));
        }

        $appointment->update($changes);

        return ['id' => (string) $appointment->id, 'label' => $changes['title'] ?? $appointment->title, 'link' => '/agenda'];
    }
}
