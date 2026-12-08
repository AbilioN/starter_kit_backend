<?php

namespace App\Infrastructure\Repositories;

use App\Domain\Entities\Admin;
use App\Domain\Repositories\AdminRepositoryInterface;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Admin as AdminModel;

class AdminRepository implements AdminRepositoryInterface
{
    public function findById(string $id): ?Admin
    {
        $admin = AdminModel::find($id);
        if (!$admin) {
            return null;
        }
        return $admin->toEntity();
    }

    public function findByEmail(string $email): ?Admin
    {
        $admin = AdminModel::where('email', $email)->first();
        if (!$admin) {
            return null;
        }

        return $admin->toEntity();
    }

    public function findAll(): array
    {
        $admins = AdminModel::all();
        
        return $admins->map(function ($admin) {
            return $admin->toEntity();
        })->toArray();
    }

    /** The sort names the admins screen may ask for, mapped to columns. */
    private const SORTABLE = [
        'name' => 'name',
        'email' => 'email',
        'created_at' => 'created_at',
        'last_login_at' => 'last_login_at',
    ];

    public function findAllPaginated(
        int $page = 1,
        int $perPage = 15,
        ?string $search = null,
        ?bool $isActive = null,
        ?ListQuery $listQuery = null,
        ?bool $isSuperAdmin = null,
    ): array {
        $query = AdminModel::query();

        // Escaped through ListQuery rather than interpolated raw: "50%" is a
        // search for "50%", not for everything starting with "50".
        $pattern = (new ListQuery(search: $search))->containsPattern();

        if ($pattern !== null) {
            $query->where(function ($q) use ($pattern) {
                $q->whereRaw(ListQuery::likeClause('name'), [$pattern])
                  ->orWhereRaw(ListQuery::likeClause('email'), [$pattern]);
            });
        }

        if ($isActive !== null) {
            $query->where('is_active', $isActive);
        }

        if ($isSuperAdmin !== null) {
            $query->where('is_super_admin', $isSuperAdmin);
        }

        $listQuery ??= new ListQuery;
        $column = self::SORTABLE[$listQuery->sort] ?? 'created_at';

        $paginator = $query
            ->orderBy($column, $listQuery->direction === ListQuery::ASC ? 'asc' : 'desc')
            // Tie-breaker: without it, rows sharing a timestamp can swap pages
            // between two requests and one of them is never shown.
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);
        
        return [
            'data' => $paginator->items() ? array_values(array_map(fn($admin) => $admin->toEntity(), $paginator->items())) : [],
            'total' => $paginator->total(),
            'per_page' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }

    public function create(string $name, string $email, string $password, bool $isActive = true): Admin
    {
        $admin = AdminModel::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt($password),
            'is_super_admin'=> false,
            'is_active' => $isActive,
        ]);
        return $admin->toEntity();  
    }

    public function update(
        string $id,
        ?string $name = null,
        ?string $email = null,
        ?string $password = null,
        ?bool $isActive = null
    ): Admin {
        $admin = AdminModel::findOrFail($id);
        
        $updateData = [];
        if ($name !== null) $updateData['name'] = $name;
        if ($email !== null) $updateData['email'] = $email;
        if ($password !== null) $updateData['password'] = bcrypt($password);
        if ($isActive !== null) $updateData['is_active'] = $isActive;
        
        $admin->update($updateData);
        
        return $admin->fresh()->toEntity();
    }

    public function delete(string $id): void
    {
        AdminModel::findOrFail($id)->delete();
    }

    public function findByIdWithRolesAndPermissions(string $id): ?Admin
    {
        $admin = AdminModel::with(['roles.permissions'])->find($id);
        
        if (!$admin) {
            return null;
        }

        return $admin->toEntity();

    }

    public function updateLastLogin(string $id): void
    {
        // Usar find()->update() para disparar eventos do Eloquent (audit log)
        // Nota: updateLastLogin não precisa de audit log, mas mantemos consistência
        $admin = AdminModel::find($id);
        if ($admin) {
            $admin->update(['last_login_at' => now()]);
        }
    }
} 