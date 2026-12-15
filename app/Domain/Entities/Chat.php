<?php

namespace App\Domain\Entities;

use App\Application\DTOs\ChatDto;
use DateTime;

class Chat
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $type,
        // Nullable, because the column is and because CreatePrivateChatUseCase
        // never sets one — a private chat is between two people and has nothing
        // to describe. Requiring a string here made every private chat created
        // through the app fatal on the way back out: toEntityFromReciever()
        // passes the column straight through, so `GET /api/chats` answered 500
        // for anyone who had one.
        public readonly ?string $description,
        public readonly string $createdBy,
        public readonly ?string $createdByType = null,
        public readonly ?DateTime $createdAt = null,
        public readonly ?DateTime $updatedAt = null,
        // What the chat list shows beside the name, from the viewer's side.
        // Only the list fills these (ChatRepository::getUserChats); a chat
        // built anywhere else carries the empty defaults.
        public readonly ?ChatLastMessage $lastMessage = null,
        public readonly int $unreadCount = 0,
        public readonly int $participantsCount = 0,
    ) {}

    /** The same chat, with what the list shows beside it. */
    public function withListSummary(?ChatLastMessage $lastMessage, int $unreadCount, int $participantsCount): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            type: $this->type,
            description: $this->description,
            createdBy: $this->createdBy,
            createdByType: $this->createdByType,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
            lastMessage: $lastMessage,
            unreadCount: $unreadCount,
            participantsCount: $participantsCount,
        );
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return $this->type;
    }
    
    public function getDescription(): string
    {
        return $this->description;
    }
    
    
    
    public function getCreatedBy(): string
    {
        return $this->createdBy;
    }
    
    
    public function getCreatedByType(): ?string
    {
        return $this->createdByType;
    }
    
    
    public function getCreatedAt(): ?DateTime
    {
        return $this->createdAt;
    }
    
    
    /**
     * Converte a entidade em DTO
     */
    public function toDto(): ChatDto
    {
        return new ChatDto(
            id: $this->id,
            name: $this->name,
            type: $this->type,
            description: $this->description,
            created_by: $this->createdBy,
            created_by_type: $this->createdByType,
            created_at: $this->createdAt?->format('Y-m-d H:i:s'),
            updated_at: $this->updatedAt?->format('Y-m-d H:i:s')
        );
    }

    /**
     * Converte a entidade em array
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'description' => $this->description,
            'created_by' => $this->createdBy,
            'created_by_type' => $this->createdByType,
            'created_at' => $this->createdAt?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updatedAt?->format('Y-m-d H:i:s')
        ];
    }

    /**
     * Verifica se é um chat privado
     */
    public function isPrivate(): bool
    {
        return $this->type === 'private';
    }

    /**
     * Verifica se é um chat em grupo
     */
    public function isGroup(): bool
    {
        return $this->type === 'group';
    }
} 