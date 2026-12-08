<?php

namespace App\Application\AgentActions;

use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Domain\Exceptions\AgentActionRefusedException;
use Illuminate\Database\Eloquent\Model;

/**
 * A proposal to change or delete a record that already exists.
 *
 * Neither can be undone, so three rules hold on top of ProposingTool:
 *
 *  - The card says so, and confirming requires the person to tick that they
 *    understand. DecideAgentActionUseCase enforces that server-side; the
 *    checkbox is only how the panel asks.
 *  - The record is read again at the click. If what the card showed no
 *    longer matches the database (someone edited or deleted it meanwhile),
 *    nothing is written: the person confirmed something that is no longer
 *    what they would be changing.
 *  - Refusals (their own account, the organisation owner, a system record)
 *    are asked when proposing, so the model can explain, and again when
 *    confirming, because the facts may have changed in between.
 *
 * Every write goes through a use case or an Eloquent model, never through a
 * query the model wrote: the model names a record and the fields to change,
 * and this code decides what that means.
 */
abstract class ChangingTool extends ProposingTool
{
    /** The record by the id stored in the proposal, or null when it is gone. */
    abstract protected function locate(string $id): ?Model;

    /**
     * What the card shows about the record. Compared at the click: any
     * difference means it changed after the person read the card. Values must
     * survive a JSON round trip (strings, numbers, booleans, null).
     *
     * @return array<string, mixed>
     */
    abstract protected function snapshot(Model $record): array;

    /**
     * Why this person may not do this to this record: a key under
     * `agent_actions`, or null.
     *
     * @param  array<string, mixed>  $changes  what an update would set; [] for a delete
     */
    protected function refusal(Model $record, string $actorId, array $changes): ?string
    {
        return null;
    }

    /** When proposing: a refusal goes back to the model, which tells the person why. */
    protected function refuseToModel(Model $record, string $actorId, array $changes = []): void
    {
        if (($key = $this->refusal($record, $actorId, $changes)) !== null) {
            throw AgentToolFailure::validation(__("agent_actions.{$key}", [], 'en'));
        }
    }

    /**
     * When confirming: the record exactly as the card showed it, or nothing
     * is done.
     *
     * @throws AgentActionRefusedException
     */
    protected function confirmable(array $arguments, string $actorId): Model
    {
        $record = $this->locate($arguments['target_id']);

        if ($record === null || $this->snapshot($record) != $arguments['before']) {
            throw new AgentActionRefusedException(__('agent_actions.stale'));
        }

        if (($key = $this->refusal($record, $actorId, $arguments['changes'] ?? [])) !== null) {
            throw new AgentActionRefusedException(__("agent_actions.{$key}"));
        }

        return $record;
    }

    /** "old → new" for one card line. */
    protected static function change(?string $from, ?string $to): string
    {
        $none = __('agent_actions.none');

        return ($from === null || $from === '' ? $none : $from).' → '.($to === null || $to === '' ? $none : $to);
    }

    protected static function yesNo(bool $value): string
    {
        return __($value ? 'agent_actions.yes' : 'agent_actions.no');
    }
}
