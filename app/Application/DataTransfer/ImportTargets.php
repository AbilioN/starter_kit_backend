<?php

namespace App\Application\DataTransfer;

use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\CustomFields\CustomFieldHostRegistry;
use App\Helpers\Settings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What a spreadsheet column can be mapped to, for one person.
 *
 * The entity's own columns, then every tenant-defined field this person may
 * WRITE — asked of the projector, so a hidden or read-only field is never a
 * target, exactly as it is never a control on the form. An import is a form
 * filled in fifty thousand times; it must not be a way around the form.
 */
class ImportTargets
{
    public function __construct(
        private ProjectCustomFieldsUseCase $projector,
        private CustomFieldHostRegistry $customHosts,
    ) {}

    /**
     * @return array<int, array{key: string, label: string, type: string, required: bool, defaultable: bool, custom: bool}>
     */
    public function forViewer(TransferHostInterface $host, FieldViewer $viewer): array
    {
        $targets = [];

        foreach ($host->importTargets() as $target) {
            $targets[] = [
                'key' => $target['key'],
                'label' => __("data-transfer.targets.{$host->key()}.{$target['key']}"),
                'type' => $target['type'],
                'required' => $target['required'],
                'defaultable' => (bool) ($target['defaultable'] ?? false),
                'custom' => false,
            ];
        }

        foreach ($this->customFields($host, $viewer) as $field) {
            $targets[] = [
                'key' => $field['column'],
                'label' => (string) ($field['label'] ?: $field['column']),
                'type' => (string) $field['type'],
                'required' => $this->requiredFor($field, $viewer),
                'defaultable' => false,
                'custom' => true,
            ];
        }

        return $targets;
    }

    /**
     * The writable custom fields, as whole definition rows (the converter
     * needs a select's options).
     *
     * @return array<string, array<string, mixed>> column => field
     */
    public function customFields(TransferHostInterface $host, FieldViewer $viewer): array
    {
        $customHost = $this->customHosts->get($host->key());

        // Absence means ON, as everywhere else for feature flags.
        if ($customHost === null || ! (bool) Settings::get($customHost->featureFlag(), true)) {
            return [];
        }

        $fields = [];

        foreach ($this->projector->writableFields($host->key(), $viewer) as $field) {
            $fields[$field['column']] = $field;
        }

        return $fields;
    }

    /**
     * A first guess at the mapping, from the header row.
     *
     * Compared without case, accents or punctuation against each target's
     * key and its label in the reader's language — "E-mail", "email" and
     * "EMAIL" all land on the same field. Only a guess: the screen shows it
     * and the person corrects it.
     *
     * @param  array<int, string|null>  $columns
     * @param  array<int, array<string, mixed>>  $targets
     * @return array<string, string> column index => target key
     */
    public function suggest(array $columns, array $targets): array
    {
        $byName = [];

        foreach ($targets as $target) {
            foreach ([$target['key'], $target['label'], ...$this->synonyms($target['key'])] as $name) {
                $byName[$this->normalise((string) $name)] ??= $target['key'];
            }
        }

        $suggestion = [];
        $used = [];

        foreach ($columns as $index => $column) {
            $key = $byName[$this->normalise((string) $column)] ?? null;

            if ($key !== null && ! isset($used[$key])) {
                $suggestion[(string) $index] = $key;
                $used[$key] = true;
            }
        }

        return $suggestion;
    }

    /**
     * Checks a submitted mapping and its options before any row is read.
     *
     * Everything that would make EVERY row fail is refused here, once, rather
     * than reported fifty thousand times by the dry run: a required field
     * nobody mapped, a column mapped twice, a target that does not exist for
     * this person.
     *
     * @param  array<string, mixed>  $mapping  column index => target key
     * @param  array<string, mixed>  $options
     * @param  array<int, array<string, mixed>>  $targets
     *
     * @throws ValidationException
     */
    public function assertValid(TransferHostInterface $host, array $mapping, array $options, array $targets, int $columnCount): void
    {
        $errors = [];
        $byKey = [];

        foreach ($targets as $target) {
            $byKey[$target['key']] = $target;
        }

        $seen = [];

        foreach ($mapping as $index => $key) {
            if (! ctype_digit((string) $index) || (int) $index >= $columnCount) {
                $errors["mapping.{$index}"][] = __('data-transfer.errors.unknown_column');

                continue;
            }

            if (! isset($byKey[$key])) {
                $errors["mapping.{$index}"][] = __('data-transfer.errors.unknown_target', ['target' => $key]);

                continue;
            }

            if (isset($seen[$key])) {
                $errors["mapping.{$index}"][] = __('data-transfer.errors.mapped_twice', ['field' => $byKey[$key]['label']]);
            }

            $seen[$key] = true;
        }

        $choices = $host->defaultChoices();

        foreach ($targets as $target) {
            $default = $options['defaults'][$target['key']] ?? null;

            if ($default !== null) {
                $ids = array_column($choices[$target['key']] ?? [], 'id');

                if (! $target['defaultable'] || ! in_array($default, $ids, true)) {
                    $errors["options.defaults.{$target['key']}"][] = __('data-transfer.errors.unknown_default', ['field' => $target['label']]);
                }
            }

            if ($target['required'] && ! isset($seen[$target['key']]) && $default === null) {
                $errors['mapping'][] = __('data-transfer.errors.required_unmapped', ['field' => $target['label']]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @param array<string, mixed> $field */
    private function requiredFor(array $field, FieldViewer $viewer): bool
    {
        if ((bool) ($field['is_required'] ?? false)) {
            return true;
        }

        return ! $viewer->bypass && $viewer->matches($field['required_role_ids'] ?? []);
    }

    /** @return array<int, string> */
    private function synonyms(string $key): array
    {
        return match ($key) {
            'name' => ['nome', 'nombre', 'nom', 'full name', 'nome completo'],
            'email' => ['e-mail', 'mail', 'correo', 'courriel'],
            'locale' => ['idioma', 'language', 'langue', 'lingua'],
            'title' => ['titulo', 'título', 'titre', 'assunto', 'subject'],
            'starts_at' => ['data', 'date', 'fecha', 'inicio', 'início', 'start', 'debut', 'début'],
            'start_time' => ['hora', 'heure', 'time', 'horario', 'horário'],
            'ends_at' => ['fim', 'end', 'fin', 'termino', 'término'],
            'type' => ['tipo'],
            'status' => ['situacao', 'situação', 'estado', 'statut'],
            'assigned_to' => ['responsavel', 'responsável', 'vendedor', 'owner', 'assignee'],
            'description' => ['descricao', 'descrição', 'observacoes', 'observações', 'notes', 'notas'],
            'location_address' => ['endereco', 'endereço', 'address', 'direccion', 'dirección', 'adresse'],
            'location_city' => ['cidade', 'city', 'ciudad', 'ville'],
            'location_postcode' => ['cep', 'postcode', 'zip', 'codigo postal', 'code postal'],
            'phone' => ['telefone', 'telemovel', 'telemóvel', 'celular', 'telefono', 'teléfono', 'movil', 'móvil', 'telephone', 'téléphone', 'tel', 'mobile', 'whatsapp'],
            'organization' => ['organizacao', 'organização', 'organisation', 'organizacion', 'organización', 'empresa', 'company', 'entreprise', 'societe', 'société'],
            default => [],
        };
    }

    private function normalise(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($value))) ?? '';
    }
}
