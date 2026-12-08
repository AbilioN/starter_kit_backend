<?php

namespace App\Application\UseCases\Admin;

use App\Domain\Repositories\UserRepositoryInterface;
use App\Domain\ValueObjects\ListQuery;

class ListUsersUseCase
{
    public function __construct(
        private UserRepositoryInterface $userRepository
    ) {}

    public function execute(int $page = 1, int $perPage = 15, ?ListQuery $query = null, ?bool $verified = null): array
    {
        $users = $this->userRepository->findAllPaginated($page, $perPage, $query, $verified);
        
        return [
            'users' => $users['data'],
            'pagination' => [
                'current_page' => $users['current_page'],
                'per_page' => $users['per_page'],
                'total' => $users['total'],
                'last_page' => $users['last_page'],
                'from' => $users['from'],
                'to' => $users['to']
            ]
        ];
    }
} 