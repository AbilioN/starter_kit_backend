<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Tells the deal's owner what became of a proposal (root docs/32 §4.2,
 * §4.3): accepted, declined, or accepted on a date someone took meanwhile.
 * In-app only, rendered in the recipient's language (set by the sender with
 * ->locale()).
 *
 * Deliberately NOT ShouldQueue: it is sent while the `tenant` connection
 * points at this tenant's database.
 */
class ProposalAnsweredNotification extends Notification
{
    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const DATE_TAKEN = 'date_taken';

    public function __construct(
        private string $what,
        private string $proposalId,
        private string $number,
        private string $title,
        private string $client,
        private ?string $detail = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $replace = ['number' => $this->number, 'title' => $this->title, 'client' => $this->client, 'detail' => $this->detail ?? ''];

        return [
            'title' => __('proposals.notifications.'.$this->what.'_title', $replace),
            'message' => trim(__('proposals.notifications.'.$this->what.'_message', $replace)),
            'action_url' => '/proposals/'.$this->proposalId,
        ];
    }
}
