<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Tells the tenant owner that someone wrote from the platform's directory
 * (root docs/29 §5.2). In-app only.
 *
 * Deliberately NOT ShouldQueue, like TenantImpersonatedNotification: it is
 * sent while the `tenant` connection points at this tenant's database, and a
 * queued worker would not know which database to write the row to.
 */
class NewInquiryNotification extends Notification
{
    public function __construct(
        private string $contactId,
        private string $name,
        private string $message,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => __('platform.notifications.inquiry_title', ['name' => $this->name]),
            'message' => __('platform.notifications.inquiry_message', [
                'name' => $this->name,
                'excerpt' => Str::limit(preg_replace('/\s+/', ' ', $this->message) ?? '', 140),
            ]),
            'action_url' => '/contacts/'.$this->contactId,
        ];
    }
}
