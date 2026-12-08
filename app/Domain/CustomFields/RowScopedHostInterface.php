<?php

namespace App\Domain\CustomFields;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A host whose rows are not all readable by everyone who can open the list.
 *
 * ## The rule (CRM roadmap 2.1)
 *
 * Masking used to be per COLUMN only: a tenant could hide `cf_4` from a role,
 * and the hearing's title, lawyer, time and address stayed on screen. An
 * ethical wall is per ROW. A host implementing this interface declares:
 *
 *  - the permission that lifts the wall — its holder reads every row;
 *  - which rows everybody else owns, as a PHP predicate and as SQL;
 *  - which keys of a projected row survive masking.
 *
 * ## A denied row stays in the list
 *
 * It is not filtered out. Its sensitive cells are replaced, and the rest — the
 * time, the type, the status, whose agenda it sits in — stays, so pagination
 * and counts are honest and a supervisor sees the same screen as the person
 * reporting to them. What it does NOT do is match a search: a content filter
 * narrowing masked rows would read their contents without ever returning
 * them. See ProjectCustomFieldsUseCase::scopeReadable().
 *
 * Applied in ONE place — ProjectCustomFieldsUseCase — which `docs/19` already
 * named as the single place a row scope may live, so that it is not bypassed.
 */
interface RowScopedHostInterface
{
    /** The permission whose holder reads every row of this host. */
    public function readAllPermission(): string;

    /** Whether the admin `$adminId` owns `$record` — the PHP half of the rule. */
    public function ownsRow(Model $record, string $adminId): bool;

    /**
     * The SAME rule as SQL, restricting `$query` to rows `$adminId` owns.
     *
     * Two halves of one predicate, kept beside each other in the host so they
     * are read and changed together; a test asserts they agree.
     */
    public function scopeOwnedRows(Builder $query, string $adminId): void;

    /**
     * The keys of a projected row that a masked row keeps.
     *
     * An ALLOW-list, not a deny-list, and that is the point: MADCRM's own
     * study warns that "a tenant-defined field holding a company name will
     * happily leak exactly what the dots are hiding". A key added to a card
     * later is masked until somebody decides otherwise here.
     *
     * @return array<int, string>
     */
    public function keysVisibleWhenMasked(): array;
}
