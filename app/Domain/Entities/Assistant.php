<?php

namespace App\Domain\Entities;

class Assistant implements ChatUser
{
    public function __construct(
        private string $id,
        private string $name,
        private ?string $description,
        private ?string $avatar,
        private array $capabilities,
        private bool $isActive,
        // The agent the admin panel opens from its top bar (the AI helper).
        private bool $isPanelHelper = false,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getAvatar(): ?string
    {
        return $this->avatar;
    }

    public function getCapabilities(): array
    {
        return $this->capabilities;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function getEmail(): ?string
    {
        return null; // Assistentes não têm email
    }

    public function getType(): string
    {
        return 'assistant';
    }

    public function toDto(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'avatar' => $this->avatar,
            'capabilities' => $this->capabilities,
            'is_active' => $this->isActive,
            'is_panel_helper' => $this->isPanelHelper,
            'type' => $this->getType()
        ];
    }
}
