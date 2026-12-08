<?php

namespace App\Application\UseCases\AgentAction;

use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Chat\SendMessageToChatUseCase;
use App\Domain\AgentActions\AgentActionInterface;
use App\Domain\AgentActions\AgentActionRegistry;
use App\Domain\Entities\ChatUserFactory;
use App\Domain\Exceptions\AgentActionStateException;
use App\Models\Admin;
use App\Models\AgentAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reads, confirms and cancels what the AI proposed.
 *
 * Only the person the proposal was made for may see or decide it; anyone else
 * gets the same 404 as for an id that does not exist. Confirming performs the
 * write AS that person, with the permissions it needs checked again now — a
 * role can change between the proposal and the click — and every model it
 * creates is audited as theirs, which is the truth: they confirmed it.
 *
 * The outcome is also posted into the conversation as the assistant's line,
 * so the person sees it and the model reads it in its history on the next
 * turn ("the administrator was created") instead of guessing.
 */
class DecideAgentActionUseCase
{
    public function __construct(
        private AgentActionRegistry $actions,
        private AuthorizeActionUseCase $authorize,
        private SendMessageToChatUseCase $sendMessage,
    ) {}

    public function show(string $id, Admin $actor): array
    {
        return $this->present($this->expireIfDue($this->owned($id, $actor)));
    }

    /**
     * @param array<string, string> $secrets What the person typed into the card.
     *
     * @throws ValidationException when a secret is missing or something changed meanwhile (stays pending)
     * @throws AgentActionStateException when it was already decided or has expired
     */
    public function confirm(string $id, Admin $actor, array $secrets): array
    {
        $action = $this->expireIfDue($this->owned($id, $actor));
        $this->assertPending($action);
        $handler = $this->handler($action);

        foreach ($handler->requiredPermissions($action->arguments) as $slug) {
            $this->authorize->execute(AdminFactory::createFromModel($actor), $slug);
        }

        $handler->validateConfirmation($action->arguments, $secrets);

        try {
            $result = DB::transaction(function () use ($action, $handler, $secrets, $actor) {
                // Two clicks, two tabs: only the first one performs the write.
                $locked = AgentAction::whereKey($action->id)->lockForUpdate()->first();
                $this->assertPending($locked);

                $result = $handler->perform($locked->arguments, $secrets, (string) $actor->id);

                $locked->update([
                    'status' => AgentAction::CONFIRMED,
                    'result' => $result,
                    'decided_at' => now(),
                ]);

                return $result;
            });
        } catch (ValidationException|AgentActionStateException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('Agent action failed on confirmation', [
                'agent_action_id' => $action->id,
                'tool' => $action->tool,
                'error' => $e->getMessage(),
            ]);

            $error = str_starts_with($e::class, 'App\\Domain\\Exceptions\\')
                ? $e->getMessage()
                : __('agent_actions.unexpected');

            $action->update(['status' => AgentAction::FAILED, 'error' => $error, 'decided_at' => now()]);
            $this->announce($action, __('agent_actions.failed', ['what' => $this->what($action), 'error' => $error]));

            return $this->present($action->fresh());
        }

        $action->refresh();
        $this->announce($action, __('agent_actions.confirmed', ['what' => $this->what($action, $result['label'] ?? null)]));

        return $this->present($action);
    }

    public function cancel(string $id, Admin $actor): array
    {
        $action = $this->expireIfDue($this->owned($id, $actor));
        $this->assertPending($action);

        $action->update(['status' => AgentAction::CANCELLED, 'decided_at' => now()]);
        $this->announce($action, __('agent_actions.cancelled', ['what' => $this->what($action)]));

        return $this->present($action);
    }

    /** The PDF the proposal would create, or null when it has none to show. */
    public function preview(string $id, Admin $actor): ?string
    {
        $action = $this->owned($id, $actor);
        $handler = $this->handler($action);

        return $handler->supportsPreview() ? $handler->preview($action->arguments) : null;
    }

    private function owned(string $id, Admin $actor): AgentAction
    {
        return AgentAction::where('id', $id)->where('actor_id', (string) $actor->id)->first()
            ?? throw (new ModelNotFoundException())->setModel(AgentAction::class, [$id]);
    }

    private function expireIfDue(AgentAction $action): AgentAction
    {
        if ($action->hasExpired()) {
            $action->update(['status' => AgentAction::EXPIRED]);
        }

        return $action;
    }

    private function assertPending(AgentAction $action): void
    {
        if ($action->status === AgentAction::EXPIRED || $action->hasExpired()) {
            throw new AgentActionStateException(__('agent_actions.expired'), 410);
        }
        if ($action->status !== AgentAction::PENDING) {
            throw new AgentActionStateException(__('agent_actions.not_pending'), 409);
        }
    }

    private function handler(AgentAction $action): AgentActionInterface
    {
        // A stored proposal naming a tool that is no longer registered is
        // refused rather than guessed at.
        return $this->actions->forName($action->tool)
            ?? throw new AgentActionStateException(__('agent_actions.expired'), 410);
    }

    private function what(AgentAction $action, ?string $label = null): string
    {
        $label ??= $action->arguments['name'] ?? $action->arguments['title'] ?? '';

        return __("agent_actions.what_{$action->tool}", ['label' => $label]);
    }

    /** Posted as the assistant, in the same conversation; never fatal. */
    private function announce(AgentAction $action, string $text): void
    {
        try {
            $assistantId = DB::table('chat_user')
                ->where('chat_id', $action->chat_id)
                ->where('user_type', 'assistant')
                ->value('user_id');

            if ($assistantId === null) {
                return;
            }

            $this->sendMessage->execute(
                $action->chat_id,
                $text,
                ChatUserFactory::createFromChatUserData($assistantId, 'assistant'),
                'text',
                ['agent_action_outcome' => ['id' => $action->id, 'status' => $action->status]],
            );
        } catch (Throwable $e) {
            Log::warning('Could not post an agent action outcome to its chat', [
                'agent_action_id' => $action->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function present(AgentAction $action): array
    {
        $handler = $this->actions->forName($action->tool);

        return [
            'id' => $action->id,
            'tool' => $action->tool,
            'status' => $action->status,
            'summary' => $handler?->summarize($action->arguments) ?? $action->summary,
            'secret_fields' => $action->status === AgentAction::PENDING ? ($handler?->secretFields() ?? []) : [],
            'has_preview' => (bool) $handler?->supportsPreview(),
            'result' => $action->result,
            'error' => $action->error,
            'expires_at' => $action->expires_at?->toIso8601String(),
            'decided_at' => $action->decided_at?->toIso8601String(),
        ];
    }
}
