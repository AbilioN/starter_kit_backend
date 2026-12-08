<?php

namespace App\Application\AgentActions;

use App\Application\UseCases\Admin\AssignRoleToAdminUseCase;
use App\Application\UseCases\Admin\CreateAdminUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Models\Admin;
use App\Models\Role;
use Illuminate\Support\Facades\Validator;

/**
 * Proposes a new administrator. The password is never part of the proposal:
 * the person types it into the card, so it reaches the server only with the
 * confirmation and the model never sees it.
 */
class CreateAdminTool extends ProposingTool
{
    public function __construct(
        private CreateAdminUseCase $createAdmin,
        private AssignRoleToAdminUseCase $assignRole,
    ) {}

    public function name(): string
    {
        return 'create_admin';
    }

    public function description(): string
    {
        return 'Prepare a new administrator account. Nothing is created until the person confirms it on a card, '
            .'where they also choose the password (never ask for it in the chat). '
            .'`role` is optional: a role slug or name from list_roles.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Full name.'],
                'email' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Login email.'],
                'role' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Role slug or name.'],
            ],
            'required' => ['name', 'email'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        // Exactly what POST /api/admin/admins asks for, role included.
        return 'admin-create';
    }

    protected function normalize(array $arguments, AgentToolContext $context): array
    {
        $name = trim($arguments['name']);
        $email = mb_strtolower(trim($arguments['email']));

        if ($name === '') {
            throw AgentToolFailure::validation('name cannot be empty.');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw AgentToolFailure::validation("\"{$email}\" is not a valid email address. Ask the person for it.");
        }
        if (Admin::where('email', $email)->exists()) {
            throw AgentToolFailure::validation("An administrator with the email {$email} already exists.");
        }

        $role = null;
        if (trim((string) ($arguments['role'] ?? '')) !== '') {
            $role = $this->findRole(trim($arguments['role']));
        }

        return [
            'name' => $name,
            'email' => $email,
            'role_id' => $role?->id,
            'role_name' => $role?->name,
        ];
    }

    public function summarize(array $arguments): array
    {
        return [
            ['label' => __('agent_actions.name'), 'value' => $arguments['name']],
            ['label' => __('agent_actions.email'), 'value' => $arguments['email']],
            ['label' => __('agent_actions.role'), 'value' => $arguments['role_name'] ?? __('agent_actions.none')],
            ['label' => __('agent_actions.password'), 'value' => __('agent_actions.password_hint')],
        ];
    }

    public function secretFields(): array
    {
        return [['key' => 'password', 'kind' => 'password']];
    }

    public function validateConfirmation(array $arguments, array $secrets): void
    {
        Validator::make(
            ['email' => $arguments['email'], 'password' => $secrets['password'] ?? null],
            ['email' => ['required', 'email', 'unique:admins,email'], 'password' => ['required', 'string', 'min:8']],
        )->validate();
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $admin = $this->createAdmin->execute($arguments['name'], $arguments['email'], $secrets['password'], true);

        if ($arguments['role_id'] !== null) {
            $this->assignRole->execute($admin['id'], $arguments['role_id'], $actorId);
        }

        return ['id' => $admin['id'], 'label' => $arguments['name'], 'link' => '/admins'];
    }

    private function findRole(string $wanted): Role
    {
        $role = Role::where('slug', $wanted)->first()
            ?? Role::whereRaw('lower(name) = ?', [mb_strtolower($wanted)])->first();

        if ($role === null) {
            $known = Role::orderBy('name')->limit(30)->pluck('slug')->implode(', ');
            throw AgentToolFailure::validation(
                "There is no role \"{$wanted}\". Existing roles: {$known}. "
                .'If you just proposed it, the person has to confirm that card first.'
            );
        }

        return $role;
    }
}
