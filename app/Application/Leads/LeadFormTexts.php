<?php

namespace App\Application\Leads;

use App\Models\LeadForm;

/**
 * A form's wording (root docs/35 §2): the tenant's own where written, else
 * the default in the form's language. Stored blank rather than copied, so a
 * better default reaches every form that never reworded it.
 */
final class LeadFormTexts
{
    public const KEYS = ['title', 'intro', 'submit_label', 'success_message', 'consent_label', 'privacy_url'];

    /** @return array<string, ?string> */
    public function defaults(string $locale): array
    {
        $out = [];

        foreach (self::KEYS as $key) {
            $out[$key] = $key === 'privacy_url' ? null : (string) __('leads.defaults.'.$key, [], $locale);
        }

        return $out;
    }

    /** @return array<string, ?string> what the page shows */
    public function resolve(LeadForm $form): array
    {
        $defaults = $this->defaults((string) $form->locale);
        $texts = (array) $form->texts;
        $out = [];

        foreach (self::KEYS as $key) {
            $own = trim((string) ($texts[$key] ?? ''));
            $out[$key] = $own !== '' ? $own : $defaults[$key];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $texts  as posted, already validated
     * @return array<string, ?string> as stored
     */
    public function normalise(array $texts): array
    {
        $out = [];

        foreach (self::KEYS as $key) {
            $value = trim((string) ($texts[$key] ?? ''));
            $out[$key] = $value === '' ? null : $value;
        }

        return $out;
    }
}
