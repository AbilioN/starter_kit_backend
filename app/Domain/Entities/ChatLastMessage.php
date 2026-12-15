<?php

namespace App\Domain\Entities;

use DateTimeInterface;

/**
 * The newest message of a chat, as the chat list shows it.
 *
 * Deliberately not a Message entity: building one resolves its sender
 * through the database, and the list needs only who sent it and when. The
 * sender's type comes from `chat_user`, never from `messages.sender_type`
 * (the participant table is the source of truth, see CLAUDE.md).
 *
 * `content` is null for a deleted message: MessageDeleted keeps the row and
 * empties it.
 */
final class ChatLastMessage
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $content,
        public readonly string $senderId,
        public readonly string $senderType,
        public readonly ?DateTimeInterface $createdAt,
    ) {}
}
