<?php

namespace App\Application\UseCases\Leads;

use App\Application\CustomFields\FieldViewer;
use App\Application\Leads\LeadFormFields;
use App\Application\Leads\LeadFormTexts;
use App\Application\Leads\LeadNotifier;
use App\Application\Services\TenantLocales;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\Leads\LeadFormUnavailableException;
use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Models\Pipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A visitor sent one of the tenant's website forms (root docs/35 §1).
 *
 * - **Always a new contact** (source `form`, consent recorded), never one
 *   found by e-mail: nobody checked who filled the form in, and attaching it
 *   would let anyone write onto a client's record. A match is flagged by
 *   PossibleDuplicates instead.
 * - The deal opens through OpenInquiryUseCase, like the platform's inquiry:
 *   the entry stage of the form's pipeline (or the default one), assigned to
 *   the form's responsible person while they are active.
 * - **The same lead twice within 10 minutes is one lead** (a double click, a
 *   refresh). The form's row is locked first, so two identical posts at the
 *   same moment cannot both get through.
 *
 * The caller sets the form's language first: labels and validation messages
 * are the visitor's. The deal title and the activity are staff-facing, so
 * they are written in the tenant's default language.
 */
final class ReceiveLeadUseCase
{
    public const ACCEPTED = 'accepted';

    public const REPEAT = 'repeat';

    public const REPEAT_WINDOW_MINUTES = 10;

    public function __construct(
        private OpenInquiryUseCase $opener,
        private LeadFormFields $fields,
        private LeadFormTexts $texts,
        private LeadNotifier $notifier,
        private ProjectCustomFieldsUseCase $customFields,
        private TenantLocales $locales,
    ) {}

    /**
     * @param  array<string, mixed>  $input  as posted
     * @param  array{page_url?: ?string, utm?: array<string, string>}  $context
     * @return string self::ACCEPTED or self::REPEAT
     *
     * @throws ValidationException
     * @throws LeadFormUnavailableException
     */
    public function execute(LeadForm $form, array $input, array $context = []): string
    {
        $resolved = $this->fields->resolve($form);
        [$rules, $names] = $this->fields->rules($resolved);
        $rules['consent'] = ['accepted'];
        $names['consent'] = (string) __('leads.fields.consent');

        $validator = Validator::make($input, $rules);
        $validator->setAttributeNames($names);
        $parts = $this->fields->split($resolved, $validator->validate());

        $email = $parts['contact']['email'] ?? null;
        $phone = $parts['contact']['phone'] ?? null;

        if ($email === null && $phone === null) {
            $asked = array_column($resolved, 'key');
            throw ValidationException::withMessages([
                (in_array('email', $asked, true) ? 'email' : 'phone') => __('leads.page.contact_needed'),
            ]);
        }

        $fingerprint = sha1(implode('|', [
            $form->id,
            mb_strtolower((string) $email),
            (string) Contact::normalizePhone($phone),
            trim((string) $parts['message']),
        ]));

        $deal = DB::transaction(function () use ($form, $parts, $fingerprint, $context) {
            LeadForm::query()->whereKey($form->id)->lockForUpdate()->first();

            $repeat = LeadSubmission::query()
                ->where('lead_form_id', $form->id)
                ->where('fingerprint', $fingerprint)
                ->where('created_at', '>=', now()->subMinutes(self::REPEAT_WINDOW_MINUTES))
                ->exists();

            if ($repeat) {
                return null;
            }

            $preferred = $form->pipeline_id === null ? null : Pipeline::query()->find($form->pipeline_id);
            $stage = $this->opener->entryStage($preferred) ?? throw new LeadFormUnavailableException('no_pipeline');

            // A responsible person deactivated since leaves the deal unassigned,
            // so the owner hears of it instead of nobody.
            $assignee = $form->assigned_admin_id === null ? null
                : Admin::query()->where('is_active', true)->find($form->assigned_admin_id)?->id;
            $assignee = $assignee === null ? null : (string) $assignee;

            $contact = new Contact([
                'name' => $parts['contact']['name'] ?? '',
                'email' => $parts['contact']['email'] ?? null,
                'phone' => $parts['contact']['phone'] ?? null,
                'organization' => $parts['contact']['organization'] ?? null,
                'locale' => $form->locale,
                'source' => 'form',
                // Assigned like the deal, so the person who answers for the
                // lead can open the contact too.
                'assigned_admin_id' => $assignee,
                'consent_given_at' => now(),
                'consent_source' => 'form',
            ]);
            $contact->setTenantFieldValues($parts['contact_custom'], $this->customFields->writableColumns('contacts', FieldViewer::system()));
            $contact->save();

            $staff = $this->locales->default();

            $deal = $this->opener->execute($contact, $stage, [
                'title' => __('leads.deal_title', ['name' => $contact->name], $staff),
                'source' => 'form',
                'via' => 'form',
                'message' => $parts['message'] ?? __('leads.activity_no_message', ['form' => $form->name], $staff),
                'assigned_admin_id' => $assignee,
            ], $parts['deal_custom'], $this->customFields->writableColumns('deals', FieldViewer::system()));

            LeadSubmission::create([
                'lead_form_id' => $form->id,
                'contact_id' => $contact->id,
                'deal_id' => $deal->id,
                'fingerprint' => $fingerprint,
                'page_url' => $context['page_url'] ?? null,
                'utm' => ($context['utm'] ?? []) ?: null,
                'consent_text' => $this->texts->resolve($form)['consent_label'],
                'created_at' => now(),
            ]);

            DB::afterCommit(fn () => $this->notifier->leadArrived($form, $deal, $contact, $parts['message']));

            return $deal;
        });

        return $deal instanceof Deal ? self::ACCEPTED : self::REPEAT;
    }
}
