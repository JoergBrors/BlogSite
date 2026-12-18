<?php
declare(strict_types=1);

namespace BlogSite;

use League\CommonMark\GithubFlavoredMarkdownConverter;

/** Sicheres Markdown → HTML. Roh-HTML wird entfernt, unsichere Link-Schemata verworfen (SEC-05). */
final class Markdown
{
    public static function toHtml(string $md): string
    {
        $converter = new GithubFlavoredMarkdownConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
        ]);
        $html = (string) $converter->convert($md);
        // Tabellen horizontal scrollbar, fokussierbar für Tastaturbedienung (ADR-011)
        $html = str_replace('<table', '<div class="table-wrap" role="region" aria-label="Tabelle" tabindex="0"><table', $html);
        $html = str_replace('</table>', '</table></div>', $html);
        // Codeblöcke können horizontal scrollen: per Tastatur fokussierbar (WCAG 2.1.1)
        $html = str_replace('<pre>', '<pre tabindex="0">', $html);
        // Externe Links ohne Referrer/Opener
        return (string) preg_replace('/<a href="(https?:\/\/[^"]+)"/', '<a href="$1" rel="noopener noreferrer"', $html);
    }

    public static function toText(string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['</p>', '</li>', '</h2>', '</h3>', '<br>'], ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
