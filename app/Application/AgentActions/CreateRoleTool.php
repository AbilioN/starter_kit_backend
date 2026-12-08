<?php

namespace App\Application\AgentActions;

use App\Application\UseCases\Admin\Authorization\AttachPermissionsToRoleUseCase;
use App\Application\UseCases\Admin\Authorization\CreateRoleUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Models\Permission;
use App\Models\Role;

/** Proposes a role and the permissions it grants. */
class CreateRoleTool extends ProposingTool
{
    public function __construct(
        private CreateRoleUseCase $createRole,
        private AttachPermissionsToRoleUseCase $attachPermissions,
    ) {}

    public function name(): string
    {
        return 'create_role';
    }

    public function description(): string
    {
        return 'Prepare a new role with the permissions it grants. Nothing is created until the person confirms '
            .'it on a card. `permissions` takes permission slugs exactly as list_permissions returns them.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 100],
                'description' => ['type' => 'string', 'maxLength' => 255],
                'permissions' => ['type' => 'array', 'description' => 'Permission slugs, e.g. ["appointment-read"].'],
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'role-create';
    }

    public function requiredPermissions(array $arguments): array
    {
        // The roles endpoint asks for role-manage too as soon as permissions
        // are attached; a proposal must not be a way round that.
        return $arguments['permission_ids'] === [] ? ['role-create'] : ['role-create', 'role-manage'];
    }

    protected function normalize(array $arguments, AgentToolContext $context): array
    {
        $name = trim($arguments['name']);
        if ($name === '') {
            throw AgentToolFailure::validation('name cannot be empty.');
        }
        if (Role::whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw AgentToolFailure::validation("A role named \"{$name}\" already exists.");
        }

        $wanted = array_values(array_unique(array_filter(
            array_map(fn ($slug) => is_string($slug) ? trim($slug) : '', (array) ($arguments['permissions'] ?? [])),
        )));
        $permissions = Permission::whereIn('slug', $wanted)->orderBy('slug')->get();
        $unknown = array_diff($wanted, $permissions->pluck('slug')->all());

        if ($unknown !== []) {
            throw AgentToolFailure::validation(
                'Unknown permission slugs: '.implode(', ', $unknown).'. Call list_permissions for the valid ones.'
            );
        }
        return [
            'name' => $name,
            'description' => trim((string) ($arguments['description'] ?? '')),
            'permission_ids' => $permissions->pluck('id')->all(),
            'permission_names' => $permissions->map(fn (Permission $p) => $p->name ?: $p->slug)->all(),
        ];
    }

    public function summarize(array $arguments): array
    {
        $lines = [['label' => __('agent_actions.name'), 'value' => $arguments['name']]];

        if ($arguments['description'] !== '') {
            $lines[] = ['label' => __('agent_actions.description'), 'value' => $arguments['description']];
        }

        $lines[] = [
            'label' => __('agent_actions.permissions'),
            'value' => $arguments['permission_names'] === []
                ? __('agent_actions.none')
                : implode(', ', $arguments['permission_names']),
        ];

        return $lines;
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $role = $this->createRole->execute($arguments['name'], $arguments['description']);

        if ($arguments['permission_ids'] !== []) {
            $role = $this->attachPermissions->execute($role->getId(), $arguments['permission_ids']);
        }

        return ['id' => $role->getId(), 'label' => $arguments['name'], 'link' => '/roles'];
    }
}
