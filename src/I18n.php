<?php
declare(strict_types=1);

namespace BlogSite;

/**
 * Mehrsprachigkeit (ADR-I18N-001): Sprache automatisch erkennen, administrativ und je Benutzer festlegbar.
 * Reihenfolge: ?lang= (wird als Cookie gemerkt) > Cookie bs_lang > Accept-Language > Admin-Standard (APP_LANG) > de.
 * Das Cookie enthält nur den Sprachcode (funktional, kein Personenbezug, nichts in der Datenbank).
 */
final class I18n
{
    public const ALL = ['de', 'en'];
    public const COOKIE = 'bs_lang';

    private static string $lang = 'de';
    /** @var array<string,array<string,string>> */
    private static array $cache = [];

    /** @return list<string> aktivierte Sprachen (APP_LANGS), mindestens der Standard */
    public static function enabled(): array
    {
        $raw = (string) Env::get('APP_LANGS', 'de,en');
        $list = array_values(array_intersect(self::ALL, array_map('trim', preg_split('/[,+]/', $raw) ?: [])));
        return $list ?: ['de'];
    }

    public static function default(): string
    {
        $d = (string) Env::get('APP_LANG', 'de');
        return in_array($d, self::enabled(), true) ? $d : self::enabled()[0];
    }

    /** @param array<string,string> $server @param array<string,string> $get @param array<string,string> $cookie */
    public static function detect(array $server, array $get, array $cookie): string
    {
        $on = self::enabled();
        $explicit = (string) ($get['lang'] ?? '');
        if (in_array($explicit, $on, true)) {
            return $explicit;
        }
        $c = (string) ($cookie[self::COOKIE] ?? '');
        if (in_array($c, $on, true)) {
            return $c;
        }
        $best = '';
        $bestQ = 0.0;
        foreach (explode(',', (string) ($server['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $part) {
            if (!preg_match('/^\s*([a-zA-Z]{2})(?:-[a-zA-Z0-9-]+)?\s*(?:;\s*q=([0-9.]+))?\s*$/', $part, $m)) {
                continue;
            }
            $code = strtolower($m[1]);
            $q = isset($m[2]) ? (float) $m[2] : 1.0;
            if ($q > $bestQ && in_array($code, $on, true)) {
                $best = $code;
                $bestQ = $q;
            }
        }
        return $best !== '' ? $best : self::default();
    }

    /** Ermittelt die Sprache der Anfrage; merkt eine ausdrückliche Wahl (?lang=) als Cookie. */
    public static function init(): string
    {
        self::$lang = self::detect($_SERVER, $_GET, $_COOKIE);
        $explicit = (string) ($_GET['lang'] ?? '');
        if ($explicit === self::$lang && ($_COOKIE[self::COOKIE] ?? '') !== $explicit && !headers_sent()) {
            $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            setcookie(self::COOKIE, $explicit, ['expires' => time() + 31536000, 'path' => '/', 'secure' => $secure, 'samesite' => 'Lax']);
        }
        return self::$lang;
    }

    public static function set(string $lang): void
    {
        self::$lang = in_array($lang, self::ALL, true) ? $lang : 'de';
    }

    public static function lang(): string
    {
        return self::$lang;
    }

    /** @param array<string,string|int> $vars Platzhalter {name} */
    public static function t(string $key, array $vars = []): string
    {
        $dict = self::dict(self::$lang);
        $s = $dict[$key] ?? self::dict('de')[$key] ?? $key;
        foreach ($vars as $k => $v) {
            $s = str_replace('{' . $k . '}', (string) $v, $s);
        }
        return $s;
    }

    /** @return array<string,string> */
    public static function dict(string $lang): array
    {
        $lang = in_array($lang, self::ALL, true) ? $lang : 'de';
        return self::$cache[$lang] ??= require __DIR__ . '/Lang/' . $lang . '.php';
    }

    /** Teilmenge der Texte für app.js (data-i18n am html-Element). @return array<string,string> */
    public static function forJs(): array
    {
        $out = [];
        foreach ((self::dict(self::$lang) + self::dict('de')) as $k => $v) {
            if (preg_match('/^(theme\.|js\.|count\.|sheet\.|search\.hits|fav\.|refresh)/', $k)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** URL der aktuellen Seite in einer anderen Sprache (voller Seitenwechsel, setzt das Cookie). */
    public static function switchUrl(string $lang, string $uri): string
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $q);
        $q['lang'] = $lang;
        return ($path !== '' ? $path : '/') . '?' . http_build_query($q);
    }
}
