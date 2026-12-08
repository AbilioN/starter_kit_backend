<?php

namespace App\Application\AgentActions;

use App\Application\UseCases\Admin\Authorization\DeleteRoleUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Models\Role;
use Illuminate\Database\Eloquent\Model;

/**
 * Proposes deleting a role. Never super-admin, and never a role the person
 * holds themselves: deleting it would take away the access they are using to
 * do it. The card says how many administrators lose it.
 */
class DeleteRoleTool extends ChangingTool
{
    use FindsRoles;

    public function __construct(private DeleteRoleUseCase $deleteRole) {}

    public function name(): string
    {
        return 'delete_role';
    }

    public function effect(): string
    {
        return 'delete';
    }

    public function description(): string
    {
        return 'Prepare deleting a role. Everyone holding it loses its permissions. Cannot be undone; the person '
            .'confirms on a card. `role` is its slug or name, from list_roles.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => ['role' => ['type' => 'string', 'maxLength' => 100]],
            'required' => ['role'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'role-delete';
    }

    protected function locate(string $id): ?Model
    {
        return Role::find($id);
    }

    protected function snapshot(Model $record): array
    {
        return [
            'name' => $record->name,
            'permissions' => $record->permissions()->orderBy('slug')->pluck('slug')->all(),
        ];
    }

    protected function refusal(Model $record, string $actorId, array $changes): ?string
    {
        if ($record->slug === 'super-admin') {
            return 'refuse_super_admin';
        }
        if ($record->admins()->whereKey($actorId)->exists()) {
            return 'refuse_own_role';
        }

        return null;
    }

    protected function normalize(array $arguments, AgentToolContext $context): array
    {
        $role = $this->findRole(trim($arguments['role']));
        $this->refuseToModel($role, $context->actorId);

        return [
            'target_id' => (string) $role->id,
            'label' => $role->name,
            'before' => $this->snapshot($role),
            'holders' => $role->admins()->orderBy('name')->pluck('name')->all(),
        ];
    }

    public function summarize(array $arguments): array
    {
        $holders = $arguments['holders'];
        $shown = array_slice($holders, 0, 5);

        return [
            ['label' => __('agent_actions.role'), 'value' => $arguments['before']['name']],
            ['label' => __('agent_actions.permissions'), 'value' => (string) count($arguments['before']['permissions'])],
            [
                'label' => __('agent_actions.holders'),
                'value' => $holders === []
                    ? '0'
                    : count($holders).': '.implode(', ', $shown).(count($holders) > 5 ? ', …' : ''),
            ],
        ];
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $role = $this->confirmable($arguments, $actorId);
        $this->deleteRole->execute((string) $role->id);

        return ['id' => (string) $role->id, 'label' => $role->name, 'link' => '/roles'];
    }
}
