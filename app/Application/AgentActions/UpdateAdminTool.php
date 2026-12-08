<?php

namespace App\Application\AgentActions;

use App\Application\UseCases\Admin\UpdateAdminUseCase;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Domain\Exceptions\AgentActionRefusedException;
use App\Models\Admin;
use Illuminate\Database\Eloquent\Model;

/**
 * Proposes a change to an administrator: name, e-mail, or whether the account
 * is active. Roles are not here because the panel has no way to change an
 * existing administrator's roles either, and the helper only does what the
 * product does.
 */
class UpdateAdminTool extends ChangingTool
{
    use FindsAdmins;

    public function __construct(private UpdateAdminUseCase $updateAdmin) {}

    public function name(): string
    {
        return 'update_admin';
    }

    public function effect(): string
    {
        return 'update';
    }

    public function description(): string
    {
        return 'Prepare a change to an existing administrator: their name, e-mail, or whether the account is active '
            .'(active=false stops them signing in). Cannot be undone; the person confirms on a card. `admin` is '
            .'their current e-mail, from search_admins. Pass only the fields that change.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'admin' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Current e-mail of the administrator.'],
                'name' => ['type' => 'string', 'maxLength' => 255],
                'email' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The new e-mail.'],
                'active' => ['type' => 'boolean'],
            ],
            'required' => ['admin'],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        return 'admin-update';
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
        if ($record->is_tenant_owner && (string) $record->id !== $actorId) {
            return 'refuse_owner_change';
        }
        if ((string) $record->id === $actorId && ($changes['is_active'] ?? null) === false) {
            return 'refuse_self_deactivate';
        }

        return null;
    }

    protected function normalize(array $arguments, AgentToolContext $context): array
    {
        $admin = $this->findAdmin($arguments['admin']);
        $changes = [];

        $name = trim((string) ($arguments['name'] ?? ''));
        if ($name !== '' && $name !== $admin->name) {
            $changes['name'] = $name;
        }

        $email = mb_strtolower(trim((string) ($arguments['email'] ?? '')));
        if ($email !== '' && $email !== $admin->email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw AgentToolFailure::validation("\"{$email}\" is not a valid e-mail address. Ask the person for it.");
            }
            if (Admin::where('email', $email)->exists()) {
                throw AgentToolFailure::validation("Another administrator already uses {$email}.");
            }
            $changes['email'] = $email;
        }

        if (array_key_exists('active', $arguments) && (bool) $arguments['active'] !== (bool) $admin->is_active) {
            $changes['is_active'] = (bool) $arguments['active'];
        }

        if ($changes === []) {
            throw AgentToolFailure::validation(
                "Nothing would change: {$admin->name} <{$admin->email}> is already like that. Ask the person what to change."
            );
        }

        $this->refuseToModel($admin, $context->actorId, $changes);

        return [
            'target_id' => (string) $admin->id,
            'label' => $admin->name,
            'before' => $this->snapshot($admin),
            'changes' => $changes,
        ];
    }

    public function summarize(array $arguments): array
    {
        $before = $arguments['before'];
        $changes = $arguments['changes'];
        $lines = [['label' => __('agent_actions.administrator'), 'value' => "{$before['name']} <{$before['email']}>"]];

        if (isset($changes['name'])) {
            $lines[] = ['label' => __('agent_actions.name'), 'value' => self::change($before['name'], $changes['name'])];
        }
        if (isset($changes['email'])) {
            $lines[] = ['label' => __('agent_actions.email'), 'value' => self::change($before['email'], $changes['email'])];
        }
        if (array_key_exists('is_active', $changes)) {
            $lines[] = [
                'label' => __('agent_actions.active'),
                'value' => self::change(self::yesNo($before['active']), self::yesNo($changes['is_active'])),
            ];
        }

        return $lines;
    }

    public function perform(array $arguments, array $secrets, string $actorId): array
    {
        $admin = $this->confirmable($arguments, $actorId);
        $changes = $arguments['changes'];

        if (isset($changes['email']) && Admin::where('email', $changes['email'])->whereKeyNot($admin->id)->exists()) {
            throw new AgentActionRefusedException(__('agent_actions.email_taken'));
        }

        $this->updateAdmin->execute(
            (string) $admin->id,
            $changes['name'] ?? null,
            $changes['email'] ?? null,
            null,
            $changes['is_active'] ?? null,
        );

        return ['id' => (string) $admin->id, 'label' => $changes['name'] ?? $admin->name, 'link' => '/admins'];
    }
}
