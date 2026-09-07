<?php

namespace App\Application\UseCases\CustomField;

use App\Domain\CustomFields\CustomFieldStates;
use App\Domain\Exceptions\CustomFieldConflictException;
use App\Infrastructure\CustomFields\CatalogueLoader;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldLabel;
use App\Models\CustomFieldRoleRule;
use Illuminate\Support\Facades\DB;

/**
 * Correcting a field a tenant already created.
 *
 * Until now the API was create-and-reconcile only: a typo in a label was
 * permanent, and a configuration surface where nothing can be undone is not a
 * configuration surface.
 *
 * ## What this changes, and what it deliberately will not
 *
 * Everything here is PRESENTATION — labels per locale, help text, icon,
 * colour, section, slot, position, whether it is required, and the per-role
 * rules. None of it touches the column, so none of it needs DDL, a queue, or a
 * `pending` state: the save is the change, and the next read reflects it.
 *
 * **The type and `is_filterable` are refused.** Both are a REBUILD —
 * VARCHAR↔TEXT, an index added or dropped, a `COUNT(*) WHERE CHAR_LENGTH(...)`
 * pre-check that must refuse with a row count rather than truncate anybody's
 * data. `docs/06-tenant-defined-fields.md` §3 puts that in its own reconciler mode, and
 * quietly accepting it here would mean the riskiest DDL in the feature arrives
 * as a footnote to a label edit.
 *
 * ## An emptied label is a removal
 *
 * The editor draws a tab per language the tenant offers, plus any this field
 * was already named in. So an empty label arriving here is a tab somebody
 * cleared on purpose, and it deletes that translation; a language that never
 * arrives is one the editor never drew, and the merge leaves it alone. Both
 * behaviours are needed and they are not the same behaviour.
 *
 * ## The catalogue has to be forgotten
 *
 * Labels are compiled INTO the per-tenant catalogue class, and its version is
 * a hash over the definitions and their labels. Editing one without busting
 * the memo leaves the old text being served for up to an hour from a class
 * already loaded in a long-lived worker.
 */
class UpdateFieldDefinitionUseCase
{
    /**
     * @param  array<string, array{label:string, help_text?:?string, placeholder?:?string}>  $labels
     * @param  array<string, array<int, string>>  $roleRules
     * @param  array<string, mixed>  $presentation
     */
    public function execute(
        CustomFieldDefinition $definition,
        array $labels,
        array $roleRules = [],
        array $presentation = [],
    ): CustomFieldDefinition {
        // An empty label is not an empty upsert, it is a REMOVAL. The editor
        // draws a tab per language the tenant offers plus any this field was
        // already named in, so a tab it drew and the person cleared is an
        // intention — while a language it never drew stays untouched by the
        // merge below. Without this distinction, clearing a translation and
        // saving brings the old text straight back, which reads as the save
        // having failed.
        $removals = array_keys(array_filter(
            $labels,
            fn (array $text) => trim((string) ($text['label'] ?? '')) === '',
        ));

        $labels = array_diff_key($labels, array_flip($removals));

        if ($labels === []) {
            // A field with no name is not a field, and the catalogue would
            // have nothing to fall back to.
            throw new CustomFieldConflictException('A field needs a name in at least one language.');
        }

        if (in_array($definition->state, [CustomFieldStates::RETIRING, CustomFieldStates::RETIRED, CustomFieldStates::PURGED], true)) {
            throw new CustomFieldConflictException('This field is being retired and can no longer be edited.');
        }

        DB::transaction(function () use ($definition, $labels, $removals, $roleRules, $presentation) {
            $definition->update([
                'section' => $presentation['section'] ?? $definition->section,
                'slot' => array_key_exists('slot', $presentation) ? $presentation['slot'] : $definition->slot,
                'position' => $presentation['position'] ?? $definition->position,
                'icon' => array_key_exists('icon', $presentation) ? $presentation['icon'] : $definition->icon,
                'colour' => array_key_exists('colour', $presentation) ? $presentation['colour'] : $definition->colour,
                'colour_dark' => array_key_exists('colour_dark', $presentation) ? $presentation['colour_dark'] : $definition->colour_dark,
                'is_required' => $presentation['is_required'] ?? $definition->is_required,
                // The tenant's option list for a `select`. Presentation, not
                // structure: the column is a VARCHAR(64) of keys whatever is
                // in here, so adding a room or retiring a service needs no
                // DDL and no queued reconcile.
                'items' => array_key_exists('items', $presentation) ? $presentation['items'] : $definition->items,
            ]);

            // MERGED, not replaced. The editor sends the languages it drew,
            // which is never guaranteed to be every language this field has
            // been named in — an integration, a seeder or an older panel build
            // all send less. Replacing the set would delete a translation
            // nobody asked to remove; the explicit removals above are how a
            // person asks.
            foreach ($labels as $locale => $text) {
                CustomFieldLabel::updateOrCreate(
                    ['definition_id' => $definition->id, 'locale' => $locale],
                    [
                        'label' => $text['label'],
                        'help_text' => $text['help_text'] ?? null,
                        'placeholder' => $text['placeholder'] ?? null,
                    ],
                );
            }

            if ($removals !== []) {
                CustomFieldLabel::where('definition_id', $definition->id)
                    ->whereIn('locale', $removals)
                    ->delete();
            }

            // Rules ARE replaced, because they are a matrix: a role absent
            // from the payload means the tenant unticked it, and merging would
            // make a rule impossible to remove.
            CustomFieldRoleRule::where('definition_id', $definition->id)->delete();

            foreach ($roleRules as $rule => $roleIds) {
                foreach (array_unique($roleIds) as $roleId) {
                    CustomFieldRoleRule::create([
                        'definition_id' => $definition->id,
                        'role_id' => $roleId,
                        'rule' => $rule,
                    ]);
                }
            }
        });

        // Both halves: the process memo and the Redis copy. The compiled class
        // name carries a hash over the definitions AND their labels, so a
        // corrected typo is a new class rather than a mutated one.
        CatalogueLoader::forget();

        return $definition->refresh();
    }

    /**
     * Begin retiring a field.
     *
     * Sets the state and nothing else — the planner already knows how to turn
     * `retiring` into a rename plus an index drop, and the reconciler already
     * refuses any name that is not `cf_<n>_retired_YYMMDD`. All that was ever
     * missing was something that reaches the state.
     *
     * **Never a DROP COLUMN.** These columns hold tenant data, and "deleted by
     * accident" has to be answerable with an UPDATE rather than a restore. The
     * real drop is `fields:purge`, behind `--confirm` and `--actor`.
     */
    public function retire(CustomFieldDefinition $definition): CustomFieldDefinition
    {
        if ($definition->state === CustomFieldStates::PENDING) {
            // Its column was never created, so there is nothing to rename and
            // nothing to keep. Retiring it would leave a row the planner
            // revisits forever looking for a column that does not exist.
            throw new CustomFieldConflictException(
                'This field has not finished being created yet. Wait for it to go live, then retire it.'
            );
        }

        // `failed` and `missing` are retirable too, and that is not a
        // loosening — it closes a trap. A definition counts against
        // `limits.max_custom_fields` while it is pending, live OR failed
        // (CustomFieldStates::countsTowardPlanLimit), so a field that failed
        // its reconcile — because the index budget was gone, say — was a
        // permanent charge against a paid quota with no interface anywhere,
        // panel, API or CLI, that could release it. A tenant on a ten-field
        // plan lost a tenth of what they pay for to one mistake.
        //
        // Safe by construction: the planner guards the rename with
        // `hasColumn()` and the index drop with `hasIndex()`, so retiring a
        // definition whose column was never created produces no intents at
        // all rather than an ALTER against something absent.
        if (! in_array($definition->state, [
            CustomFieldStates::LIVE,
            CustomFieldStates::FAILED,
            CustomFieldStates::MISSING,
        ], true)) {
            throw new CustomFieldConflictException('Only a live field can be retired.');
        }

        $definition->update(['state' => CustomFieldStates::RETIRING]);

        CatalogueLoader::forget();

        return $definition->refresh();
    }
}
