<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Tells the deal's owner that the client sent the event's menu for approval
 * (root docs/30 §4.4). In-app only, on the channel NewInquiryNotification
 * uses, rendered in the recipient's language (set by the sender with
 * ->locale()).
 *
 * Deliberately NOT ShouldQueue, like NewInquiryNotification: it is sent
 * while the `tenant` connection points at this tenant's database.
 */
class MenuSubmittedNotification extends Notification
{
    public function __construct(
        private string $bookingId,
        private string $event,
        private string $client,
        private string $date,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => __('menus.notifications.submitted_title', ['event' => $this->event]),
            'message' => __('menus.notifications.submitted_message', [
                'client' => $this->client,
                'event' => $this->event,
                'date' => $this->date,
            ]),
            'action_url' => '/events/'.$this->bookingId,
        ];
    }
}
