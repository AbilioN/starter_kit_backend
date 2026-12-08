<?php

namespace App\Application\AgentActions;

use App\Application\UseCases\Admin\Authorization\UpdatePermissionsToRoleUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Domain\Repositories\RoleRepositoryInterface;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Proposes a change to a role: its name, its description, permissions added
 * and removed. Added and removed rather than "the new list", because a model
 * restating a list of thirty slugs drops one sooner or later, and here that
 * silently takes a permission away from everyone holding the role.
 */
class UpdateRoleTool extends ChangingTool
{
    use FindsRoles;
    use ResolvesPermissions;

    public function __construct(
        private RoleRepositoryInterface $roles,
        private UpdatePermissionsToRoleUseCase $updatePermissions,
    ) {}

    public function name(): string
    {
        return 'update_role';
    }

    public function effect(): string
    {
        return 'update';
    }

    public function description(): string
    {
        return 'Prepare a change to an existing role: rename it, change its description, or add and remove '
            .'permissions (slugs from list_permissions). Everyone holding the role is affected. Cannot be undone; '
            .'the person confirms on a card. `role` is its slug or name, from list_roles.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'role' => ['type' => 'string', 'maxLength' => 100],
                'name' => ['type' => 'string', 'maxLength' => 100, 'description' => 'New name.'],
                'description' => ['type' => 'string', 'maxLength' => 255],
                'add_permissions' => ['type' => 'array', 'description' => 'Permission slugs to grant.'],
                'remove_permissions' => ['type' => 'array', 'description' => 'Permission slugs to take away.'],
            ],
            'required' => ['role'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'role-update';
    }

    public function requiredPermissions(array $arguments): array
    {
        // Same split as the roles screen: changing what a role grants asks
        // for role-manage on top of role-update.
        return array_key_exists('permission_ids', $arguments['changes']) ? ['role-update', 'role-manage'] : ['role-update'];
    }

    protected function locate(string $id): ?Model
    {
        return Role::find($id);
    }

    protected function snapshot(Model $record): array
    {
        return [
            'name' => $record->name,
            'description' => (string) $record->description,
            'permissions' => $record->permissions()->orderBy('slug')->pluck('slug')->all(),
        ];
    }

    protected function refusal(Model $record, string $actorId, array $changes): ?string
    {
        return $record->slug === 'super-admin' ? 'refuse_super_admin' : null;
    }

    protected function normalize(array $arguments, AgentToolContext $context): array
    {
        $role = $this->findRole(trim($arguments['role']));
        $this->refuseToModel($role, $context->actorId);
        $changes = [];

        $name = trim((string) ($arguments['name'] ?? ''));
        if ($name !== '' && $name !== $role->name) {
            if (Role::whereRaw('lower(name) = ?', [mb_strtolower($name)])->whereKeyNot($role->id)->exists()) {
                throw AgentToolFailure::validation("A role named \"{$name}\" already exists.");
            }
            $changes['name'] = $name;
        }

        if (array_key_exists('description', $arguments) && trim((string) $arguments['description']) !== (string) $role->description) {
            $changes['description'] = trim((string) $arguments['description']);
        }

        $current = $role->permissions()->orderBy('slug')->get();
        $add = $this->permissionsFor($arguments['add_permissions'] ?? [])->reject(fn (Permission $p) => $current->contains('id', $p->id));
        $remove = $this->permissionsFor($arguments['remove_permissions'] ?? [])->filter(fn (Permission $p) => $current->contains('id', $p->id));

        if ($add->isNotEmpty() || $remove->isNotEmpty()) {
            $changes['permission_ids'] = $current->pluck('id')->diff($remove->pluck('id'))->merge($add->pluck('id'))->values()->all();
        }

        if ($changes === []) {
            throw AgentToolFailure::validation(
                "Nothing would change in the role \"{$role->name}\": it already grants exactly that. Ask the person what to change."
            );
        }

        return [
            'target_id' => (string) $role->id,
            'label' => $role->name,
            'before' => $this->snapshot($role),
            'changes' => $changes,
            'added' => $add->map(fn (Permission $p) => self::permissionLabel($p))->values()->all(),
            'removed' => $remove->map(fn (Permission $p) => self::permissionLabel($p))->values()->all(),
            'holders' => $role->admins()->count(),
        ];
    }

    public function summarize(array $arguments): array
    {
        $before = $arguments['before'];
        $changes = $arguments['changes'];
        $lines = [['label' => __('agent_actions.role'), 'value' => $before['name']]];

        if (isset($changes['name'])) {
            $lines[] = ['label' => __('agent_actions.name'), 'value' => self::change($before['name'], $changes['name'])];
        }
        if (array_key_exists('description', $changes)) {
            $lines[] = ['label' => __('agent_actions.description'), 'value' => self::change($before['description'], $changes['description'])];
        }
        if ($arguments['added'] !== []) {
            $lines[] = ['label' => __('agent_actions.permissions_added'), 'value' => implode(', ', $arguments['added'])];
        }
        if ($arguments['removed'] !== []) {
            $lines[] = ['label' => __('agent_actions.permissions_removed'), 'value' => implode(', ', $arguments['removed'])];
        }
        $lines[] = ['label' => __('agent_actions.holders'), 'value' => (string) $arguments['holders']];

        return $lines;
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $role = $this->confirmable($arguments, $actorId);
        $changes = $arguments['changes'];

        if (isset($changes['name']) || array_key_exists('description', $changes)) {
            // Through the repository rather than UpdateRoleUseCase, which
            // re-derives the slug from the name on every call: a description
            // edit would otherwise rename the slug of a seeded role.
            $name = $changes['name'] ?? $role->name;
            $this->roles->update(
                (string) $role->id,
                isset($changes['name']) ? Str::slug($name) : $role->slug,
                $name,
                $changes['description'] ?? (string) $role->description,
            );
        }

        if (array_key_exists('permission_ids', $changes)) {
            $this->updatePermissions->execute((string) $role->id, $changes['permission_ids']);
        }

        return ['id' => (string) $role->id, 'label' => $changes['name'] ?? $role->name, 'link' => '/roles'];
    }
}
