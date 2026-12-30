<?php
declare(strict_types=1);

namespace BlogSite;

use DateTimeImmutable;
use DateTimeZone;
use BlogSite\I18n;

final class View
{
    /** Eigene BDS-Icons (24×24, Strich). Selbst gezeichnet, siehe docs/ASSET-INVENTAR.md. */
    private const ICONS = [
        'home' => '<path d="M4 11.5 12 5l8 6.5"/><path d="M6.5 10.5V19h11v-8.5"/><path d="M10.5 19v-4.5h3V19"/>',
        'search' => '<circle cx="11" cy="11" r="6"/><path d="m15.5 15.5 4 4"/>',
        'book' => '<path d="M5 5.5h6a1 1 0 0 1 1 1V19a2 2 0 0 0-2-1.5H5z"/><path d="M19 5.5h-6a1 1 0 0 0-1 1V19a2 2 0 0 1 2-1.5h5z"/>',
        'radar' => '<circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="3.5"/><path d="M12 12 18 6"/>',
        'back' => '<path d="m14.5 6-6 6 6 6"/>',
        'heart' => '<path d="M12 19.5S5 15.2 5 9.9A3.9 3.9 0 0 1 12 8a3.9 3.9 0 0 1 7 1.9c0 5.3-7 9.6-7 9.6z"/>',
        'share' => '<path d="M12 15V4"/><path d="m8 8 4-4 4 4"/><path d="M6 12v6.5a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1V12"/>',
        'close' => '<path d="m6.5 6.5 11 11M17.5 6.5l-11 11"/>',
        'sidebar' => '<rect x="4" y="5.5" width="16" height="13" rx="3"/><path d="M9.5 5.5v13"/>',
        'list' => '<path d="M8 7h11M8 12h11M8 17h11"/><path d="M4.5 7h.01M4.5 12h.01M4.5 17h.01"/>',
        'theme' => '<circle cx="12" cy="12" r="7"/><path d="M12 5v14"/><path d="M12 5a7 7 0 0 1 0 14" fill="currentColor"/>',
        'mail' => '<path d="M4 6.5h16v11H4z"/><path d="m4.5 7 7.5 6 7.5-6"/>',
        'star' => '<path d="m12 4.5 2.3 4.9 5.2.6-3.9 3.6 1.1 5.2L12 16l-4.7 2.8 1.1-5.2-3.9-3.6 5.2-.6z"/>',
        'refresh' => '<path d="M19 12a7 7 0 1 1-2.1-5"/><path d="M19 5v4.5h-4.5"/>',
        'arrow' => '<path d="M5 12h13m-5-5 5 5-5 5"/>',
    ];

    public static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Übersetzter, escapter UI-Text. */
    public static function t(string $key, array $vars = []): string
    {
        return self::e(I18n::t($key, $vars));
    }

    public static function icon(string $name): string
    {
        return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . (self::ICONS[$name] ?? '') . '</svg>';
    }

    public static function date(?string $utc): string
    {
        if (!$utc) {
            return '';
        }
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone((string) \BlogSite\Env::get('APP_TIMEZONE', 'Europe/Berlin')))->format(I18n::lang() === 'en' ? 'Y-m-d' : 'd.m.Y');
    }

    /** UTC-Zeitstempel (String oder DateTimeInterface) in der Anzeige-Zeitzone mit Uhrzeit. */
    public static function dateTime(\DateTimeInterface|string|null $utc): string
    {
        if (!$utc) {
            return '–';
        }
        $d = $utc instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($utc) : new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        return $d->setTimezone(new DateTimeZone((string) \BlogSite\Env::get('APP_TIMEZONE', 'Europe/Berlin')))->format('d.m.Y H:i');
    }

    public static function kindLabel(string $kind): string
    {
        return I18n::t(['research' => 'kind.research', 'outside' => 'kind.outside'][$kind] ?? 'kind.blog');
    }

    /**
     * UI-005: Genau eine H1 je Seite. Eine führende H1 im Artikeltext, die dem Titel entspricht, entfällt beim Rendern (der gespeicherte Text bleibt unverändert);
     * jede andere H1 im Text wird als H2 ausgegeben.
     */
    public static function proseHtml(string $html, string $title): string
    {
        $norm = static fn(string $t): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
        if (preg_match('#^\s*<h1\b[^>]*>(.*?)</h1>\s*#isu', $html, $m) === 1 && $norm($m[1]) === $norm($title)) {
            $html = substr($html, strlen($m[0]));
        }
        return (string) preg_replace(['#<h1(\b[^>]*)>#i', '#</h1>#i'], ['<h2$1>', '</h2>'], $html);
    }

    /** articles.kind → URL-Abschnitt (blog | recherche | outside). */
    public static function section(string $kind): string
    {
        return ['research' => 'recherche', 'outside' => 'outside'][$kind] ?? 'blog';
    }

    /** Aktiver Bereich der Administration; gesetzt von templates/_admin-nav.php, gelesen vom Layout (Sidebar-Shell, ADR-UX-001). */
    public static ?string $shell = null;

    /** Vollbild-Monitormodus ohne Sidebar (ADR-UX-006); gesetzt von templates/monitoring.php. */
    public static bool $bare = false;

    /** Zusätzliche Sidebar-Einträge je Gruppe (für später ergänzte Bereiche). @var array<string,list<array{0:string,1:string,2:string,3:string,4:string}>> */
    public static array $extraNav = [];

    /** @param array<string,mixed> $vars */
    public static function render(string $template, array $vars = []): string
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/templates/' . $template . '.php';
        return (string) ob_get_clean();
    }
}
