<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

/**
 * Kanonisches Manifest der Veröffentlichungsfassung (SEC-09). Die Autoren-App berechnet denselben Hash lokal;
 * Änderungen an Text oder Metadaten ändern den Hash und machen eine Freigabe ungültig.
 * Kanon: UTF-8, ohne BOM, Zeilenenden LF, genau ein abschließender Zeilenumbruch.
 */
final class Manifest
{
    public static function canonical(string $text): string
    {
        $t = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        $t = str_replace(["\r\n", "\r"], "\n", $t);
        return rtrim($t, "\n") . "\n";
    }

    public static function hash(string $text): string
    {
        return hash('sha256', self::canonical($text));
    }

    public static function validHash(string $h): bool
    {
        return (bool) preg_match('/^[0-9a-f]{64}$/', $h);
    }

    /**
     * Manifest aus Text und Medien. Ohne Medien identisch zu hash(); mit Medien wird jede Mediendatei samt Metadaten gebunden,
     * sodass eine Änderung an Bild, Alt-Text, Urheber oder Lizenz die Freigabe ungültig macht.
     * @param list<array{path:string,sha256:string,alt:string,caption:string,creator:string,license:string,source:string}> $media
     */
    public static function hashWithMedia(string $markdown, array $media): string
    {
        if ($media === []) {
            return self::hash($markdown);
        }
        usort($media, static fn($a, $b) => strcmp($a['path'], $b['path']));
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;
        $lines = ['BLOGSITE-MANIFEST-1', self::hash($markdown)];
        foreach ($media as $m) {
            $lines[] = json_encode([$m['path'], $m['sha256'], $m['alt'], $m['caption'], $m['creator'], $m['license'], $m['source']], $flags);
        }
        return hash('sha256', implode("\n", $lines) . "\n");
    }
}
