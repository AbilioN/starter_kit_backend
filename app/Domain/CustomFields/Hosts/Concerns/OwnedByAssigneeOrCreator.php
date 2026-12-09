<?php

namespace App\Domain\CustomFields\Hosts\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The CRM's row rule (roadmap 2.1), shared by every host that has one: a row
 * belongs to the person it is assigned to, or — when nobody is assigned — to
 * the person who created it.
 *
 * The second half is not a loophole. Without it, a record saved with no
 * assignee would vanish from its own author the moment they saved it, and
 * the next thing they would do is create it twice.
 *
 * One trait, so the agenda, contacts and deals cannot drift into three
 * slightly different ideas of "mine". The PHP predicate and the SQL scope sit
 * side by side because they must agree; RowScopedHostsAgreeTest checks it.
 */
trait OwnedByAssigneeOrCreator
{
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
}
