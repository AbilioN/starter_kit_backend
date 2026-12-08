<?php

namespace App\Domain\ValueObjects;

/**
 * What a list screen asks for beyond the page number: a search and an order.
 *
 * ## Why this exists (CRM roadmap 2.3)
 *
 * The panel used to filter on the client, over the one page it had loaded:
 * typing "Maria" into the users screen searched fifteen people out of however
 * many the tenant had, and said "0 found" when Maria was on page three. A
 * search that silently looks at a fraction of the data is worse than none,
 * because the answer looks authoritative. Filtering and ordering belong to
 * the query that knows every row.
 *
 * ## The sort column is a NAME, never a column
 *
 * `$sort` is a key the controller has already checked against the screen's
 * own allow-list, and the repository maps it to a column. A request parameter
 * never reaches `orderBy()` as a column name.
 */
final class ListQuery
{
    public const ASC = 'asc';
    public const DESC = 'desc';

    public function __construct(
        public readonly ?string $search = null,
        public readonly string $sort = 'created_at',
        public readonly string $direction = self::DESC,
    ) {}

    /**
     * The escape character for every LIKE built from a search.
     *
     * Not the backslash. MySQL treats `\` as LIKE's escape by default and
     * SQLite — the engine the suite runs on — treats it as nothing at all, so
     * an escaped `\%` matched a literal percent sign in production and every
     * row in the tests. Naming the character with `ESCAPE` is the one spelling
     * both engines read the same way.
     */
    public const LIKE_ESCAPE = '!';

    /** A search term ready for {@see self::likeClause()}, matching anywhere in the value. */
    public function containsPattern(): ?string
    {
        $term = trim((string) $this->search);

        if ($term === '') {
            return null;
        }

        // Escaped, so a person searching for "50%" finds "50%" rather than
        // every value that starts with "50".
        $e = self::LIKE_ESCAPE;

        return '%'.str_replace([$e, '%', '_'], [$e.$e, $e.'%', $e.'_'], $term).'%';
    }

    /**
     * `<column> LIKE ? ESCAPE '!'`, for `whereRaw($clause, [$pattern])`.
     *
     * `$column` must be a name written in code — never a request parameter.
     */
    public static function likeClause(string $column): string
    {
        return $column." like ? escape '".self::LIKE_ESCAPE."'";
    }
}
