<?php

namespace App\Application\UseCases\Leads;

use App\Application\CustomFields\FieldViewer;
use App\Application\Leads\LeadFormFields;
use App\Application\Leads\LeadFormTexts;
use App\Models\Admin;
use App\Models\LeadForm;
use App\Models\Pipeline;
use Illuminate\Validation\ValidationException;

/**
 * Creates or changes a lead form (root docs/35 §4). The shapes are checked by
 * the controller; this checks what needs the tenant's data: a live pipeline,
 * an active person, and fields the editor may put on a form.
 */
final class SaveLeadFormUseCase
{
    private const SCALARS = ['name', 'locale', 'is_active', 'pipeline_id', 'assigned_admin_id', 'notify_by_email', 'redirect_url'];

    public function __construct(
        private LeadFormFields $fields,
        private LeadFormTexts $texts,
    ) {}

    /** @param array<string, mixed> $data validated */
    public function execute(?LeadForm $form, array $data, Admin $editor, FieldViewer $viewer): LeadForm
    {
        $errors = [];

        if (($data['pipeline_id'] ?? null) !== null && ! Pipeline::query()->whereKey($data['pipeline_id'])->where('is_active', true)->exists()) {
            $errors['pipeline_id'] = __('leads.errors.pipeline_inactive');
        }

        if (($data['assigned_admin_id'] ?? null) !== null && ! Admin::query()->whereKey($data['assigned_admin_id'])->where('is_active', true)->exists()) {
            $errors['assigned_admin_id'] = __('leads.errors.admin_inactive');
        }

        $attributes = array_intersect_key($data, array_flip(self::SCALARS));

        if (array_key_exists('fields', $data)) {
            try {
                $existing = $form === null ? [] : array_column((array) $form->fields, 'key');
                $attributes['fields'] = $this->fields->normalise((array) $data['fields'], $viewer, $existing);
            } catch (ValidationException $e) {
                $errors += $e->errors();
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if (array_key_exists('texts', $data)) {
            $attributes['texts'] = $this->texts->normalise((array) $data['texts']);
        }

        if ($form === null) {
            return LeadForm::create([
                'texts' => $this->texts->normalise([]),
                ...$attributes,
                'created_by_admin_id' => (string) $editor->id,
            ])->refresh();
        }

        $form->update($attributes);

        return $form->refresh();
    }
}
