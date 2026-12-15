<?php

namespace App\Events;

use App\Domain\Entities\ChatUser;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * "A chat now exists for you": sent to the personal channel of each person a
 * chat has just appeared for, so it shows up in their list without a reload.
 *
 * That is everyone but the creator when a group is created, and the newcomer
 * when someone is added to one (from their side the chat is new). A private
 * chat does NOT send it: an empty conversation would pop up for the other
 * person the moment someone merely opened the window, so a private chat
 * appears with its first message, through MessageSent, as before.
 *
 * The payload is only the id and the type. A chat's name, unread count and
 * last message depend on who is looking, so the client fetches its own row
 * from `GET /api/chats` rather than trusting a copy made for nobody.
 *
 * The channels are worked out in the constructor and nothing here queries
 * the database: broadcastOn() runs in a queued job, outside the tenant
 * connection (see ResolvesChatParticipantChannels for how that bit before).
 */
class ChatCreated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    /** @var array<int, PrivateChannel> */
    private array $channels;

    /**
     * @param  array<int, ChatUser>  $recipients  who to tell; assistants have no channel and are skipped
     */
    public function __construct(
        public readonly string $chatId,
        public readonly string $chatType,
        array $recipients,
    ) {
        $this->channels = array_values(array_map(
            fn (ChatUser $person) => new PrivateChannel("user.{$person->getType()}.{$person->getId()}"),
            array_filter($recipients, fn (ChatUser $person) => in_array($person->getType(), ['user', 'admin'], true)),
        ));
    }

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return $this->channels;
    }

    public function broadcastAs(): string
    {
        return 'ChatCreated';
    }

    public function broadcastWhen(): bool
    {
        return $this->channels !== [];
    }

    public function broadcastWith(): array
    {
        return [
            'chat_id' => $this->chatId,
            'type' => $this->chatType,
        ];
    }
}
