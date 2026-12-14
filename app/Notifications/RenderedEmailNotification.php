<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An e-mail rendered before dispatch, sent in the tenant's name. Mail only,
 * to an address (Notification::route), because the person is often a
 * contact rather than an account of this CRM.
 *
 * Used for:
 * - the proposal e-mails (root docs/32 §4), from the tenant's
 *   `proposal_sent` / `proposal_accepted` templates;
 * - the reminders (root docs/33): customers' from the tenant's
 *   `reminder_*` templates, staff's from the product's texts.
 *
 * The subject and body are final when queued, so the job needs no tenant
 * database.
 */
class RenderedEmailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private string $subject,
        private string $htmlBody,
        private ?string $tenantName = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->from(config('mail.from.address'), $this->tenantName ?? config('app.name'))
            ->subject($this->subject)
            ->view('emails.rendered-template', ['html' => $this->htmlBody]);
    }
}
