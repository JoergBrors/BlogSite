<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

/**
 * Wandelt Absätze, die nur aus einem Link auf YouTube oder Vimeo bestehen, in eine Zwei-Klick-Einbettung um (ADR-GENERAL, ADR-016).
 * Das Ergebnis enthält weder iframe noch externe Vorschaubilder; ein Skript lädt den Player erst nach ausdrücklichem Klick.
 */
final class VideoRenderer
{
    public static function apply(string $html): string
    {
        return (string) preg_replace_callback('#<p><a href="([^"]+)"[^>]*>(.*?)</a></p>#s', static function ($m) {
            $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $v = VideoLink::parse($href);
            if (!$v) {
                return $m[0];
            }
            $e = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $title = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $title = $title === '' ? 'Video' : mb_substr($title, 0, 200);
            $name = VideoLink::label($v['provider']);
            return '<figure class="video-embed" data-provider="' . $v['provider'] . '" data-id="' . $v['id'] . '" data-start="' . $v['start'] . '" data-title="' . $e($title) . '">'
                . '<div class="video-stage"><button type="button" class="video-load btn btn-primary" aria-label="' . $e($title) . ': Video von ' . $name . ' laden">▶ Video laden</button></div>'
                . '<figcaption><strong>' . $e($title) . '</strong> <span class="meta">Beim Laden werden Daten an ' . $name . ' übertragen.</span> '
                . '<a href="' . $e($v['provider'] === 'youtube' ? 'https://www.youtube.com/watch?v=' . $v['id'] : 'https://vimeo.com/' . $v['id']) . '" rel="noopener noreferrer">Auf ' . $name . ' ansehen</a></figcaption></figure>';
        }, $html);
    }
}
