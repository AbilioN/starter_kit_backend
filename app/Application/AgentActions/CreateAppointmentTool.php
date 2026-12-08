<?php

namespace App\Application\AgentActions;

use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Admin;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use Carbon\CarbonImmutable;

/**
 * Proposes an appointment on the agenda.
 *
 * Date and time arrive as separate, plain fields (`2026-09-02`, `09:30`)
 * rather than one ISO timestamp: a small local model gets those right far
 * more often. They are stored as given, with no zone conversion, exactly like
 * the rest of the agenda.
 */
class CreateAppointmentTool extends ProposingTool
{
    public function name(): string
    {
        return 'create_appointment';
    }

    public function description(): string
    {
        return 'Prepare an appointment on the agenda. Nothing is created until the person confirms it on a card. '
            .'`type` and `status` take a slug or name from agenda_options (default: the first of each). '
            .'`assignee` is "me", an admin\'s email, or an admin\'s full name; leave it out for no assignee.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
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
            'required' => ['title', 'date', 'start_time'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'appointment-create';
    }

    protected function normalize(array $arguments, AgentToolContext $context): array
    {
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($arguments['start_time'])) !== 1) {
            throw AgentToolFailure::validation('start_time must be HH:MM in 24-hour form, e.g. 09:30 or 14:00.');
        }

        $type = $this->resolveType($arguments['type'] ?? null);
        $status = $this->resolveStatus($arguments['status'] ?? null);
        $assignee = $this->resolveAssignee($arguments['assignee'] ?? null, $context->actorId);

        $startsAt = CarbonImmutable::createFromFormat('Y-m-d H:i', $arguments['date'].' '.trim($arguments['start_time']));
        $duration = (int) ($arguments['duration_minutes'] ?? $type->default_duration_minutes ?? 60) ?: 60;

        return [
            'title' => trim($arguments['title']),
            'starts_at' => $startsAt->format('Y-m-d H:i:00'),
            'ends_at' => $startsAt->addMinutes($duration)->format('Y-m-d H:i:00'),
            'appointment_type_id' => $type->id,
            'type_label' => $type->label,
            'appointment_status_id' => $status->id,
            'status_label' => $status->label,
            'assigned_admin_id' => $assignee?->id,
            'assignee_name' => $assignee?->name,
            'location_address' => $this->optional($arguments, 'location_address'),
            'location_city' => $this->optional($arguments, 'location_city'),
            'description' => $this->optional($arguments, 'description'),
        ];
    }

    public function summarize(array $arguments): array
    {
        $starts = CarbonImmutable::parse($arguments['starts_at']);
        $ends = CarbonImmutable::parse($arguments['ends_at']);
        $lines = [
            ['label' => __('agent_actions.title'), 'value' => $arguments['title']],
            ['label' => __('agent_actions.when'), 'value' => $starts->format('Y-m-d H:i').' – '.$ends->format($starts->isSameDay($ends) ? 'H:i' : 'Y-m-d H:i')],
            ['label' => __('agent_actions.type'), 'value' => $arguments['type_label']],
            ['label' => __('agent_actions.status'), 'value' => $arguments['status_label']],
            ['label' => __('agent_actions.assignee'), 'value' => $arguments['assignee_name'] ?? __('agent_actions.unassigned')],
        ];

        $place = implode(', ', array_filter([$arguments['location_address'], $arguments['location_city']]));
        if ($place !== '') {
            $lines[] = ['label' => __('agent_actions.location'), 'value' => $place];
        }
        if ($arguments['description'] !== null) {
            $lines[] = ['label' => __('agent_actions.description'), 'value' => $arguments['description']];
        }

        return $lines;
    }

    public function validateConfirmation(array $arguments, array $secrets): void
    {
        // The type, status or assignee may have been retired since the proposal.
        if (! AppointmentType::whereKey($arguments['appointment_type_id'])->where('is_active', true)->exists()
            || ! AppointmentStatus::whereKey($arguments['appointment_status_id'])->where('is_active', true)->exists()
            || ($arguments['assigned_admin_id'] !== null
                && ! Admin::whereKey($arguments['assigned_admin_id'])->where('is_active', true)->exists())) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'appointment' => 'The type, status or assignee in this proposal is no longer available.',
            ]);
        }
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $appointment = Appointment::create([
            'title' => $arguments['title'],
            'starts_at' => $arguments['starts_at'],
            'ends_at' => $arguments['ends_at'],
            'appointment_type_id' => $arguments['appointment_type_id'],
            'appointment_status_id' => $arguments['appointment_status_id'],
            'assigned_admin_id' => $arguments['assigned_admin_id'],
            'location_address' => $arguments['location_address'],
            'location_city' => $arguments['location_city'],
            'description' => $arguments['description'],
            'created_by_admin_id' => $actorId,
        ]);

        return ['id' => $appointment->id, 'label' => $arguments['title'], 'link' => '/agenda'];
    }

    private function resolveType(?string $wanted): AppointmentType
    {
        $active = AppointmentType::where('is_active', true)->orderBy('position');
        $type = $this->match(clone $active, $wanted);

        return $type ?? throw AgentToolFailure::validation(
            $wanted === null
                ? 'This workspace has no active appointment types.'
                : "There is no appointment type \"{$wanted}\". Types: ".$active->pluck('label')->implode(', ').'.'
        );
    }

    private function resolveStatus(?string $wanted): AppointmentStatus
    {
        $active = AppointmentStatus::where('is_active', true)->orderBy('position');
        $status = $this->match(clone $active, $wanted);

        return $status ?? throw AgentToolFailure::validation(
            $wanted === null
                ? 'This workspace has no active appointment statuses.'
                : "There is no status \"{$wanted}\". Statuses: ".$active->pluck('label')->implode(', ').'.'
        );
    }

    /** By slug or label, case-insensitively; with nothing asked for, the first one. */
    private function match($query, ?string $wanted)
    {
        $wanted = $wanted === null ? '' : trim($wanted);
        if ($wanted === '') {
            return $query->first();
        }

        return (clone $query)->where('slug', $wanted)->first()
            ?? $query->whereRaw('lower(label) = ?', [mb_strtolower($wanted)])->first();
    }

    private function resolveAssignee(?string $wanted, string $actorId): ?Admin
    {
        $wanted = $wanted === null ? '' : trim($wanted);
        if ($wanted === '') {
            return null;
        }
        if (in_array(mb_strtolower($wanted), ['me', 'eu', 'yo', 'moi', 'myself', 'mim'], true)) {
            return Admin::find($actorId);
        }

        $active = Admin::where('is_active', true);
        $byEmail = (clone $active)->where('email', mb_strtolower($wanted))->first();
        if ($byEmail) {
            return $byEmail;
        }

        $pattern = (new ListQuery(search: mb_strtolower($wanted)))->containsPattern();
        $matches = (clone $active)->whereRaw(ListQuery::likeClause('lower(name)'), [$pattern])->limit(5)->get();

        return match ($matches->count()) {
            1 => $matches->first(),
            0 => throw AgentToolFailure::validation("No active administrator matches \"{$wanted}\". Use search_admins to find them."),
            default => throw AgentToolFailure::validation(
                "\"{$wanted}\" matches several administrators: "
                .$matches->map(fn (Admin $a) => "{$a->name} <{$a->email}>")->implode('; ')
                .'. Ask the person which one, then pass the email.'
            ),
        };
    }

    private function optional(array $arguments, string $key): ?string
    {
        $value = trim((string) ($arguments[$key] ?? ''));

        return $value === '' ? null : $value;
    }
}
