<?php

namespace App\Application\Services;

/**
 * Text a tenant writes in several languages, stored as a map
 * (`{ "pt": "…", "en": "…" }`, the shape `plan_element_types.labels` uses),
 * and the one rule every reader resolves it by (root docs/31 §2.2):
 *
 *  1. the reader's language (the request's locale);
 *  2. the tenant's `locales.default`;
 *  3. the first language written, in the product's order
 *     (`config('app.available_locales')`), so the answer does not depend on
 *     how a database happens to order a JSON object's keys.
 *
 * What may be STORED is bounded by the product's languages, never by the
 * tenant's enabled ones (TenantLocales): turning a language off hides its
 * tab and never deletes its text.
 *
 * Not a singleton: the tenant default is remembered per instance, and an
 * instance lives as long as the screen that asked for it.
 */
class TranslatedText
{
    private ?string $tenantDefault = null;

    public function __construct(private TenantLocales $locales) {}

    /** The text in the reader's language, else the tenant's default, else the first written; null if none. */
    public function resolve(mixed $map, ?string $locale = null): ?string
    {
        return self::pick($map, $locale ?? app()->getLocale(), $this->tenantDefault ??= $this->locales->default());
    }

    /** The first of these languages the map has, else its first value. */
    public static function pick(mixed $map, ?string ...$preferred): ?string
    {
        $map = self::readable($map);

        foreach ($preferred as $locale) {
            if ($locale !== null && isset($map[$locale])) {
                return $map[$locale];
            }
        }

        return $map === [] ? null : reset($map);
    }

    /**
     * What a map may store: the product's languages only, each trimmed, the
     * empty ones dropped, in the product's order.
     *
     * @return array<string, string>
     */
    public static function clean(mixed $map): array
    {
        if (! is_array($map)) {
            return [];
        }

        $clean = [];

        foreach (self::languages() as $locale) {
            $value = $map[$locale] ?? null;

            if (is_string($value) && trim($value) !== '') {
                $clean[$locale] = trim($value);
            }
        }

        return $clean;
    }

    /** The keys of a sent map that are not one of the product's languages. @return array<int, string> */
    public static function unknownLanguages(mixed $map): array
    {
        return is_array($map)
            ? array_values(array_diff(array_map('strval', array_keys($map)), self::languages()))
            : [];
    }

    /**
     * For reading: the product's languages first, in its order, then any
     * other language a map still carries (a language the product stopped
     * shipping still has text worth showing over nothing).
     *
     * @return array<string, string>
     */
    private static function readable(mixed $map): array
    {
        if (! is_array($map)) {
            return [];
        }

        $rest = [];

        foreach ($map as $locale => $value) {
            if (is_string($locale) && ! in_array($locale, self::languages(), true) && is_string($value) && trim($value) !== '') {
                $rest[$locale] = trim($value);
            }
        }

        return self::clean($map) + $rest;
    }

    /** @return array<int, string> */
    private static function languages(): array
    {
        return array_values((array) config('app.available_locales', ['en']));
    }
}
