<?php

namespace App\Application\Leads;

use App\Application\Services\TenantApiUrls;
use App\Models\Admin;
use App\Models\LeadForm;
use App\Models\Pipeline;

/**
 * A lead form as the panel reads it (root docs/35 §4), with the addresses
 * the tenant shares and the names of what it points at.
 */
final class LeadFormPresenter
{
    public function __construct(private TenantApiUrls $urls) {}

    /** @return array{page: string, embed_script: string, submit: string} */
    public function urls(LeadForm $form): array
    {
        $base = '/forms/'.$form->public_key;

        return [
            'page' => $this->urls->to($base),
            'embed_script' => $this->urls->to($base.'/embed.js'),
            'submit' => $this->urls->to($base),
        ];
    }

    /** @return array<string, mixed> */
    public function present(LeadForm $form): array
    {
        $pipeline = $form->pipeline_id === null ? null : Pipeline::query()->find($form->pipeline_id);
        $admin = $form->assigned_admin_id === null ? null : Admin::query()->find($form->assigned_admin_id);

        return [
            'id' => (string) $form->id,
            'name' => $form->name,
            'locale' => $form->locale,
            'is_active' => (bool) $form->is_active,
            'pipeline' => $pipeline === null ? null : [
                'id' => (string) $pipeline->id,
                'name' => $pipeline->name,
                'is_active' => (bool) $pipeline->is_active,
            ],
            'assigned_admin' => $admin === null ? null : [
                'id' => (string) $admin->id,
                'name' => $admin->name,
                'is_active' => (bool) $admin->is_active,
            ],
            'notify_by_email' => (bool) $form->notify_by_email,
            // Rebuilt key by key: a MySQL JSON column hands an object back
            // with its keys reordered.
            'fields' => array_map(fn (array $field) => [
                'key' => (string) ($field['key'] ?? ''),
                'required' => (bool) ($field['required'] ?? false),
                'label' => isset($field['label']) && $field['label'] !== '' ? (string) $field['label'] : null,
            ], array_values((array) $form->fields)),
            'texts' => array_merge(array_fill_keys(LeadFormTexts::KEYS, null), array_intersect_key((array) $form->texts, array_flip(LeadFormTexts::KEYS))),
            'redirect_url' => $form->redirect_url,
            'public_key' => $form->public_key,
            'urls' => $this->urls($form),
            'submissions_count' => (int) ($form->submissions_count ?? $form->submissions()->count()),
            'last_submission_at' => $this->lastSubmission($form),
            'created_at' => $form->created_at?->toIso8601String(),
            'updated_at' => $form->updated_at?->toIso8601String(),
        ];
    }

    private function lastSubmission(LeadForm $form): ?string
    {
        $value = $form->submissions_max_created_at ?? $form->submissions()->max('created_at');

        return $value === null ? null : \Illuminate\Support\Carbon::parse($value)->toIso8601String();
    }
}
