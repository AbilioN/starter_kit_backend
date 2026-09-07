<?php

namespace App\Application\UseCases\CustomField;

use App\Application\CustomFields\FieldViewer;
use App\Domain\CustomFields\FieldTypeRegistry;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Turns `?custom[cf_3]=…` into a real WHERE on the index the reconciler made.
 *
 * ## Why this had to exist
 *
 * `is_filterable` is the most consequential thing a tenant decides about a
 * field. It is permanent — changing it rebuilds the table — and it costs a
 * secondary index out of a budget of 48 and, for `text`, a narrower column
 * that spends real row bytes. The screen says all of that out loud.
 *
 * And until now it bought **nothing**. There was no filter on any screen, no
 * query parameter on any endpoint, and no branch anywhere that read the flag
 * outside the schema planner. A tenant was asked to make an unchangeable
 * structural decision in exchange for a capability that did not exist.
 *
 * ## An unknown filter and a hidden one are the same answer
 *
 * A filter key this reader may not see answers **422, exactly as an invented
 * key does** — never 403. That is not politeness: `?custom[cf_9]=Smith`
 * returning "no results" while `?custom[cf_9]=Jones` returns one is an oracle
 * that reads a hidden field's value without ever putting it in a response.
 * Since the two cases must be indistinguishable, the message names neither.
 *
 * ## Filterable is checked twice
 *
 * The definition's flag says the tenant asked for an index; the TYPE says
 * whether one is possible at all (`textarea` is `MEDIUMTEXT` and MySQL answers
 * error 1170 to an index on it). Both must agree, or a query would scan a
 * table the tenant was told was indexed.
 */
class FilterByCustomFieldsUseCase
{
    public function __construct(
        private ProjectCustomFieldsUseCase $projector,
        private FieldTypeRegistry $types,
    ) {}

    /**
     * Validate what was asked for, and say what it means in query terms.
     *
     * @param  array<string, mixed>  $submitted  cf_<n> => scalar | {from,to}
     * @return array<int, array{column:string, type:string, op:string, value:mixed}>
     *
     * @throws ValidationException
     */
    public function parse(string $hostKey, array $submitted, FieldViewer $viewer): array
    {
        if ($submitted === []) {
            return [];
        }

        $filterable = [];

        foreach ($this->projector->visibleFilterableFields($hostKey, $viewer) as $field) {
            $filterable[$field['column']] = $field;
        }

        $unknown = array_diff(array_keys($submitted), array_keys($filterable));

        if ($unknown !== []) {
            // One message for three different situations — invented, hidden,
            // and not indexed — because telling them apart is the leak.
            throw ValidationException::withMessages([
                'custom' => [trans('validation.custom.unknown_filter', [
                    'field' => implode(', ', $unknown),
                ])],
            ]);
        }

        $constraints = [];

        foreach ($submitted as $column => $raw) {
            $field = $filterable[$column];
            $type = $this->types->require($field['type']);
            $rules = $type->validationRules((bool) ($field['is_filterable'] ?? false), $field);

            // `required` is never right on a filter: an empty box means "do not
            // narrow by this", which is the most common state of a filter bar.
            $rules = array_values(array_filter($rules, fn ($r) => $r !== 'required'));

            if (is_array($raw)) {
                $constraints = array_merge(
                    $constraints,
                    $this->range($column, $field, $raw, $rules),
                );

                continue;
            }

            if ($raw === null || $raw === '') {
                continue;
            }

            $this->assertValid($column, $raw, $rules, $field);

            $constraints[] = [
                'column' => $column,
                'type' => $field['type'],
                // A prefix match for text, equality for everything else. The
                // prefix is deliberate: `LIKE 'x%'` uses the index the tenant
                // paid for, `LIKE '%x%'` does not, and offering a contains
                // search that quietly scans the table would be worse than not
                // offering one.
                'op' => $field['type'] === 'text' ? 'starts_with' : '=',
                'value' => $type->toMachineValue($raw),
            ];
        }

        return $constraints;
    }

    /**
     * Apply parsed constraints to a query.
     *
     * The column names come from the catalogue and every one has already
     * matched `/^cf_\d+$/` on its way in — the planner refuses to create any
     * other name — so there is no tenant string reaching the builder here.
     *
     * @param  array<int, array<string, mixed>>  $constraints
     */
    public function apply(Builder|BuilderContract $query, array $constraints): Builder|BuilderContract
    {
        foreach ($constraints as $c) {
            $column = $c['column'];

            match ($c['op']) {
                'starts_with' => $query->where($column, 'like', $this->escapeLike((string) $c['value']).'%'),
                '>=' => $query->where($column, '>=', $c['value']),
                '<=' => $query->where($column, '<=', $c['value']),
                default => $query->where($column, '=', $c['value']),
            };
        }

        return $query;
    }

    /**
     * `from` / `to`, for the types where a range is the natural question.
     *
     * "Bookings worth over 5,000" and "signed between March and June" are what
     * a tenant actually asks; equality on a date or a decimal is nearly always
     * the wrong tool.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $raw
     * @param  array<int, string>  $rules
     * @return array<int, array<string, mixed>>
     */
    private function range(string $column, array $field, array $raw, array $rules): array
    {
        if (! in_array($field['type'], ['date', 'integer', 'decimal'], true)) {
            throw ValidationException::withMessages([
                "custom.{$column}" => [trans('validation.custom.not_a_range', [
                    'attribute' => $field['label'] ?: $column,
                ])],
            ]);
        }

        $type = $this->types->require($field['type']);
        $out = [];

        foreach (['from' => '>=', 'to' => '<='] as $bound => $op) {
            $value = $raw[$bound] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $this->assertValid("{$column}.{$bound}", $value, $rules, $field);

            $out[] = [
                'column' => $column,
                'type' => $field['type'],
                'op' => $op,
                'value' => $type->toMachineValue($value),
            ];
        }

        return $out;
    }

    /**
     * A filter value is checked by the SAME rules a stored value is.
     *
     * Not pedantry: `?custom[cf_2]=twelve` against an `INT` column is a
     * comparison MySQL resolves by casting the string to 0, so the filter
     * silently returns every row whose value is zero. A refusal is the honest
     * answer, and it names the tenant's own label.
     *
     * @param  array<int, string>  $rules
     * @param  array<string, mixed>  $field
     */
    private function assertValid(string $key, mixed $value, array $rules, array $field): void
    {
        $validator = Validator::make([$key => $value], [$key => $rules]);
        $validator->setAttributeNames([$key => $field['label'] ?: $field['column']]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }

    /** `%` and `_` are wildcards; a tenant searching for "50%" means the character. */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
