<?php

namespace App\Application\AgentActions;

use App\Domain\AgentTools\Exceptions\AgentToolFailure;
use App\Models\Template;

/**
 * The PDF template the model named, by id or by exact name.
 *
 * Each language of a template is its own row with the same name, so a name
 * can match several: the model is then told which languages exist and asks.
 */
trait FindsTemplates
{
    protected function findTemplate(string $reference): Template
    {
        $reference = trim($reference);

        if (($template = Template::find($reference)) !== null) {
            return $template;
        }

        $matches = Template::query()
            ->where('type', 'pdf')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($reference)])
            ->orderBy('locale')
            ->limit(20)
            ->get();

        if ($matches->count() === 1) {
            return $matches->first();
        }

        if ($matches->isEmpty()) {
            throw AgentToolFailure::validation(
                'No PDF template has that id or that exact name. Find it with list_templates and pass its id. '
                .'Never ask the person for an id: they do not see ids.'
            );
        }

        throw AgentToolFailure::validation(sprintf(
            '%d PDF templates are named "%s", one per language: %s. Each language is a separate template: ask the '
            .'person which language they mean, then pass its id.',
            $matches->count(),
            $reference,
            $matches->map(fn (Template $t) => $t->id.' ('.strtoupper((string) $t->locale).')')->implode(', '),
        ));
    }
}
