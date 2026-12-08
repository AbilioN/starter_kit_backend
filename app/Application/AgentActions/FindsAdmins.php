<?php

namespace App\Application\AgentActions;

use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Admin;

/** An existing administrator by e-mail, or by a name that matches exactly one. */
trait FindsAdmins
{
    protected function findAdmin(string $wanted): Admin
    {
        $wanted = trim($wanted);
        $byEmail = Admin::where('email', mb_strtolower($wanted))->first();
        if ($byEmail) {
            return $byEmail;
        }

        $pattern = (new ListQuery(search: mb_strtolower($wanted)))->containsPattern();
        $matches = Admin::whereRaw(ListQuery::likeClause('lower(name)'), [$pattern])->limit(5)->get();

        return match ($matches->count()) {
            1 => $matches->first(),
            0 => throw AgentToolFailure::validation("No administrator matches \"{$wanted}\". Use search_admins to find them."),
            default => throw AgentToolFailure::validation(
                "\"{$wanted}\" matches several administrators: "
                .$matches->map(fn (Admin $a) => "{$a->name} <{$a->email}>")->implode('; ')
                .'. Ask the person which one, then pass the e-mail.'
            ),
        };
    }
}
