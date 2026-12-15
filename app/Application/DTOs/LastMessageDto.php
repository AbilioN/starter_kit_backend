<?php

namespace App\Application\DTOs;

class LastMessageDto
{
    public function __construct(
        public readonly string $id,
        // Null when the message was deleted (the row stays, emptied).
        public readonly ?string $content,
        public readonly string $senderType,
        public readonly string $senderId,
        public readonly string $createdAt
    ) {}

    /**
     * Converte o DTO em array
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'content' => $this->content,
            'sender_type' => $this->senderType,
            'sender_id' => $this->senderId,
            'created_at' => $this->createdAt,
        ];
    }

    /**
     * Cria DTO a partir de array
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'],
            content: $data['content'] ?? null,
            senderType: $data['sender_type'],
            senderId: $data['sender_id'],
            createdAt: $data['created_at']
        );
    }
} 