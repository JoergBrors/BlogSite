<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

/**
 * Erkennt Videolinks erlaubter Anbieter (YouTube, Vimeo) und baut daraus ausschließlich aus Anbieter und ID die Einbettungsadresse.
 * Eine Adresse aus dem Artikeltext wird nie als iframe-Quelle übernommen. Microsoft Stream und alle übrigen HTTPS-Links bleiben normale Links.
 */
final class VideoLink
{
    /** @return array{provider:string,id:string,start:int}|null */
    public static function parse(string $url): ?array
    {
        $p = parse_url(trim($url));
        if (!$p || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['port']) || empty($p['host'])) {
            return null;
        }
        $host = strtolower((string) $p['host']);
        $path = (string) ($p['path'] ?? '');
        parse_str((string) ($p['query'] ?? ''), $q);
        $yt = '/^[A-Za-z0-9_-]{11}$/';
        $start = 0;
        foreach (['t', 'start'] as $k) {
            if (isset($q[$k]) && is_string($q[$k]) && preg_match('/^(\d{1,5})s?$/', $q[$k], $m)) {
                $start = min(86400, (int) $m[1]);
            }
        }
        if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'], true)) {
            if ($path === '/watch' && isset($q['v']) && is_string($q['v']) && preg_match($yt, $q['v'])) {
                return ['provider' => 'youtube', 'id' => $q['v'], 'start' => $start];
            }
            if (preg_match('#^/(?:embed|shorts|live)/([A-Za-z0-9_-]{11})$#', $path, $m)) {
                return ['provider' => 'youtube', 'id' => $m[1], 'start' => $start];
            }
            return null;
        }
        if ($host === 'youtu.be' && preg_match('#^/([A-Za-z0-9_-]{11})$#', $path, $m)) {
            return ['provider' => 'youtube', 'id' => $m[1], 'start' => $start];
        }
        if (in_array($host, ['vimeo.com', 'www.vimeo.com'], true) && preg_match('#^/(\d{6,12})$#', $path, $m)) {
            return ['provider' => 'vimeo', 'id' => $m[1], 'start' => 0];
        }
        if ($host === 'player.vimeo.com' && preg_match('#^/video/(\d{6,12})$#', $path, $m)) {
            return ['provider' => 'vimeo', 'id' => $m[1], 'start' => 0];
        }
        return null;
    }

    public static function label(string $provider): string
    {
        return $provider === 'vimeo' ? 'Vimeo' : 'YouTube';
    }
}
