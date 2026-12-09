<?php

namespace App\Application\DataTransfer;

use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\ValidateCustomFieldValuesUseCase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Judges one spreadsheet line: the host's own columns, then the tenant's.
 *
 * The SAME code runs for the dry run and for the import — the dry run is the
 * import minus the write, not a separate checker that could disagree with
 * it. A dry run that passes a line the import then refuses would be worse
 * than no dry run at all.
 *
 * Custom values are converted from the cell to the column's own shape here
 * (a date to `Y-m-d`, "1.234,50" to "1234.50", "Sim" to true, an option's
 * label to its key) and then checked by ValidateCustomFieldValuesUseCase —
 * the validator the form uses, with the person's own requiredness and the
 * field's label in their language.
 */
class ImportRowEvaluator
{
    public function __construct(private ValidateCustomFieldValuesUseCase $validator) {}

    /**
     * @param  array<int, mixed>  $cells  the line, by column index
     * @param  array<string, string>  $mapping  column index => target key
     * @param  array<string, array<string, mixed>>  $customFields  column => definition
     * @return array{native: array<string, mixed>, custom: array<string, mixed>}
     */
    public function split(array $cells, array $mapping, array $customFields): array
    {
        $native = [];
        $custom = [];

        foreach ($mapping as $index => $target) {
            $value = $cells[(int) $index] ?? null;

            if (isset($customFields[$target])) {
                $custom[$target] = $value;
            } else {
                $native[$target] = $value;
            }
        }

        return ['native' => $native, 'custom' => $custom];
    }

    /**
     * @param  array<string, mixed>  $native
     * @param  array<string, mixed>  $rawCustom
     * @param  array<string, array<string, mixed>>  $customFields
     * @return array{outcome: RowOutcome, custom: array<string, mixed>}
     */
    public function evaluate(
        TransferHostInterface $host,
        array $native,
        array $rawCustom,
        array $customFields,
        ImportContext $context,
        FieldViewer $viewer,
    ): array {
        $outcome = $host->evaluate($native, $context);
        $errors = $outcome->errors;
        $custom = [];

        foreach ($rawCustom as $column => $raw) {
            $field = $customFields[$column];

            try {
                $custom[$column] = $this->convert($raw, $field, $context->parser);
            } catch (InvalidCell $e) {
                $errors[] = __('data-transfer.errors.invalid_'.$e->expected, ['field' => $field['label'] ?: $column]);
            }
        }

        try {
            // Partial: a key absent from $custom is not checked. Two kinds of
            // absence, both deliberate — a cell already reported as
            // unreadable (it must not ALSO be reported as missing), and a
            // field nobody mapped, which if required was refused before the
            // run started (ImportTargets::assertValid()). A mapped cell that
            // is blank is present as null, so `required` still fires on it.
            $this->validator->execute($host->key(), $custom, $viewer, partial: true);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                array_push($errors, ...$messages);
            }
        }

        return [
            'outcome' => new RowOutcome($outcome->attributes, $errors, $outcome->matchKey),
            'custom' => $custom,
        ];
    }

    /** @param array<string, mixed> $field */
    private function convert(mixed $raw, array $field, CellParser $p): mixed
    {
        return match ($field['type']) {
            'integer' => $p->integer($raw),
            'decimal' => $p->decimal($raw),
            'date' => $p->date($raw),
            'checkbox' => $p->boolean($raw),
            'select' => $this->option($p->text($raw), $field),
            default => $p->text($raw),
        };
    }

    /**
     * An option's key, from its key or from its label in any language.
     *
     * Left as typed when nothing matches, so the validator's `in:` rule
     * reports it with the field's name rather than this method guessing.
     *
     * @param  array<string, mixed>  $field
     */
    private function option(?string $text, array $field): ?string
    {
        if ($text === null) {
            return null;
        }

        $wanted = mb_strtolower(Str::ascii($text));

        foreach (($field['items']['options'] ?? []) as $option) {
            if (! is_array($option) || ! isset($option['key'])) {
                continue;
            }

            if (mb_strtolower(Str::ascii((string) $option['key'])) === $wanted) {
                return (string) $option['key'];
            }

            foreach (($option['labels'] ?? []) as $label) {
                if (mb_strtolower(Str::ascii((string) $label)) === $wanted) {
                    return (string) $option['key'];
                }
            }
        }

        return $text;
    }
}
