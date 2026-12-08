<?php

namespace App\Application\AgentTools;

use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\AgentToolInterface;
use App\Domain\AgentTools\AgentToolResult;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;

/** The appointment types and statuses this workspace uses. */
final class AgendaOptionsTool implements AgentToolInterface
{
    public function name(): string
    {
        return 'agenda_options';
    }

    public function description(): string
    {
        return 'List the appointment types (with their default length) and statuses this workspace uses.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
    }

    public function permission(): ?string
    {
        return 'appointment-read';
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function execute(array $arguments, AgentToolContext $context): AgentToolResult
    {
        return AgentToolResult::scalar([
            'types' => AppointmentType::where('is_active', true)->orderBy('position')->get()
                ->map(fn (AppointmentType $t) => "{$t->slug} ({$t->label}, {$t->default_duration_minutes} min)")->all(),
            'statuses' => AppointmentStatus::where('is_active', true)->orderBy('position')->get()
                ->map(fn (AppointmentStatus $s) => "{$s->slug} ({$s->label})")->all(),
        ]);
    }
}
