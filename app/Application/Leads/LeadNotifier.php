<?php

namespace App\Application\Leads;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Events\EventOwnerNotifier;
use App\Application\Services\PanelUrls;
use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\LeadForm;
use App\Notifications\NewLeadNotification;
use App\Notifications\RenderedEmailNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells whoever answers for a new lead (root docs/35 §6): the deal's assigned
 * admin while active, else the tenant owner — the rule reminders use. The
 * bell always; e-mail unless the form turns it off. In their language.
 *
 * A possible duplicate is mentioned only when this person may read the other
 * contact. Best effort, after the commit: a failure here never undoes a lead
 * the visitor was already thanked for, and is logged rather than thrown.
 */
final class LeadNotifier
{
    public function __construct(
        private EventOwnerNotifier $owners,
        private PossibleDuplicates $duplicates,
        private FieldViewerFactory $viewers,
        private PanelUrls $panel,
    ) {}

    public function leadArrived(LeadForm $form, Deal $deal, Contact $contact, ?string $message): void
    {
        try {
            $admin = $this->owners->recipientFor($deal);

            if ($admin === null) {
                return;
            }

            $locale = $this->owners->languageOf($admin);
            $text = $this->text($form, $contact, $message, $admin, $locale);
            $path = '/deals/'.$deal->id;

            $admin->notify(new NewLeadNotification($text['title'], $text['message'], $path));
        } catch (Throwable $e) {
            Log::warning('New lead notification failed', ['deal_id' => (string) $deal->id, 'error' => $e->getMessage()]);

            return;
        }

        if (! $form->notify_by_email || ! is_string($admin->email) || $admin->email === '') {
            return;
        }

        try {
            $tenant = app('currentTenant');
            $e = fn (string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $url = $this->panel->to((string) $tenant->subdomain, $path);
            $body = '<p>'.nl2br($e($text['message'])).'</p>'
                .'<p><a href="'.$e($url).'">'.$e(__('leads.email.open', [], $locale)).'</a></p>'
                .'<p style="color:#6b7280; font-size:12px;">'.$e(__('leads.email.footer', ['company' => (string) $tenant->name], $locale)).'</p>';

            Notification::route('mail', $admin->email)->notify(new RenderedEmailNotification($text['title'], $body, (string) $tenant->name));
        } catch (Throwable $e) {
            // The bell already told them.
            Log::warning('New lead e-mail failed', ['deal_id' => (string) $deal->id, 'error' => $e->getMessage()]);
        }
    }

    /** @return array{title: string, message: string} */
    private function text(LeadForm $form, Contact $contact, ?string $message, Admin $admin, string $locale): array
    {
        $name = (string) $contact->name;
        $excerpt = Str::limit(preg_replace('/\s+/', ' ', (string) $message) ?? '', 140);

        $lines = [$excerpt === ''
            ? __('leads.notifications.message_empty', ['name' => $name], $locale)
            : __('leads.notifications.message', ['name' => $name, 'excerpt' => $excerpt], $locale)];

        $match = $this->duplicates->of($contact, $this->viewers->forAdmin($admin), 1)[0] ?? null;

        if ($match !== null) {
            $lines[] = __('leads.notifications.duplicate_'.$match['matched_on'], ['other' => $match['name']], $locale);
        }

        return [
            'title' => __('leads.notifications.title', ['form' => (string) $form->name, 'name' => $name], $locale),
            'message' => implode(' ', $lines),
        ];
    }
}
