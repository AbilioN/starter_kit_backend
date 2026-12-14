<?php

namespace App\Application\UseCases\Leads;

use App\Application\UseCases\Crm\MoveDealToStageUseCase;
use App\Helpers\Settings;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;

/**
 * The one way an inquiry becomes a deal, whichever door it came through: the
 * platform's directory (root docs/29 §5.2) or a form on the tenant's own
 * website (docs/35 §1.4). Both open the deal at a pipeline's entry stage and
 * store the person's words as an incoming `message` activity, so the two
 * paths into the pipeline cannot drift apart.
 *
 * It runs inside the caller's transaction and notifies nobody: who is told,
 * and how, is the caller's.
 */
class OpenInquiryUseCase
{
    public function __construct(private MoveDealToStageUseCase $move) {}

    /**
     * @param  array{title: string, source: string, via: string, message?: ?string, assigned_admin_id?: ?string}  $opening
     * @param  array<string, mixed>  $custom  cf_<n> => value, written only where `$writableColumns` allows
     * @param  array<int, string>  $writableColumns
     */
    public function execute(Contact $contact, PipelineStage $stage, array $opening, array $custom = [], array $writableColumns = []): Deal
    {
        $deal = new Deal([
            'contact_id' => $contact->id,
            'title' => mb_substr($opening['title'], 0, 255),
            'currency' => (string) Settings::get('crm.currency', 'EUR'),
            'source' => $opening['source'],
            'assigned_admin_id' => $opening['assigned_admin_id'] ?? null,
            ...$this->move->initialState($stage),
        ]);

        if ($custom !== []) {
            $deal->setTenantFieldValues($custom, $writableColumns);
        }

        $deal->save();

        Activity::create([
            'contact_id' => $contact->id,
            'deal_id' => $deal->id,
            'kind' => 'message',
            'direction' => 'in',
            'via' => $opening['via'],
            'occurred_at' => now(),
            'body' => $opening['message'] ?? null,
        ]);

        return $deal;
    }

    /**
     * Where an inquiry lands: the entry stage of `$preferred` while it is
     * active, else of the default pipeline, else of the first active one.
     * Null when the tenant has no active pipeline at all.
     */
    public function entryStage(?Pipeline $preferred = null): ?PipelineStage
    {
        $pipeline = ($preferred !== null && $preferred->is_active ? $preferred : null)
            ?? Pipeline::query()->where('is_default', true)->where('is_active', true)->first()
            ?? Pipeline::query()->where('is_active', true)->orderBy('position')->first();

        return $pipeline?->entryStage();
    }
}
