<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * The bell for a lead from one of the tenant's own website forms (root
 * docs/35 §6), already written in the recipient's language.
 *
 * Deliberately NOT ShouldQueue, like NewInquiryNotification: it is sent while
 * the `tenant` connection points at this tenant's database, and a queued
 * worker would not know which database to write the row to.
 */
class NewLeadNotification extends Notification
{
    public function __construct(
        private string $title,
        private string $message,
        private string $actionUrl,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => 'lead',
            'title' => $this->title,
            'message' => $this->message,
            'action_url' => $this->actionUrl,
        ];
    }
}
