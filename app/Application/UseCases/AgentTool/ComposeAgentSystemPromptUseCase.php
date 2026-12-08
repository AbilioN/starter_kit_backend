<?php

namespace App\Application\UseCases\AgentTool;

use App\Domain\AgentActions\AgentActionInterface;
use App\Domain\AgentTools\AdminToolRegistry;
use Illuminate\Support\Facades\File;

/**
 * Builds the system prompt the worker receives: the agent's own persona, then
 * the tool-use block.
 *
 * **Laravel composes this, not the worker.** Only this side knows the profile,
 * the resolved catalogue and the budget config — and composing here means the
 * exact prompt that was sent is reproducible server-side rather than assembled
 * somewhere it cannot be inspected.
 *
 * **The tool block is appended, never substituted.** Replacing the persona
 * would silently undo roadmap 4.3, where a GodAdmin curating that prompt is the
 * product feature.
 *
 * With no tools the persona is returned untouched, so a turn is byte-identical
 * to one from before this existed.
 */
class ComposeAgentSystemPromptUseCase
{
    /**
     * With no writing tool, the agent is told it cannot write. With one, it is
     * told what a writing tool really does — prepare a card — because a model
     * that believes it created something will say so, and the person will
     * believe it too.
     */
    private const READ_ONLY_RULE = '- You are read-only. If asked to create, change or delete anything, say so plainly and point to the interface.';

    private const WRITE_RULE = "- Tools marked (needs confirmation) never change anything by themselves: they prepare a card under your reply, and the change happens only if the person clicks Confirm on it. Before calling one, make sure you have what it needs; if something essential is missing, ask one short question instead of inventing it. Look names up first (roles, types, people) rather than guessing them.\n"
        ."- After calling one, say in one or two sentences what you prepared and ask the person to check the card and confirm. Never say it is done, and never ask for a password in the chat: the card asks for it.\n"
        ."- Tools marked (cannot be undone) change or delete a record that exists. Use one only when the person asks for that change. Look the record up first so you have the right one; if more than one could match, ask which. When you propose it, say exactly what will change or be deleted, say plainly that it cannot be undone, and ask whether they want to go ahead: they answer on the card.\n"
        ."- A card exists only if you called its tool in this reply. Earlier replies in this conversation show your words but not the calls behind them, so to prepare another change, call the tool again; never say a card is there when you have not called one.\n"
        ."- You change data only through these tools, one record at a time. Never write SQL, code or queries, and never offer to.\n"
        .'- For anything your tools cannot do, say so plainly and point to the screen where it is done.';

    public function __construct(private AdminToolRegistry $tools) {}

    /**
     * @param  array<int, array>  $toolSpecs  as sent to OpenAI
     */
    public function execute(?string $personaPrompt, array $toolSpecs): ?string
    {
        if ($toolSpecs === []) {
            return $personaPrompt;
        }

        $block = trim($this->renderToolBlock($toolSpecs));

        if ($block === '') {
            return $personaPrompt;
        }

        return $personaPrompt === null || trim($personaPrompt) === ''
            ? $block
            : trim($personaPrompt)."\n\n".$block;
    }

    private function renderToolBlock(array $toolSpecs): string
    {
        $template = $this->template();

        return str_replace(
            ['{{TOOLS}}', '{{MAX_CALLS}}', '{{MAX_ROUNDS}}', '{{TODAY}}', '{{WRITE_RULE}}', '{{LANGUAGE}}'],
            [
                $this->renderTools($toolSpecs),
                (string) config('agent_tools.max_tool_calls'),
                (string) config('agent_tools.max_rounds'),
                $this->today(),
                $this->hasWritingTool($toolSpecs) ? self::WRITE_RULE : self::READ_ONLY_RULE,
                $this->language(),
            ],
            $template,
        );
    }

    /**
     * A model has no clock, and without one an agenda tool is unusable.
     *
     * Found live on 2026-09-05: asked what was booked "on Saturday the 12th of
     * September", the model called list_appointments for **2023** — a year it
     * had no way of knowing was wrong. The tool worked perfectly and the answer
     * was still useless.
     *
     * In the tool block rather than the persona, so a turn with no tools stays
     * byte-identical to one from before any of this existed — the property this
     * class's docblock already protects.
     *
     * The tenant's own timezone, because "today" in Lisbon is not today in
     * São Paulo and the agenda is stored in neither.
     */
    /**
     * The language of the person's panel, the fallback when the model cannot
     * tell what language a message is in. Only a fallback: the panel's
     * language and the language someone types in can differ (the demo owner
     * runs the panel in French and writes in Portuguese). The locale is the
     * sender's: it rides in the queue payload and is restored per job.
     */
    private function language(): string
    {
        $locale = app()->getLocale();

        return self::LANGUAGES[strtolower(substr($locale, 0, 2))] ?? $locale;
    }

    private const LANGUAGES = ['en' => 'English', 'pt' => 'Portuguese', 'es' => 'Spanish', 'fr' => 'French'];

    private function today(): string
    {
        $timezone = (string) (\App\Helpers\Settings::get('app.timezone') ?: config('app.timezone', 'UTC'));

        try {
            $now = \Carbon\CarbonImmutable::now($timezone);
        } catch (\Throwable) {
            $now = \Carbon\CarbonImmutable::now('UTC');
            $timezone = 'UTC';
        }

        return sprintf(
            'Today is %s, %s (timezone %s).',
            $now->format('l'),
            $now->toDateString(),
            $timezone,
        );
    }

    /**
     * Rendered from the same specs that go into the payload — never written by
     * hand. A hardcoded list would advertise tools this agent does not have on
     * this plan, which wastes budget on refusals and teaches the model to
     * expect capabilities that are not there.
     */
    /**
     * An overview: each tool's name, whether it needs confirmation or cannot
     * be undone, and the first sentence of its description.
     *
     * The full description and the argument schema travel in the request's
     * `tools` array, and every provider puts that in front of the model
     * itself (Qwen's template writes it into this very system message). This
     * list used to restate both, which on 2026-12-08 made the AI helper's
     * prompt about 7,300 tokens before any history, against an 8,192-token
     * context on the local model. Ollama drops the START of an overlong
     * prompt silently, and the start is the persona and these rules.
     */
    private function renderTools(array $toolSpecs): string
    {
        $lines = [];

        foreach ($toolSpecs as $spec) {
            $function = $spec['function'] ?? [];
            $lines[] = sprintf(
                '- `%s`%s — %s',
                $function['name'] ?? '?',
                $this->marker($function['name'] ?? ''),
                self::firstSentence((string) ($function['description'] ?? '')),
            );
        }

        return implode("\n", $lines);
    }

    private static function firstSentence(string $text): string
    {
        return preg_match('/^(.+?[.!?])(\s|$)/s', trim($text), $m) === 1 ? $m[1] : trim($text);
    }

    private function hasWritingTool(array $toolSpecs): bool
    {
        foreach ($toolSpecs as $spec) {
            if ($this->isWriting($spec['function']['name'] ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function isWriting(string $name): bool
    {
        return (bool) $this->tools->forName($name)?->isMutating();
    }

    private function marker(string $name): string
    {
        $tool = $this->tools->forName($name);

        if (! $tool?->isMutating()) {
            return '';
        }

        return $tool instanceof AgentActionInterface && $tool->effect() !== 'create'
            ? ' (needs confirmation, cannot be undone)'
            : ' (needs confirmation)';
    }

    private function template(): string
    {
        $path = resource_path('prompts/agent-tool-use.md');

        // A missing template must not take the chat down with it: the agent
        // keeps its persona and simply stops being told about its tools.
        return File::exists($path) ? File::get($path) : '';
    }
}
