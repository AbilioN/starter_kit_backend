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
     * A system e-mail template (one with a `key`) cannot be deleted, a
     * language added to one included. The panel cannot create a slot again
     * once its last row is gone, and deactivating does what deleting would
     * (its e-mails use another language, or the built-in default text) while
     * keeping the text, so it can be undone.
     */
    public function execute(string $id): void
    {
        if ($this->templateRepository->findById($id)?->key !== null) {
            throw new ProtectedRecordException(__('protected_records.system_template_delete'));
        }

        $this->templateRepository->delete($id);
    }
}
