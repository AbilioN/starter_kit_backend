<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An e-mail to the person a proposal is for (root docs/32 §4): "a proposal
 * is waiting" or "your acceptance is recorded", rendered before dispatch
 * from the tenant's `proposal_sent` / `proposal_accepted` template in the
 * person's language. Mail only, to an address (Notification::route): the
 * person is a contact, not an account of this CRM.
 */
class ProposalEmailNotification extends Notification implements ShouldQueue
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
