<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * A reminder to staff in the panel's bell (root docs/33 §2.2): a hold about
 * to end or lapsed, a proposal expired unanswered, a charge overdue. The
 * text arrives already in the recipient's language, the same words the
 * e-mail copy uses.
 *
 * Deliberately NOT ShouldQueue, like the other bell notifications: it is
 * written in the reminder run's transaction, beside the ledger row, while
 * the `tenant` connection points at this tenant's database.
 */
class ReminderNotification extends Notification
{
    public function __construct(
        private string $kind,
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
            'kind' => $this->kind,
            'title' => $this->title,
            'message' => $this->message,
            'action_url' => $this->actionUrl,
        ];
    }
}
