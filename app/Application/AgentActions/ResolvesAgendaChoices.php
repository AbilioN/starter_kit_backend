<?php

namespace App\Application\AgentActions;

use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Admin;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;

/**
 * Turns what the model says about an appointment ("Consulta", "me",
 * "maria@...") into rows, for the tools that create and change one. A miss
 * comes back to the model listing what does exist, so it can correct itself
 * or ask the person.
 */
trait ResolvesAgendaChoices
{
    protected function resolveType(?string $wanted): AppointmentType
    {
        $active = AppointmentType::where('is_active', true)->orderBy('position');
        $type = $this->match(clone $active, $wanted);

        return $type ?? throw AgentToolFailure::validation(
            $wanted === null
                ? 'This workspace has no active appointment types.'
                : "There is no appointment type \"{$wanted}\". Types: ".$active->pluck('label')->implode(', ').'.'
        );
    }

    protected function resolveStatus(?string $wanted): AppointmentStatus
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
    protected function match($query, ?string $wanted)
    {
        $wanted = $wanted === null ? '' : trim($wanted);
        if ($wanted === '') {
            return $query->first();
        }

        return (clone $query)->where('slug', $wanted)->first()
            ?? $query->whereRaw('lower(label) = ?', [mb_strtolower($wanted)])->first();
    }

    protected function resolveAssignee(?string $wanted, string $actorId): ?Admin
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

    protected function optional(array $arguments, string $key): ?string
    {
        $value = trim((string) ($arguments[$key] ?? ''));

        return $value === '' ? null : $value;
    }
}
