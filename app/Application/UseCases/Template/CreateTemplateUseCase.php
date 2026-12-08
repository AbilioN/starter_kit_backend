<?php

namespace App\Application\UseCases\Template;

use App\Domain\Entities\Template;
use App\Domain\Repositories\TemplateRepositoryInterface;

class CreateTemplateUseCase
{
    public function __construct(
        private TemplateRepositoryInterface $templateRepository,
    ) {}

    public function execute(
        string $name,
        string $type,
        string $bodyFormat,
        ?string $body,
        ?string $subject = null,
        ?string $description = null,
        bool $isActive = true,
        array $options = [],
        ?string $locale = null,
        // Set when creating ANOTHER LANGUAGE of an existing template: the new
        // row joins that group instead of starting one of its own. Null (the
        // normal create) lets the repository open a fresh group.
        ?string $translationGroupId = null,
    ): Template {
        return $this->templateRepository->create(
            name: $name,
            type: $type,
            bodyFormat: $bodyFormat,
            body: $body,
            subject: $subject,
            description: $description,
            isActive: $isActive,
            options: $options,
            key: $this->inheritedKey($translationGroupId),
            locale: $locale,
            translationGroupId: $translationGroupId,
        );
    }

    /**
     * A new language of a system e-mail fills the same slot as the rest of
     * its group, so it takes the group's key. Without it the row is an
     * ordinary template that happens to share a group, and
     * RenderSystemTemplateUseCase, which looks a slot up by key, never sends
     * it: a Spanish welcome e-mail would be written, saved, and never used.
     *
     * The key still never comes from the request. It is copied from a row
     * the seeder created, so a client cannot name a slot that does not
     * already exist.
     */
    private function inheritedKey(?string $translationGroupId): ?string
    {
        if ($translationGroupId === null) {
            return null;
        }

        foreach ($this->templateRepository->findTranslationGroup($translationGroupId) as $member) {
            if ($member->key !== null) {
                return $member->key;
            }
        }

        return null;
    }
}
