<?php

namespace App\Application\Leads;

use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\CustomFields\FieldTypeRegistry;
use App\Domain\CustomFields\Types\SelectType;
use App\Models\LeadForm;
use Illuminate\Validation\ValidationException;

/**
 * What a lead form asks (root docs/35 §1.8): the built-in fields, and any
 * custom field on deals or contacts.
 *
 * Three moments, three viewers:
 * - **Editing** a form offers, and accepts, only the custom fields the person
 *   editing it may write, plus whatever is already on the form, so a
 *   colleague with fewer rights can still change the wording.
 * - **Showing and receiving** use the system viewer: the visitor is nobody
 *   in particular, and the tenant chose the fields when it built the form. A
 *   custom field retired since is skipped, never an error on a public page.
 * - **Requiredness is the form's**, never the field's own staff rule: a lead
 *   is incomplete by nature, and a field the form does not ask must not make
 *   the form impossible to send.
 *
 * Custom keys are `deals.cf_<n>` / `contacts.cf_<n>`; on the page they are
 * posted as `deal_cf_<n>` / `contact_cf_<n>`, since PHP turns a dot in a
 * posted name into an underscore and Laravel's validator reads one as nesting.
 */
final class LeadFormFields
{
    public const BUILT_IN = ['name', 'email', 'phone', 'organization', 'message'];

    /** host key => the prefix of its fields' posted names */
    public const HOSTS = ['deals' => 'deal', 'contacts' => 'contact'];

    public const MAX_FIELDS = 30;

    public function __construct(
        private ProjectCustomFieldsUseCase $customFields,
        private FieldTypeRegistry $types,
    ) {}

    /**
     * What this editor may put on a form, labelled in the current locale.
     *
     * @return array{built_in: array<int, array<string, mixed>>, custom: array<int, array<string, mixed>>}
     */
    public function options(FieldViewer $editor): array
    {
        $builtIn = array_map(fn (string $key) => [
            'key' => $key,
            'type' => self::builtInType($key),
            'label' => __('leads.fields.'.$key),
        ], self::BUILT_IN);

        $custom = [];
        foreach ($this->catalogue($editor) as $key => $row) {
            $custom[] = [
                'key' => $key,
                'host' => explode('.', $key, 2)[0],
                'type' => $row['type'],
                'label' => (string) $row['label'],
                'options' => $this->selectOptions($row),
            ];
        }

        return ['built_in' => $builtIn, 'custom' => $custom];
    }

    /**
     * The form's field list as it will be stored: known keys only, once each,
     * `name` always present and required, and an e-mail or a phone to reply
     * to.
     *
     * @param  array<int, mixed>  $fields  as posted
     * @param  array<int, string>  $existingKeys  keys already on the stored form
     * @return array<int, array{key: string, required: bool, label: ?string}>
     *
     * @throws ValidationException
     */
    public function normalise(array $fields, FieldViewer $editor, array $existingKeys = []): array
    {
        $allowed = array_flip([...self::BUILT_IN, ...array_keys($this->catalogue($editor)), ...$existingKeys]);
        $seen = [];
        $out = [];
        $errors = [];

        foreach (array_values($fields) as $i => $field) {
            $key = is_array($field) ? (string) ($field['key'] ?? '') : '';

            if (! isset($allowed[$key]) || (! in_array($key, self::BUILT_IN, true) && preg_match('/^(deals|contacts)\.cf_\d+$/', $key) !== 1)) {
                $errors["fields.{$i}.key"] = __('leads.errors.unknown_field');

                continue;
            }

            if (isset($seen[$key])) {
                $errors["fields.{$i}.key"] = __('leads.errors.duplicate_field');

                continue;
            }

            $seen[$key] = true;
            $label = trim((string) ($field['label'] ?? ''));

            $out[] = [
                'key' => $key,
                'required' => $key === 'name' || (bool) ($field['required'] ?? false),
                'label' => $label === '' ? null : mb_substr($label, 0, 200),
            ];
        }

        if (! isset($seen['name'])) {
            array_unshift($out, ['key' => 'name', 'required' => true, 'label' => null]);
        }

        if (! isset($seen['email']) && ! isset($seen['phone'])) {
            $errors['fields'] = __('leads.errors.contact_field_needed');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /**
     * The fields as the page shows them and the server receives them, in the
     * current locale (the caller sets the form's).
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolve(LeadForm $form): array
    {
        $catalogue = $this->catalogue(FieldViewer::system());
        $out = [];

        foreach ((array) $form->fields as $field) {
            $key = (string) ($field['key'] ?? '');
            $label = isset($field['label']) && $field['label'] !== '' ? (string) $field['label'] : null;

            if (in_array($key, self::BUILT_IN, true)) {
                $out[] = [
                    'key' => $key,
                    'input' => $key,
                    'type' => self::builtInType($key),
                    'label' => $label ?? __('leads.fields.'.$key),
                    'required' => $key === 'name' || (bool) ($field['required'] ?? false),
                    'help' => null,
                    'options' => [],
                    'host' => null,
                    'column' => null,
                    'row' => null,
                ];

                continue;
            }

            $row = $catalogue[$key] ?? null;

            if ($row === null) {
                continue;
            }

            [$host, $column] = explode('.', $key, 2);

            $out[] = [
                'key' => $key,
                'input' => self::HOSTS[$host].'_'.$column,
                'type' => (string) $row['type'],
                'label' => $label ?? (string) $row['label'],
                'required' => (bool) ($field['required'] ?? false),
                'help' => $row['help_text'] ?? null,
                'options' => $this->selectOptions($row),
                'host' => $host,
                'column' => $column,
                'row' => $row,
            ];
        }

        return $out;
    }

    /**
     * Validation rules and attribute names for a submission, by posted name.
     *
     * @param  array<int, array<string, mixed>>  $resolved
     * @return array{0: array<string, array<int, string>>, 1: array<string, string>}
     */
    public function rules(array $resolved): array
    {
        $rules = [];
        $names = [];

        foreach ($resolved as $field) {
            $base = match ($field['key']) {
                'name' => ['string', 'max:255'],
                'email' => ['string', 'email', 'max:255'],
                'phone' => ['string', 'max:40', 'regex:/^\+?[0-9\s().\/-]{6,40}$/'],
                'organization' => ['string', 'max:255'],
                'message' => ['string', 'max:5000'],
                default => $this->customRules($field),
            };

            if ($field['type'] === 'checkbox' && $field['required']) {
                // A required tick box means "must be ticked"; `required`
                // alone would let an unticked "0" through.
                $rules[$field['input']] = ['accepted'];
            } else {
                $rules[$field['input']] = [$field['required'] ? 'required' : 'nullable', ...$base];
            }

            $names[$field['input']] = (string) $field['label'];
        }

        return [$rules, $names];
    }

    /**
     * What the validated input writes where.
     *
     * @param  array<int, array<string, mixed>>  $resolved
     * @param  array<string, mixed>  $validated
     * @return array{contact: array<string, ?string>, message: ?string, contact_custom: array<string, mixed>, deal_custom: array<string, mixed>}
     */
    public function split(array $resolved, array $validated): array
    {
        $contact = [];
        $message = null;
        $custom = ['contacts' => [], 'deals' => []];

        foreach ($resolved as $field) {
            $value = $validated[$field['input']] ?? null;

            if ($field['host'] !== null) {
                if ($value !== null && $value !== '') {
                    $custom[$field['host']][$field['column']] = $field['type'] === 'checkbox' ? (int) filter_var($value, FILTER_VALIDATE_BOOLEAN) : $value;
                }

                continue;
            }

            $text = $value === null ? null : trim((string) $value);
            $text = $text === '' ? null : $text;

            if ($field['key'] === 'message') {
                $message = $text;
            } else {
                $contact[$field['key']] = $text;
            }
        }

        return [
            'contact' => $contact,
            'message' => $message,
            'contact_custom' => $custom['contacts'],
            'deal_custom' => $custom['deals'],
        ];
    }

    public static function builtInType(string $key): string
    {
        return match ($key) {
            'email' => 'email',
            'phone' => 'tel',
            'message' => 'textarea',
            default => 'text',
        };
    }

    /**
     * Custom fields this viewer may write, keyed `<host>.<column>`, whose
     * type this build knows.
     *
     * @return array<string, array<string, mixed>>
     */
    private function catalogue(FieldViewer $viewer): array
    {
        $out = [];

        foreach (array_keys(self::HOSTS) as $host) {
            foreach ($this->customFields->writableFields($host, $viewer) as $row) {
                if ($this->types->get((string) $row['type']) !== null && preg_match('/^cf_\d+$/', (string) $row['column']) === 1) {
                    $out[$host.'.'.$row['column']] = $row;
                }
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $field a resolved custom field */
    private function customRules(array $field): array
    {
        $row = $field['row'];
        $rules = $this->types->get($field['type'])?->validationRules((bool) ($row['is_filterable'] ?? false), $row) ?? ['string'];
        $rules = array_values(array_filter($rules, fn ($r) => $r !== 'nullable'));

        if (! empty($row['pattern'])) {
            $rules[] = 'regex:'.$row['pattern'];
        }

        return $rules;
    }

    /**
     * A select field's choices in the current locale.
     *
     * @param  array<string, mixed>  $row
     * @return array<int, array{value: string, label: string}>
     */
    private function selectOptions(array $row): array
    {
        if (($row['type'] ?? null) !== 'select') {
            return [];
        }

        $select = new SelectType;
        $locale = app()->getLocale();
        $out = [];

        foreach (($row['items']['options'] ?? []) as $option) {
            if (is_array($option) && isset($option['key'])) {
                $out[] = ['value' => (string) $option['key'], 'label' => $select->toText($option['key'], $locale, $row)];
            }
        }

        return $out;
    }
}
