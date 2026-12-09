<?php

namespace App\Application\Crm;

use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;

/**
 * How a contact and a deal appear in a list or on the board — the one place
 * those rows are built, so that every screen masks them the same way.
 *
 * Every row passes through ProjectCustomFieldsUseCase::mask(): a row the
 * reader may not read keeps only its host's allow-listed keys.
 */
final class CrmRows
{
    public function __construct(private ProjectCustomFieldsUseCase $customFields) {}

    /**
     * @param  iterable<int, Contact|Deal>  $records
     * @return array<string, string> admin id => name, for the assignees on these rows
     */
    public function assigneeNames(iterable $records): array
    {
        $ids = [];

        foreach ($records as $record) {
            if ($record->assigned_admin_id !== null) {
                $ids[(string) $record->assigned_admin_id] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        return Admin::query()->whereIn('id', array_keys($ids))->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(string) $id => (string) $name])->all();
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    public function contact(Contact $contact, FieldViewer $viewer, array $names, ?string $slot = 'row.secondary'): array
    {
        $row = [
            'id' => (string) $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'organization' => $contact->organization,
            'locale' => $contact->locale,
            'source' => $contact->source,
            'assigned_admin_id' => $contact->assigned_admin_id,
            'assigned_to' => $names[(string) $contact->assigned_admin_id] ?? null,
            // A contact who closed a deal and has a portal (Step 3), and one
            // whose platform account is linked (Step 2). Both false today
            // unless something set them, and both are worth a chip.
            'is_client' => $contact->user_id !== null,
            'platform_linked' => $contact->platform_account_id !== null,
            'open_deals' => (int) ($contact->open_deals_count ?? 0),
            'last_activity_at' => $contact->last_activity_at ?? null,
            'created_at' => $contact->created_at?->toIso8601String(),
            'custom' => $this->customFields->values('contacts', $contact, $viewer, $slot),
        ];

        return $this->customFields->mask('contacts', $contact, $viewer, $row);
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    public function deal(Deal $deal, FieldViewer $viewer, array $names, ?string $slot = 'card.badges'): array
    {
        $stage = $deal->stage;

        $row = [
            'id' => (string) $deal->id,
            'title' => $deal->title,
            'value' => $deal->value,
            'currency' => $deal->currency,
            'pipeline_id' => (string) $deal->pipeline_id,
            'stage_id' => (string) $deal->stage_id,
            'stage' => $stage === null ? null : [
                'id' => (string) $stage->id,
                'name' => $stage->name,
                'color' => $stage->color,
            ],
            'outcome' => $deal->won_at !== null ? 'won' : ($deal->lost_at !== null ? 'lost' : 'open'),
            // The deal's own contact, by name: whoever may read the deal is
            // working it, and a deal without its person is not workable.
            'contact' => $deal->contact === null ? null : [
                'id' => (string) $deal->contact->id,
                'name' => $deal->contact->name,
            ],
            'assigned_admin_id' => $deal->assigned_admin_id,
            'assigned_to' => $names[(string) $deal->assigned_admin_id] ?? null,
            'won_at' => $deal->won_at?->toIso8601String(),
            'lost_at' => $deal->lost_at?->toIso8601String(),
            'lost_reason' => $deal->lost_reason,
            'stage_changed_at' => $deal->stage_changed_at?->toIso8601String(),
            'created_at' => $deal->created_at?->toIso8601String(),
            'custom' => $this->customFields->values('deals', $deal, $viewer, $slot),
        ];

        return $this->customFields->mask('deals', $deal, $viewer, $row);
    }
}
