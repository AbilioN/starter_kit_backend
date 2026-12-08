<?php

namespace App\Domain\Repositories;

use App\Domain\Entities\User;
use App\Domain\ValueObjects\ListQuery;

interface UserRepositoryInterface
{
    public function findByEmail(string $email): ?User;
    public function findById(string $id): ?User;
    /**
     * @param  ListQuery|null  $query  search and order; `sort` is one of
     *         `name`, `email`, `created_at`
     * @param  bool|null  $verified  true/false narrows to verified/pending
     *         e-mail addresses; null leaves both
     */
    public function findAllPaginated(int $page, int $perPage, ?ListQuery $query = null, ?bool $verified = null): array;
    public function save(User $user): User;
}