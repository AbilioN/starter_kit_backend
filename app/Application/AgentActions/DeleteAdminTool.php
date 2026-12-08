<?php

namespace App\Application\AgentActions;

use App\Application\UseCases\Admin\DeleteAdminUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Models\Admin;
use Illuminate\Database\Eloquent\Model;

/**
 * Proposes deleting an administrator. Never the person themselves (that would
 * end the session mid-conversation and leave nobody to answer for it), and
 * never the organisation owner, the one account the workspace cannot be run
 * without.
 */
class DeleteAdminTool extends ChangingTool
{
    use FindsAdmins;

    public function __construct(private DeleteAdminUseCase $deleteAdmin) {}

    public function name(): string
    {
        return 'delete_admin';
    }

    public function effect(): string
    {
        return 'delete';
    }

    public function description(): string
    {
        return 'Prepare deleting an administrator account. Cannot be undone; the person confirms on a card. `admin` '
            .'is their e-mail, from search_admins. To only stop someone signing in, prefer update_admin with active=false.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'admin' => ['type' => 'string', 'maxLength' => 255, 'description' => 'E-mail of the administrator.'],
            ],
            'required' => ['admin'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'admin-delete';
    }

    protected function locate(string $id): ?Model
    {
        return Admin::find($id);
    }

    protected function snapshot(Model $record): array
    {
        return ['name' => $record->name, 'email' => $record->email, 'active' => (bool) $record->is_active];
    }

    protected function refusal(Model $record, string $actorId, array $changes): ?string
    {
        if ((string) $record->id === $actorId) {
            return 'refuse_self_delete';
        }
        if ($record->is_tenant_owner) {
            return 'refuse_owner_delete';
        }

        return null;
    }

    protected function normalize(array $arguments, AgentToolContext $context): array
    {
        $admin = $this->findAdmin($arguments['admin']);
        $this->refuseToModel($admin, $context->actorId);

        return [
            'target_id' => (string) $admin->id,
            'label' => $admin->name,
            'before' => $this->snapshot($admin),
            'roles' => $admin->roles()->pluck('name')->all(),
        ];
    }

    public function summarize(array $arguments): array
    {
        $before = $arguments['before'];

        return [
            ['label' => __('agent_actions.administrator'), 'value' => "{$before['name']} <{$before['email']}>"],
            ['label' => __('agent_actions.roles'), 'value' => $arguments['roles'] === [] ? __('agent_actions.none') : implode(', ', $arguments['roles'])],
        ];
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $admin = $this->confirmable($arguments, $actorId);
        $this->deleteAdmin->execute((string) $admin->id);

        return ['id' => (string) $admin->id, 'label' => $admin->name, 'link' => '/admins'];
    }
}
