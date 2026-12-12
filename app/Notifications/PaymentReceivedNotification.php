<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Tells the deal's owner that a client paid a charge in the portal (root
 * docs/31 §4.4) — a simulated payment, and the text says so. In-app only,
 * on the channel and to the recipient MenuSubmittedNotification uses,
 * rendered in the recipient's language (set by the sender with ->locale()).
 *
 * Deliberately NOT ShouldQueue: it is sent while the `tenant` connection
 * points at this tenant's database.
 */
class PaymentReceivedNotification extends Notification
{
    public function __construct(
        private string $bookingId,
        private string $event,
        private string $client,
        private string $description,
        private string $amount,
        private string $currency,
        private string $reference,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => __('payments.notifications.received_title', ['event' => $this->event]),
            'message' => __('payments.notifications.received_message', [
                'client' => $this->client,
                'amount' => $this->amount,
                'currency' => $this->currency,
                'description' => $this->description,
                'event' => $this->event,
                'reference' => $this->reference,
            ]),
            'action_url' => '/events/'.$this->bookingId,
        ];
    }
}
