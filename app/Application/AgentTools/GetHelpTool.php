<?php

namespace App\Application\AgentTools;

use App\Domain\AgentTools\AgentToolContext;
use App\Domain\AgentTools\AgentToolInterface;
use App\Domain\AgentTools\AgentToolResult;
use App\Domain\AgentTools\Exceptions\AgentToolFailure;

/**
 * How the panel works, from a curated corpus (resources/help/en/*.md).
 *
 * Written by hand against the real menu, so the assistant teaches the panel
 * that exists rather than a plausible one. The corpus is English; the model
 * answers in the person's language. A topic is a file name, which keeps the
 * argument a closed set rather than a path.
 */
final class GetHelpTool implements AgentToolInterface
{
    public function name(): string
    {
        return 'get_help';
    }

    public function description(): string
    {
        return 'How to do things in this admin panel: where each screen is, what its buttons do and which '
            .'permission it needs. Call it before explaining the panel. Omit `topic` to list the topics.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'topic' => ['type' => 'string', 'enum' => self::topics()],
            ],
            'additionalProperties' => false,
        ];
    }

    public function permission(): ?string
    {
        // Explaining the panel reveals nothing a menu does not.
        return null;
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function execute(array $arguments, AgentToolContext $context): AgentToolResult
    {
        $topic = $arguments['topic'] ?? null;

        if ($topic === null) {
            return AgentToolResult::scalar(['topics' => self::topics()]);
        }
        if (! in_array($topic, self::topics(), true)) {
            throw AgentToolFailure::validation('Unknown topic. Topics: '.implode(', ', self::topics()).'.');
        }

        return AgentToolResult::scalar(['topic' => $topic, 'text' => file_get_contents(self::directory()."/{$topic}.md")]);
    }

    /** @return list<string> */
    public static function topics(): array
    {
        $files = glob(self::directory().'/*.md') ?: [];
        sort($files);

        return array_map(fn (string $file) => basename($file, '.md'), $files);
    }

    private static function directory(): string
    {
        return resource_path('help/en');
    }
}
