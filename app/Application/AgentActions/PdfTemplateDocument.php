<?php

namespace App\Application\AgentActions;

/**
 * Turns what the model wrote for a PDF template into the template's HTML.
 *
 * The model never supplies HTML. It writes plain text in a tiny subset of
 * markdown — `## ` for a section heading, `- ` for a list item, `**bold**`,
 * blank lines between paragraphs — and every character of it is escaped here
 * before the structure is added. That matters twice: mPDF fetches whatever an
 * `<img src>` names, so model-written HTML would be a way to make the server
 * request internal URLs; and a small model writes this subset far more
 * reliably than it writes valid HTML.
 *
 * Placeholders such as `{first_name}` pass through untouched (escaping leaves
 * braces alone), so the template fills in like any hand-written one.
 */
class PdfTemplateDocument
{
    public static function html(string $title, string $body, ?string $footer, ?string $logoDataUri): string
    {
        $parts = [];

        if ($logoDataUri !== null) {
            $parts[] = '<div class="logo"><img src="'.$logoDataUri.'" alt="" /></div>';
        }

        $parts[] = '<h1>'.self::inline($title).'</h1>';
        $parts[] = self::blocks($body);

        if ($footer !== null && trim($footer) !== '') {
            $parts[] = '<div class="footer">'.self::inline($footer).'</div>';
        }

        return "<style>\n"
            ."body { font-family: sans-serif; font-size: 11pt; color: #222; line-height: 1.45; }\n"
            .".logo { margin-bottom: 12px; } .logo img { max-height: 64px; max-width: 220px; }\n"
            ."h1 { font-size: 20pt; margin: 0 0 14px; color: #1f3a5f; }\n"
            ."h2 { font-size: 13pt; margin: 18px 0 6px; color: #1f3a5f; border-bottom: 1px solid #d5dce6; padding-bottom: 3px; }\n"
            ."p { margin: 0 0 9px; } ul { margin: 0 0 9px 18px; padding: 0; }\n"
            .".footer { margin-top: 28px; font-size: 8.5pt; color: #777; border-top: 1px solid #e3e3e3; padding-top: 6px; }\n"
            ."</style>\n"
            .implode("\n", $parts)."\n";
    }

    /** Number of `## ` headings, for the card. */
    public static function headings(string $body): array
    {
        preg_match_all('/^\s*#{1,3}\s+(.+)$/m', $body, $matches);

        return array_map('trim', $matches[1]);
    }

    /** Every `{placeholder}` used, without braces. */
    public static function placeholders(string ...$texts): array
    {
        preg_match_all('/\{([a-z][a-z0-9_]*)\}/', implode("\n", $texts), $matches);

        return array_values(array_unique($matches[1]));
    }

    private static function blocks(string $body): string
    {
        $html = [];
        $chunks = preg_split('/\n\s*\n/', str_replace("\r\n", "\n", trim($body))) ?: [];

        foreach ($chunks as $chunk) {
            $lines = array_values(array_filter(array_map('rtrim', explode("\n", $chunk)), fn ($l) => trim($l) !== ''));
            if ($lines === []) {
                continue;
            }

            // A heading may be followed directly by its paragraph, without a blank line.
            if (preg_match('/^\s*#{1,3}\s+(.+)$/', $lines[0], $m) === 1) {
                $html[] = '<h2>'.self::inline($m[1]).'</h2>';
                array_shift($lines);
                if ($lines === []) {
                    continue;
                }
            }

            $isList = array_reduce($lines, fn ($all, $l) => $all && preg_match('/^\s*[-*]\s+/', $l) === 1, true);

            $html[] = $isList
                ? '<ul>'.implode('', array_map(fn ($l) => '<li>'.self::inline(preg_replace('/^\s*[-*]\s+/', '', $l)).'</li>', $lines)).'</ul>'
                : '<p>'.implode('<br />', array_map(fn ($l) => self::inline(trim($l)), $lines)).'</p>';
        }

        return implode("\n", $html);
    }

    private static function inline(string $text): string
    {
        $escaped = htmlspecialchars(trim($text), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $escaped) ?? $escaped;
    }
}
