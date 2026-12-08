<?php

namespace App\Application\AgentActions;

use App\Domain\AgentActions\AgentActionInterface;
use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\AgentToolInterface;
use App\Domain\AgentTools\AgentToolResult;
use App\Models\AgentAction;

/**
 * A writing tool: the model calls it, and it writes NOTHING but a proposal.
 *
 * `execute()` is the model's half — normalise what it asked for (resolve a
 * role by name, an admin by email), refuse what cannot work with a message the
 * model can act on, and store the result as a pending AgentAction. The reply
 * that closes the turn carries that action as a card, and the other half of
 * this class (AgentActionInterface) runs only when a person clicks Confirm.
 *
 * Why both halves live in one class: the proposal and the write must agree on
 * what the arguments mean, and keeping them side by side is what stops them
 * drifting apart.
 */
abstract class ProposingTool implements AgentToolInterface, AgentActionInterface
{
    /** How long a card stays confirmable. Long enough to read it, short enough not to linger. */
    public const TTL_MINUTES = 60;

    final public function isMutating(): bool
    {
        return true;
    }

    public function effect(): string
    {
        return 'create';
    }

    /**
     * The proposal as it will be stored and later performed.
     *
     * @throws \App\Domain\AgentTools\Exceptions\AgentToolFailure with a message the model can fix
     */
    abstract protected function normalize(array $arguments, AgentToolContext $context): array;

    public function requiredPermissions(array $arguments): array
    {
        return array_values(array_filter([$this->permission()]));
    }

    public function secretFields(): array
    {
        return [];
    }

    public function validateConfirmation(array $arguments, array $secrets): void
    {
    }

    public function supportsPreview(array $arguments): bool
    {
        return false;
    }

    public function preview(array $arguments): ?string
    {
        return null;
    }

    final public function execute(array $arguments, AgentToolContext $context): AgentToolResult
    {
        $normalized = $this->normalize($arguments, $context);

        // A model that repeats a call in one turn must not leave two cards for
        // the same thing.
        $action = AgentAction::query()
            ->where('openai_request_id', $context->openaiRequestId)
            ->where('tool', $this->name())
            ->where('status', AgentAction::PENDING)
            ->get()
            ->first(fn (AgentAction $existing) => $existing->arguments == $normalized);

        $action ??= AgentAction::create([
            'chat_id' => $context->chatId,
            'openai_request_id' => $context->openaiRequestId,
            'actor_id' => $context->actorId,
            'tool' => $this->name(),
            'arguments' => $normalized,
            'summary' => $this->summarize($normalized),
            'status' => AgentAction::PENDING,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        $secrets = array_column($this->secretFields(), 'key');

        $result = [
            'status' => 'awaiting_confirmation',
            'action_id' => $action->id,
            'proposal' => array_map(fn (array $line) => "{$line['label']}: {$line['value']}", $action->summary),
        ];

        if ($this->effect() === 'create') {
            $result['next_step'] = 'Nothing has been created yet. In one or two sentences, tell the person what you '
                .'prepared and that it happens only when they click Confirm on the card under your message'
                .($secrets === [] ? '' : ', where they will also type: '.implode(', ', $secrets))
                .'. Never say it is done.';
        } else {
            // An update or a delete is the one case where the reply itself
            // must ASK, not only describe: the person has to know before they
            // click that there is no way back.
            $result['cannot_be_undone'] = true;
            $result['next_step'] = 'Nothing has been '.($this->effect() === 'delete' ? 'deleted' : 'changed').' yet. '
                .'In the person\'s language: say exactly what will be '
                .($this->effect() === 'delete' ? 'deleted' : 'changed (each field, from what to what)')
                .', say plainly that this CANNOT be undone, and ask whether they want to go ahead. They answer by '
                .'confirming on the card under your message, where they must also tick that they understand it '
                .'cannot be undone. Never say it is done.';
        }

        return AgentToolResult::scalar($result);
    }
}
