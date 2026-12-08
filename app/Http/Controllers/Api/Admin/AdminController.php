<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\AssignRoleToAdminUseCase;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Admin\CreateAdminUseCase;
use App\Application\UseCases\Admin\DeleteAdminUseCase;
use App\Application\UseCases\Admin\GetAllAdminsUseCase;
use App\Application\UseCases\Admin\UpdateAdminUseCase;
use App\Domain\ValueObjects\ListQuery;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateAdminRequest;
use App\Http\Requests\UpdateAdminRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function __construct(
        private GetAllAdminsUseCase $getAllAdminsUseCase,
        private CreateAdminUseCase $createAdminUseCase,
        private UpdateAdminUseCase $updateAdminUseCase,
        private DeleteAdminUseCase $deleteAdminUseCase,
        private AssignRoleToAdminUseCase $assignRoleToAdminUseCase,
        private AuthorizeActionUseCase $authorizeActionUseCase
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            $adminModel = $request->user();
            $admin = AdminFactory::createFromModel($adminModel);
            $this->authorizeActionUseCase->execute($admin, 'admin-read');
            
            // Search, filters and order are applied by the query, over every
            // admin — never by the panel over the one page it loaded (CRM
            // roadmap 2.3). Unknown sort names are refused rather than
            // ignored: a list that silently keeps its old order after a click
            // on a column looks like the click did nothing.
            $listing = $request->validate([
                'search' => ['sometimes', 'nullable', 'string', 'max:100'],
                'sort' => ['sometimes', 'nullable', 'in:name,email,created_at,last_login_at'],
                'direction' => ['sometimes', 'nullable', 'in:asc,desc'],
            ]);

            $page = (int) $request->query('page', 1);
            $perPage = (int) $request->query('per_page', 15);

            // Pagination keeps its long-standing clamping rather than a 422.
            $perPage = min(max($perPage, 1), 100);
            $page = max($page, 1);

            $result = $this->getAllAdminsUseCase->executePaginated(
                $page,
                $perPage,
                $listing['search'] ?? null,
                $this->optionalBoolean($request->query('is_active')),
                new ListQuery(
                    sort: $listing['sort'] ?? 'created_at',
                    direction: $listing['direction'] ?? ListQuery::DESC,
                ),
                $this->optionalBoolean($request->query('is_super_admin')),
            );
            
            return response()->json([
                'success' => true,
                'data' => $result['data'],
                'pagination' => [
                    'total' => $result['total'],
                    'per_page' => $result['per_page'],
                    'current_page' => $result['current_page'],
                    'last_page' => $result['last_page'],
                    'from' => $result['from'],
                    'to' => $result['to']
                ]
            ], 200);
        } catch (\App\Domain\Exceptions\AuthorizationException $e) {
            return response()->json([
                'error' => $e->getMessage()
            ], 403);
        } catch (ValidationException $e) {
            // Rethrown so it renders as the usual 422, instead of being caught
            // by the blanket handler below and reported as a 500.
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Internal server error: ' . $e->getMessage()
            ], 500);
        }
    }

    /** `true`/`false`/`1`/`0` as a boolean; absent, empty or unreadable as null. */
    private function optionalBoolean(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    public function create(CreateAdminRequest $request): JsonResponse
    {
        try {
            $adminModel = $request->user();
            $admin = AdminFactory::createFromModel($adminModel);
            
            $this->authorizeActionUseCase->execute($admin, 'admin-create');
            
            $newAdmin = $this->createAdminUseCase->execute(
                $request->input('name'),
                $request->input('email'),
                $request->input('password'),
                $request->input('is_active', true)
            );
            
            // Se role_id foi fornecido, atribuir a role ao admin
            if ($request->has('role_id')) {
                $this->assignRoleToAdminUseCase->execute(
                    $newAdmin['id'],
                    $request->input('role_id'),
                    $adminModel->id
                );
            }
            
            return response()->json([
                'success' => true,
                'data' => $newAdmin
            ], 201);
        } catch (\App\Domain\Exceptions\AuthorizationException $e) {
            return response()->json([
                'error' => $e->getMessage()
            ], 403);
        } catch (\App\Domain\Exceptions\PlanLimitExceededException $e) {
            return response()->json([
                'error' => $e->getMessage()
            ], 402);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Internal server error: ' . $e->getMessage()
            ], 500);
        }
    }

    public function update(UpdateAdminRequest $request): JsonResponse
    {
        try {
            $adminModel = $request->user();
            $admin = AdminFactory::createFromModel($adminModel);
            
            $this->authorizeActionUseCase->execute($admin, 'admin-update');
            
            $updatedAdmin = $this->updateAdminUseCase->execute(
                $request->input('id'),
                $request->input('name'),
                $request->input('email'),
                $request->input('password'),
                $request->input('is_active')
            );
            
            return response()->json([
                'success' => true,
                'data' => $updatedAdmin
            ], 200);
        } catch (\App\Domain\Exceptions\AuthorizationException $e) {
            return response()->json([
                'error' => $e->getMessage()
            ], 403);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Internal server error: ' . $e->getMessage()
            ], 500);
        }
    }

    public function delete(Request $request): JsonResponse
    {
        try {
            $adminModel = $request->user();
            $admin = AdminFactory::createFromModel($adminModel);
            
            $this->authorizeActionUseCase->execute($admin, 'admin-delete');
            
            $request->validate(['id' => 'required|string|exists:admins,id']);
            
            $this->deleteAdminUseCase->execute($request->input('id'));
            
            return response()->json([
                'success' => true
            ], 200);
        } catch (\App\Domain\Exceptions\AuthorizationException $e) {
            return response()->json([
                'error' => $e->getMessage()
            ], 403);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Internal server error: ' . $e->getMessage()
            ], 500);
        }
    }
}

