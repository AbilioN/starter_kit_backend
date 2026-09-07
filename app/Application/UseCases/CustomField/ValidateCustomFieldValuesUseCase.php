<?php

namespace App\Application\UseCases\CustomField;

use App\Domain\CustomFields\FieldTypeRegistry;
use App\Application\CustomFields\FieldViewer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Checks a submitted set of custom values before anything is stored.
 *
 * ## Why this has to exist
 *
 * Every `cf_` column is a real column with a real type, and this server runs
 * `STRICT_TRANS_TABLES`. So a value the column will not take is not a quiet
 * truncation — it is MySQL error 1406 or 1366, surfacing as a **500 with a raw
 * driver message**. Worse, on the create path the record has already been
 * written by then, so the tenant retries and gets a duplicate.
 *
 * Before this, nothing anywhere checked a custom value. `setTenantFieldValues`
 * checks WHO may write (the per-role whitelist) and never WHAT. That was
 * survivable while `text` was the only type, because a VARCHAR(190) is
 * forgiving; it stopped being survivable the moment `integer`, `decimal`,
 * `date`, `checkbox` and `select` shipped, since every one of them rejects
 * ordinary mistyping at the database rather than at the door.
 *
 * ## The rules come from the type, and the type reads its own column
 *
 * `FieldTypeInterface::validationRules()` is built from `columnSpec()`, so
 * validation and storage cannot drift apart. A rule set maintained separately
 * eventually disagrees with the column, and the disagreement is invisible
 * until it is a 500 on somebody's Tuesday.
 *
 * ## Requiredness is per VIEWER, never per column
 *
 * The column is always nullable — one added to a populated table cannot be
 * NOT NULL without a constant default — so "required" is a rule applied here,
 * against this reader's roles. Deny-wins over all assigned roles, matching the
 * read side exactly: if any role the person holds says the field is required,
 * it is required for them, whatever else they hold.
 *
 * ## The message names the tenant's own field
 *
 * `Validator::setAttributeNames()` is the sanctioned answer to a
 * tenant-invented column having no home in `validation.php`'s static
 * `attributes` map. Without it the message reads "The cf 7 field must be an
 * integer", which names a storage detail the tenant has never seen. With it,
 * it reads "Número do contrato must be a whole number" — in the reader's
 * language, because the label came out of the catalogue at the current locale.
 *
 * This is also why no `FormRequest::messages()` is added: that route is banned
 * in this codebase (it is why the API once answered one session in two
 * languages), and the ban is honoured rather than dodged.
 */
class ValidateCustomFieldValuesUseCase
{
    public function __construct(
        private ProjectCustomFieldsUseCase $projector,
        private FieldTypeRegistry $types,
    ) {}

    /**
     * @param  array<string, mixed>  $submitted  cf_<n> => value, as posted
     * @param  bool  $partial  true for a PATCH-shaped write, where a field
     *                         simply absent from the payload is untouched
     *                         rather than cleared — so `required` must not
     *                         fire on it
     *
     * @throws ValidationException
     */
    public function execute(
        string $hostKey,
        array $submitted,
        FieldViewer $viewer,
        bool $partial = false,
    ): void {
        $rules = [];
        $names = [];

        foreach ($this->projector->writableFields($hostKey, $viewer) as $field) {
            $column = $field['column'];

            // Only what was actually sent, on a partial write. A field the
            // form never drew — because this reader cannot see it, or because
            // the form predates it — must not make the save impossible.
            if ($partial && ! array_key_exists($column, $submitted)) {
                continue;
            }

            $type = $this->types->get($field['type']);

            if ($type === null) {
                // A definition naming a type this build does not register.
                // Refusing the whole save would take the record hostage to a
                // deployment mismatch; the value is dropped by the writer's
                // whitelist anyway.
                continue;
            }

            $columnRules = $type->validationRules((bool) ($field['is_filterable'] ?? false), $field);

            if ($this->isRequiredFor($field, $viewer)) {
                // Replaces `nullable` rather than joining it — the two are
                // contradictory, and Laravel resolves the contradiction by
                // letting null through.
                $columnRules = array_values(array_filter($columnRules, fn ($r) => $r !== 'nullable'));
                array_unshift($columnRules, 'required');
            }

            if (! empty($field['pattern'])) {
                // Stored already compiled — CreateCustomFieldRequest refuses an
                // uncompilable one at the door — so this cannot throw here.
                $columnRules[] = 'regex:'.$field['pattern'];
            }

            $rules[$column] = $columnRules;
            $names[$column] = $field['label'] ?: $column;
        }

        if ($rules === []) {
            return;
        }

        $validator = Validator::make($submitted, $rules);
        $validator->setAttributeNames($names);

        if ($validator->fails()) {
            // Thrown, not returned. A caller that has to remember to check a
            // return value is a caller that one day forgets, and the cost of
            // forgetting here is the 500 this class exists to remove.
            throw new ValidationException($validator);
        }
    }

    /**
     * Two different rules wearing one name.
     *
     * Deny-wins over every assigned role regardless of `is_active` — the same
     * resolution as hidden and readonly, and inverted from every other check
     * in this codebase for the same reason: these are denials, so ORing them
     * is the same operator applied to a differently-signed list.
     *
     * @param  array<string, mixed>  $field
     */
    private function isRequiredFor(array $field, FieldViewer $viewer): bool
    {
        // The field-level flag applies to EVERYONE, super admins included.
        // It is not a permission denial — it is the tenant saying this record
        // is incomplete without it, and the tenant owner is `is_super_admin`,
        // so exempting bypass would exempt the very person who set the rule.
        if ((bool) ($field['is_required'] ?? false)) {
            return true;
        }

        // The per-role matrix IS a role rule, and bypass means what it means
        // everywhere else in this feature.
        if ($viewer->bypass) {
            return false;
        }

        return $viewer->matches($field['required_role_ids'] ?? []);
    }
}
