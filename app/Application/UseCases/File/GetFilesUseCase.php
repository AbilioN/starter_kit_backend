<?php

namespace App\Application\UseCases\File;

use App\Domain\Repositories\FileRepositoryInterface;
use App\Domain\Services\StorageServiceInterface;

class GetFilesUseCase
{
    public function __construct(
        private FileRepositoryInterface $fileRepository,
        private StorageServiceInterface $storageService,
    ) {}

    public function execute(int $page = 1, int $perPage = 20, ?string $folder = null): array
    {
        $result = $this->fileRepository->findAllPaginated($page, $perPage, $folder);
        $result['data'] = array_map(
            fn($entity) => $entity->toDto($this->storageService->url($entity->path, $entity->disk))->toArray(),
            $result['data']
        );
        return $result;
    }

    public function forUploadable(string $type, string $id, ?string $folder = null, int $perPage = 20): array
    {
        $result = $this->fileRepository->findForUploadable($type, $id, $folder, $perPage);
        $result['data'] = array_map(
            fn($entity) => $entity->toDto($this->storageService->url($entity->path, $entity->disk))->toArray(),
            $result['data']
        );
        return $result;
    }

    /**
     * Whether the current tenant may be handed this object from the local disk.
     *
     * Every tenant's local files share one directory tree (no tenant prefix in
     * the path), so the file existing on disk says nothing about whose it is.
     * The tenant's own `files` table does. Without this check an admin of one
     * tenant could download another tenant's file by its path.
     */
    public function servable(string $path): bool
    {
        return $this->fileRepository->isRecorded($path, 'local');
    }
}
