<?php

namespace App\Application\AgentActions;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Models\Appointment;
use Illuminate\Database\Eloquent\Model;

/** Proposes deleting an appointment the person can see in their agenda. */
class DeleteAppointmentTool extends ChangingTool
{
    use ChecksAgendaVisibility;

    public function __construct(
        private ProjectCustomFieldsUseCase $customFields,
        private FieldViewerFactory $viewers,
    ) {}

    public function name(): string
    {
        return 'delete_appointment';
    }

    public function effect(): string
    {
        return 'delete';
    }

    public function description(): string
    {
        return 'Prepare deleting an appointment from the agenda. Cannot be undone; the person confirms on a card. '
            .'`appointment` is its id from list_appointments or its exact title. To call it off but keep the record, prefer '
            .'update_appointment with a cancelled status, if the workspace has one.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'appointment' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Its id (from list_appointments) or its exact title'],
            ],
            'required' => ['appointment'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'appointment-delete';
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

        return [
            'target_id' => (string) $appointment->id,
            'label' => $appointment->title,
            'before' => self::appointmentSnapshot($appointment),
            'assignee_name' => $appointment->assignedAdmin?->name,
        ];
    }

    public function summarize(array $arguments): array
    {
        $before = $arguments['before'];

        return [
            ['label' => __('agent_actions.appointment'), 'value' => $before['title']],
            ['label' => __('agent_actions.when'), 'value' => self::when($before['starts_at'], $before['ends_at'])],
            ['label' => __('agent_actions.assignee'), 'value' => $arguments['assignee_name'] ?? __('agent_actions.unassigned')],
        ];
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $appointment = $this->confirmable($arguments, $actorId);
        $appointment->delete();

        return ['id' => (string) $appointment->id, 'label' => $appointment->title, 'link' => '/agenda'];
    }
}
