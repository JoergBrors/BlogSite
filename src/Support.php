<?php
declare(strict_types=1);

namespace BlogSite;

/**
 * Öffentlicher Supportbereich (ADR-SUPPORT-001). Seiten werden beim Build aus docs/support/{de,en}/ in HTML-Fragmente umgewandelt
 * (tools/build-support.php → templates/support/); zur Laufzeit wird kein Markdown aus Nutzerdaten verarbeitet.
 * Downloads entstehen ausschließlich aus dem Release-Manifest dieser Installation.
 */
final class Support
{
    public const SLUG = '/^[a-z0-9][a-z0-9-]{0,60}$/';

    /** @return list<array{slug:string,group:string,title:string,text:string}> */
    public static function index(string $lang, ?string $dir = null): array
    {
        $dir ??= dirname(__DIR__) . '/templates/support';
        $f = "$dir/$lang/_index.php";
        if (!preg_match('/^[a-z]{2}$/', $lang) || !is_file($f)) {
            return $lang === 'de' ? [] : self::index('de', $dir);
        }
        $x = require $f;
        return is_array($x) ? $x : [];
    }

    /** @return array{title:string,html:string,group:string}|null */
    public static function page(string $lang, string $slug, ?string $dir = null): ?array
    {
        $dir ??= dirname(__DIR__) . '/templates/support';
        if (preg_match(self::SLUG, $slug) !== 1) {
            return null;
        }
        foreach (self::index($lang, $dir) as $e) {
            if ($e['slug'] === $slug) {
                $l = is_file("$dir/$lang/$slug.html") ? $lang : 'de';
                $html = @file_get_contents("$dir/$l/$slug.html");
                return $html === false ? null : ['title' => $e['title'], 'html' => $html, 'group' => $e['group']];
            }
        }
        return null;
    }

    /** Einfache eigene Suche (kein externer Dienst): Titeltreffer zählen mehr als Texttreffer. @return list<array{slug:string,group:string,title:string,snippet:string}> */
    public static function search(string $lang, string $q, ?string $dir = null): array
    {
        $terms = array_values(array_filter(preg_split('/\s+/u', mb_strtolower(trim($q))) ?: [], static fn($t) => mb_strlen($t) >= 2));
        if (!$terms) {
            return [];
        }
        $out = [];
        foreach (self::index($lang, $dir) as $e) {
            $title = mb_strtolower($e['title']);
            $text = mb_strtolower($e['text']);
            $score = 0;
            foreach ($terms as $t) {
                $inTitle = str_contains($title, $t);
                $inText = str_contains($text, $t);
                if (!$inTitle && !$inText) {
                    continue 2; // alle Begriffe müssen vorkommen
                }
                $score += ($inTitle ? 10 : 0) + ($inText ? 1 : 0);
            }
            $pos = mb_strpos($text, $terms[0]);
            $snippet = $pos === false ? mb_substr($e['text'], 0, 140) : mb_substr($e['text'], max(0, $pos - 50), 160);
            $out[] = ['slug' => $e['slug'], 'group' => $e['group'], 'title' => $e['title'], 'snippet' => trim($snippet), 'score' => $score];
        }
        usort($out, static fn($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['title'], $b['title']));
        return array_map(static fn($r) => array_diff_key($r, ['score' => 1]), $out);
    }

    /**
     * Downloads aus dem Release-Manifest. Ohne gültiges Manifest oder ohne Artefakt erscheint nichts.
     * @return array{version:string,commit:string,connectApi:string,files:list<array{name:string,sha256:string,size:int,url:?string}>}|null
     */
    public static function downloads(?string $manifestFile = null, ?string $baseUrl = null): ?array
    {
        $manifestFile ??= dirname(__DIR__) . '/release-manifest.json';
        $baseUrl ??= (string) Env::get('RELEASE_BASE_URL', '');
        $raw = is_file($manifestFile) ? @file_get_contents($manifestFile) : false;
        $m = $raw === false ? null : json_decode($raw, true);
        if (!is_array($m) || !is_string($m['version'] ?? null) || preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $m['version']) !== 1 || !is_array($m['artifacts'] ?? null)) {
            return null;
        }
        $base = preg_match('#^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$#', $baseUrl) === 1 ? rtrim($baseUrl, '/') : '';
        $files = [];
        foreach ($m['artifacts'] as $a) {
            $n = is_array($a) ? ($a['name'] ?? null) : null;
            $h = is_array($a) ? ($a['sha256'] ?? null) : null;
            if (!is_string($n) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}$/', $n) !== 1 || !is_string($h) || preg_match('/^[0-9a-f]{64}$/', $h) !== 1) {
                continue; // ungültige Einträge werden nie angezeigt
            }
            $files[] = ['name' => $n, 'sha256' => $h, 'size' => (int) ($a['size'] ?? 0), 'url' => $base !== '' ? $base . '/v' . $m['version'] . '/' . rawurlencode($n) : null];
        }
        $commit = is_string($m['commit'] ?? null) && preg_match('/^[0-9a-f]{40}$/', $m['commit']) === 1 ? $m['commit'] : '';
        $api = is_string($m['compatibility']['connect_api'] ?? null) ? mb_substr($m['compatibility']['connect_api'], 0, 40) : '';
        return ['version' => $m['version'], 'commit' => $commit, 'connectApi' => $api, 'files' => $files];
    }
}
