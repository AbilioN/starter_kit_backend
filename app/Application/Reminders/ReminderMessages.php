<?php

namespace App\Application\Reminders;

use App\Application\Platform\PlatformUrls;
use App\Application\Proposals\ProposalFormat;
use App\Application\Proposals\ProposalLanguage;
use App\Application\Services\PanelUrls;
use App\Application\Services\TenantClock;
use App\Application\UseCases\Template\RenderSystemTemplateUseCase;
use App\Domain\Plans\PlanSummaryCalculator;
use App\Models\Contact;
use App\Models\PaymentCharge;
use App\Models\Proposal;
use App\Models\ResourceBooking;
use App\Models\Tenant;
use Carbon\CarbonInterface;

/**
 * What a reminder says (root docs/33 §2, §5), rendered before anything is
 * written, so a render that fails leaves no trace and the next run tries
 * again.
 *
 * - The customer's e-mail comes from the tenant's `reminder_*` template, in
 *   the proposal's or the contact's language, values typed by someone
 *   escaped in the body.
 * - Staff text is the product's (`lang/<locale>/reminders.php`), in the
 *   recipient's language.
 *
 * A booking's days are stored as UTC midnights and read as calendar dates,
 * as everywhere else; only true instants (a hold's end, a deadline) are
 * shown in the tenant's time zone.
 */
class ReminderMessages
{
    public function __construct(
        private RenderSystemTemplateUseCase $templates,
        private ProposalLanguage $language,
        private PlatformUrls $urls,
        private PanelUrls $panel,
        private TenantClock $clock,
    ) {}

    /** The person a customer reminder goes to. */
    public function contactOf(DueReminder $reminder): ?Contact
    {
        return match (true) {
            $reminder->subject instanceof Proposal => $reminder->subject->deal?->contact,
            $reminder->subject instanceof PaymentCharge => $reminder->subject->booking?->deal?->contact,
            $reminder->subject instanceof ResourceBooking => $reminder->subject->deal?->contact,
            default => null,
        };
    }

    /** The deal a reminder is about, for picking who answers for it. */
    public function dealOf(DueReminder $reminder): ?\App\Models\Deal
    {
        return match (true) {
            $reminder->subject instanceof Proposal => $reminder->subject->deal,
            $reminder->subject instanceof PaymentCharge => $reminder->subject->booking?->deal,
            $reminder->subject instanceof ResourceBooking => $reminder->subject->deal,
            default => null,
        };
    }

    /** @return array{subject: string, body: string} */
    public function customer(DueReminder $reminder, Contact $contact, Tenant $tenant): array
    {
        $subject = $reminder->subject;
        $locale = $subject instanceof Proposal ? $this->language->of($subject) : $this->language->forContact($contact);
        $values = ['name' => (string) $contact->name];

        if ($subject instanceof Proposal) {
            $values += [
                'proposal_title' => (string) $subject->title,
                'proposal_number' => $subject->number.' v'.$subject->version,
                'total' => ProposalFormat::money($subject->total, (string) $subject->currency, $locale),
                'valid_until' => ProposalFormat::date($subject->valid_until, $locale),
                'action_url' => $this->urls->portalProposal($tenant->subdomain, (string) $subject->id),
            ];
        } elseif ($subject instanceof ResourceBooking) {
            $values += [
                'event' => $this->eventName($subject),
                'event_date' => ProposalFormat::dateRange($subject->starts_at, $this->lastDay($subject), $locale),
                'closes_on' => ProposalFormat::date($this->clock->local($reminder->until), $locale),
                'action_url' => $this->urls->portalEvent($tenant->subdomain, (string) $subject->id, 'menu'),
            ];
        } elseif ($subject instanceof PaymentCharge) {
            $booking = $subject->booking;
            $values += [
                'event' => $this->eventName($booking),
                'event_date' => ProposalFormat::dateRange($booking->starts_at, $this->lastDay($booking), $locale),
                'description' => (string) $subject->description,
                'amount' => $this->money($subject, $locale),
                'due_on' => ProposalFormat::date($subject->due_on, $locale),
                'action_url' => $this->urls->portalEvent($tenant->subdomain, (string) $booking->id, 'payments'),
            ];
        }

        $rendered = $this->templates->execute(ReminderKinds::TEMPLATES[$reminder->kind], $values, $locale, array_map(
            fn (string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $values,
        ));

        return ['subject' => $rendered['subject'], 'body' => $rendered['body']];
    }

    /**
     * The staff text, and the panel path the bell opens.
     *
     * @return array{title: string, message: string, path: string}
     */
    public function staff(DueReminder $reminder, string $locale): array
    {
        $subject = $reminder->subject;
        $t = fn (string $key, array $replace) => __('reminders.staff.'.$key, $replace, $locale);

        if ($subject instanceof ResourceBooking) {
            $name = $reminder->kind === ReminderKinds::STAFF_HOLD_EXPIRING ? 'hold_expiring' : 'hold_lapsed';
            $replace = [
                'space' => (string) ($subject->resource?->name ?? ''),
                'date' => ProposalFormat::dateRange($subject->starts_at, $this->lastDay($subject), $locale),
                'event' => $this->eventName($subject),
                'when' => ProposalFormat::dateTime($this->clock->local($subject->hold_expires_at), $locale),
            ];

            return ['title' => $t("{$name}.title", $replace), 'message' => $t("{$name}.message", $replace), 'path' => '/events/'.$subject->id];
        }

        if ($subject instanceof Proposal) {
            $replace = [
                'number' => $subject->number.' v'.$subject->version,
                'title' => (string) $subject->title,
                'client' => (string) ($subject->deal?->contact?->name ?? ''),
                'valid_until' => ProposalFormat::date($subject->valid_until, $locale),
            ];
            // Its hold lapsed with it (root docs/32 §11.3, decision 5).
            $booking = $subject->booking;
            $heldDate = $booking !== null && ($booking->state === ResourceBooking::HELD || $booking->release_reason === 'expired');

            return [
                'title' => $t('proposal_expired.title', $replace),
                'message' => $t($heldDate ? 'proposal_expired.message_with_date' : 'proposal_expired.message', $replace),
                'path' => '/proposals/'.$subject->id,
            ];
        }

        /** @var PaymentCharge $subject */
        $booking = $subject->booking;
        $replace = [
            'client' => (string) ($booking?->deal?->contact?->name ?? ''),
            'description' => (string) $subject->description,
            'amount' => $this->money($subject, $locale),
            'event' => $this->eventName($booking),
            'due_on' => ProposalFormat::date($subject->due_on, $locale),
        ];

        return [
            'title' => $t('charge_overdue.title', $replace),
            'message' => $t('charge_overdue.message', $replace),
            'path' => '/events/'.$booking?->id.'?tab=payments',
        ];
    }

    /**
     * The staff e-mail: the bell's text, a link into the panel and why it
     * came. Everything in it is escaped.
     *
     * @param  array{title: string, message: string, path: string}  $text
     * @return array{subject: string, body: string}
     */
    public function staffEmail(array $text, Tenant $tenant, string $locale): array
    {
        $e = fn (string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $url = $this->panel->to($tenant->subdomain, $text['path']);

        return [
            'subject' => $text['title'],
            'body' => '<p>'.$e($text['message']).'</p>'
                .'<p><a href="'.$e($url).'">'.$e(__('reminders.email.open', [], $locale)).'</a></p>'
                .'<p style="color:#6b7280; font-size:12px;">'.$e(__('reminders.email.footer', ['company' => (string) $tenant->name], $locale)).'</p>',
        ];
    }

    private function eventName(?ResourceBooking $booking): string
    {
        return (string) ($booking?->title ?? $booking?->deal?->title ?? $booking?->resource?->name ?? '');
    }

    /** The last day a booking covers: it ends at the midnight after it. */
    private function lastDay(ResourceBooking $booking): ?CarbonInterface
    {
        return $booking->ends_at?->copy()->subSecond();
    }

    private function money(PaymentCharge $charge, string $locale): string
    {
        return ProposalFormat::money(PlanSummaryCalculator::money(PlanSummaryCalculator::cents($charge->amount)), (string) $charge->currency, $locale);
    }
}
