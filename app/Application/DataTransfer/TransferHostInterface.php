<?php

namespace App\Application\DataTransfer;

use App\Models\Admin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * An entity that records can be imported into and exported from.
 *
 * The key is the custom-field host key, deliberately: a host's tenant-defined
 * fields are import targets and export columns for free, through the same
 * projector that decides who may read and write each of them. Everything
 * here is about the entity's OWN columns, which no generic code can know —
 * that a type is named by its label, that an e-mail must be unique, that an
 * appointment with no end time lasts an hour.
 *
 * A code registry, like CustomFieldHostRegistry: what can be imported into
 * decides which permission guards it, and that belongs in a reviewed diff.
 */
interface TransferHostInterface
{
    public function key(): string;

    /** Needed to import, on top of `data-import`. */
    public function importPermission(): string;

    /** Needed to undo an import, which deletes what it created. */
    public function undoPermission(): string;

    /** Needed to export, on top of `data-export`. */
    public function exportPermission(): string;

    /** A `settings.features.*` key that must be on, or null. Absence means on. */
    public function featureFlag(): ?string;

    // ----- import ---------------------------------------------------------

    /**
     * The entity's own columns a spreadsheet column can be mapped to.
     *
     * `type` drives the panel's hint and the parser; `defaultable` means the
     * mapping screen may supply one value for every row instead of a column
     * (an agenda exported from another tool rarely has a status column).
     *
     * @return array<int, array{key: string, type: string, required: bool, defaultable?: bool}>
     */
    public function importTargets(): array;

    /**
     * The choices for each defaultable target, for the mapping screen.
     *
     * @return array<string, array<int, array{id: string, label: string}>>
     */
    public function defaultChoices(): array;

    /**
     * Preloads what judging these rows needs, once per chunk rather than once
     * per row.
     *
     * @param  array<int, array<string, mixed>>  $rows  target => raw cell
     */
    public function prepare(array $rows, ImportContext $context): void;

    /** @param array<string, mixed> $values target => raw cell */
    public function evaluate(array $values, ImportContext $context): RowOutcome;

    /**
     * An unsaved model for a valid row. The caller adds the custom values
     * and saves, so the record is written once, with everything.
     *
     * @param  array<string, mixed>  $attributes  from evaluate()
     *
     * @throws \App\Domain\Exceptions\PlanLimitExceededException
     */
    public function make(array $attributes, ImportContext $context): Model;

    /**
     * Removes what an import created, keeping anything somebody has touched
     * since — undo must never destroy work done after the import.
     *
     * @param  array<int, string>  $recordIds
     * @return array<string, string> record id => removed | kept | gone
     */
    public function undo(array $recordIds, \DateTimeInterface $importedAt): array;

    /**
     * The plan's ceiling on this entity and how much of it is used, so the
     * dry run can say "this file would take you past your plan" once,
     * instead of the import failing row by row from that point on.
     *
     * @return array{limit: int, current: int}|null  null when unlimited
     */
    public function planCapacity(): ?array;

    // ----- export ---------------------------------------------------------

    /** @return array<int, string> the entity's own exportable columns */
    public function exportColumns(): array;

    /** @return array<string, mixed> Laravel rules for the export's filters */
    public function exportFilterRules(): array;

    /**
     * The rows matching the filters, BEFORE readability — the caller scopes
     * it through the projector, so this method cannot be the bypass.
     *
     * @param  array<string, mixed>  $filters  validated against exportFilterRules()
     */
    public function exportQuery(array $filters, Admin $admin): Builder;

    /** The column rows are exported in; with the id it forms the cursor. */
    public function exportSortColumn(): string;

    /** One cell: a string, a number, a bool or null — never markup. */
    public function exportValue(Model $record, string $column, string $locale): mixed;
}
