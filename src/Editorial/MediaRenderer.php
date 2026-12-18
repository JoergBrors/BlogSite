<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

/** Ersetzt lokale Bildverweise (media/<sha>.<ext>) durch die öffentliche Auslieferung samt Bildunterschrift und Quellenangabe. */
final class MediaRenderer
{
    /** @param list<array<string,mixed>> $media @return string */
    public static function apply(string $html, array $media): string
    {
        $by = [];
        foreach ($media as $m) {
            $by[$m['path']] = $m;
        }
        $html = (string) preg_replace_callback('#<p><img src="(media/[0-9a-f]{64}\.(?:jpg|png|webp))" alt="[^"]*"(?: title="[^"]*")? ?/></p>#', function ($x) use ($by) {
            $m = $by[$x[1]] ?? null;
            if (!$m) {
                return $x[0];
            }
            $e = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $credit = ['Bild: ' . $e($m['creator']), 'Lizenz: ' . $e($m['license'])];
            if ($m['source'] !== '') {
                $credit[] = 'Quelle: ' . (preg_match('#^https://[^\s"<>]+$#', $m['source']) ? '<a href="' . $e($m['source']) . '" rel="noopener noreferrer">' . $e($m['source']) . '</a>' : $e($m['source']));
            }
            $cap = ($m['caption'] !== '' ? '<span class="cap">' . $e($m['caption']) . '</span> ' : '') . '<span class="credit">' . implode(' · ', $credit) . '</span>';
            return '<figure class="media">' . self::img($m) . '<figcaption>' . $cap . '</figcaption></figure>';
        }, $html);
        return (string) preg_replace_callback('#<img src="(media/[0-9a-f]{64}\.(?:jpg|png|webp))" alt="([^"]*)"(?: title="[^"]*")? ?/>#', static fn($x) => isset($by[$x[1]]) ? self::img($by[$x[1]], $x[2]) : $x[0], $html);
    }

    /** @param array<string,mixed> $m */
    private static function img(array $m, ?string $escapedAlt = null): string
    {
        $alt = $escapedAlt ?? htmlspecialchars($m['alt'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<img src="/media/' . $m['sha256'] . '.' . $m['ext'] . '" alt="' . $alt . '" width="' . (int) $m['width'] . '" height="' . (int) $m['height'] . '" loading="lazy" decoding="async">';
    }
}
