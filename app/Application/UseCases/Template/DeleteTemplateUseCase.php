<?php

namespace App\Application\UseCases\Template;

use App\Domain\Exceptions\ProtectedRecordException;
use App\Domain\Repositories\TemplateRepositoryInterface;

class DeleteTemplateUseCase
{
    public function __construct(
        private TemplateRepositoryInterface $templateRepository,
    ) {}

    /**
     * A system e-mail template (one with a `key`) cannot be deleted. Today
     * the panel has no way to create one again: a template it creates, even
     * a new language of a system e-mail, gets no key, so it is never sent. Deactivating does what deleting would (its
     * e-mails use another language, or the built-in default text) and can be
     * undone.
     */
    public function execute(string $id): void
    {
        if ($this->templateRepository->findById($id)?->key !== null) {
            throw new ProtectedRecordException(__('protected_records.system_template_delete'));
        }

        $this->templateRepository->delete($id);
    }
}
