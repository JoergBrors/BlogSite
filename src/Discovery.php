<?php

declare(strict_types=1);

namespace BlogSite;

use PDO;

/**
 * Öffentliche Auffindbarkeit (ADR-PUBLIC-002): robots.txt, Sitemap, Feeds und Seiten-Metadaten aus EINER Projektion der veröffentlichten Artikel
 * (status='published', is_test_data=0). Adressen stammen aus der validierten APP_URL, nie aus dem Host-Header. Keine privaten Daten, keine Entwürfe.
 */
final class Discovery
{
    public const FEED_LIMIT = 50;
    public const SITEMAP_LIMIT = 5000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Validierte Basis-Adresse ohne Schrägstrich am Ende; leer, wenn APP_URL fehlt oder ungültig ist. */
    public static function base(): string
    {
        $b = rtrim((string) Env::get('APP_URL', ''), '/');
        return preg_match('#^https?://[A-Za-z0-9.-]+(:\d{1,5})?$#', $b) === 1 ? $b : '';
    }

    public static function abs(string $path): string
    {
        return self::base() . $path;
    }

    /** Öffentliche Adresse einer Sprachfassung (Sprachparameter nur, wenn es Übersetzungen gibt). */
    public static function articleUrl(string $kind, string $slug, string $lang = '', bool $translated = false): string
    {
        return self::abs('/' . View::section($kind) . '/' . $slug . ($translated && $lang !== '' ? '?lang=' . $lang : ''));
    }

    /** @return list<array<string,mixed>> */
    public function published(string $kind = '', int $limit = self::FEED_LIMIT, bool $withBody = false): array
    {
        $cols = 'a.id, a.slug, a.lang, a.kind, a.title, a.summary, a.category, a.published_at, a.updated_at, a.translation_group, a.ai_assisted' . ($withBody ? ', a.body_html' : '');
        $st = $this->pdo->prepare("SELECT $cols FROM articles a WHERE a.status = 'published' AND a.is_test_data = 0 AND (? = '' OR a.kind = ?) ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(1, min($limit, self::SITEMAP_LIMIT)));
        $st->execute([$kind, $kind]);
        return $st->fetchAll();
    }

    /** @param list<array<string,mixed>> $rows @return array<string,list<string>> translation_group → Sprachen */
    private function groups(array $rows): array
    {
        $g = [];
        foreach ($rows as $r) {
            if (!empty($r['translation_group'])) {
                $g[(string) $r['translation_group']][] = (string) $r['lang'];
            }
        }
        return $g;
    }

    private static function iso(?string $utc): string
    {
        return $utc ? (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z') : '';
    }

    private static function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function robots(): string
    {
        $base = self::base();
        if ((string) Env::get('SEO_NOINDEX', '') === '1') { // Staging: nichts indexieren (robots ist keine Zugriffskontrolle)
            return "User-agent: *\nDisallow: /\n";
        }
        $out = "User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /workspace\nDisallow: /api/\nDisallow: /mcp\nDisallow: /oauth\nDisallow: /auth\nDisallow: /setup\nDisallow: /suche\n";
        return $out . ($base !== '' ? "\nSitemap: $base/sitemap.xml\n" : '');
    }

    public function sitemap(): string
    {
        $rows = $this->published('', self::SITEMAP_LIMIT);
        $groups = $this->groups($rows);
        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
        foreach (['/', '/blog', '/recherche', '/outside'] as $p) {
            $x .= '<url><loc>' . self::x(self::abs($p)) . "</loc></url>\n";
        }
        $byGroup = [];
        foreach ($rows as $r) {
            if (!empty($r['translation_group'])) {
                $byGroup[(string) $r['translation_group']][] = $r;
            }
        }
        foreach ($rows as $r) {
            $tr = !empty($r['translation_group']) && count($groups[(string) $r['translation_group']] ?? []) > 1;
            $x .= '<url><loc>' . self::x(self::articleUrl((string) $r['kind'], (string) $r['slug'], (string) $r['lang'], $tr)) . '</loc>';
            $mod = self::iso((string) ($r['updated_at'] ?: $r['published_at']));
            $x .= $mod !== '' ? "<lastmod>$mod</lastmod>" : '';
            if ($tr) {
                foreach ($byGroup[(string) $r['translation_group']] as $o) {
                    $x .= '<xhtml:link rel="alternate" hreflang="' . self::x((string) $o['lang']) . '" href="' . self::x(self::articleUrl((string) $o['kind'], (string) $o['slug'], (string) $o['lang'], true)) . '"/>';
                }
            }
            $x .= "</url>\n";
        }
        return $x . "</urlset>\n";
    }

    /** Atom (Standard) oder RSS 2.0; $area: '' = alle, sonst articles.kind. */
    public function feed(string $kind, string $format, string $selfPath, string $title): string
    {
        $rows = $this->published($kind, self::FEED_LIMIT, true);
        $groups = $this->groups($rows);
        $base = self::base();
        $host = (string) parse_url($base, PHP_URL_HOST);
        $updated = self::iso($rows ? (string) max(array_map(static fn($r) => (string) ($r['updated_at'] ?: $r['published_at']), $rows)) : gmdate('Y-m-d H:i:s'));
        $link = static fn(array $r, array $g) => self::articleUrl((string) $r['kind'], (string) $r['slug'], (string) $r['lang'], !empty($r['translation_group']) && count($g[(string) $r['translation_group']] ?? []) > 1);
        if ($format === 'rss') {
            $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel><title>' . self::x($title) . '</title><link>' . self::x(self::abs('/')) . '</link><description>' . self::x(I18n::t('site.desc')) . '</description><atom:link href="' . self::x(self::abs($selfPath)) . '" rel="self" type="application/rss+xml"/>';
            foreach ($rows as $r) {
                $u = $link($r, $groups);
                $x .= '<item><title>' . self::x((string) $r['title']) . '</title><link>' . self::x($u) . '</link><guid isPermaLink="false">' . self::x('tag:' . $host . ',article:' . $r['id']) . '</guid><pubDate>' . gmdate('r', (int) strtotime((string) $r['published_at'] . ' UTC')) . '</pubDate><description>' . self::x((string) $r['summary']) . '</description></item>';
            }
            return $x . "</channel></rss>\n";
        }
        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<feed xmlns="http://www.w3.org/2005/Atom"><title>' . self::x($title) . '</title><id>' . self::x('tag:' . $host . ',feed:' . ($kind ?: 'all')) . '</id><updated>' . $updated . '</updated><link rel="self" type="application/atom+xml" href="' . self::x(self::abs($selfPath)) . '"/><link rel="alternate" type="text/html" href="' . self::x(self::abs('/')) . '"/>';
        foreach ($rows as $r) {
            $x .= '<entry><title>' . self::x((string) $r['title']) . '</title><id>' . self::x('tag:' . $host . ',article:' . $r['id']) . '</id><link rel="alternate" type="text/html" href="' . self::x($link($r, $groups)) . '"/><published>' . self::iso((string) $r['published_at']) . '</published><updated>' . self::iso((string) ($r['updated_at'] ?: $r['published_at'])) . '</updated><category term="' . self::x(View::section((string) $r['kind'])) . '"/><summary>' . self::x((string) $r['summary']) . '</summary><content type="html">' . self::x((string) $r['body_html']) . '</content></entry>';
        }
        return $x . "</feed>\n";
    }

    /** Erstes eigenes Bild des Artikels (Medien-Adresse /media/<sha>.<ext>) als absolute URL, sonst das Standardbild (Open Graph, JSON-LD). */
    public static function articleImage(string $bodyHtml): string
    {
        if (preg_match('#<img\b[^>]*\bsrc="(/media/[0-9a-f]{64}\.(?:jpg|png|webp))"#i', $bodyHtml, $m) === 1) {
            return self::abs($m[1]);
        }
        return self::abs('/assets/img/og-default.png');
    }

    /**
     * Autor als Person (Anzeigename SITE_AUTHOR, sonst Seitentitel) mit den eigenen Profilen (AUTHOR_SAMEAS, nur https). Keine Kontaktdaten, keine IDs.
     * @return array<string,mixed>
     */
    public static function author(): array
    {
        $name = trim((string) (Env::get('SITE_AUTHOR', '') ?: Env::get('SITE_TITLE', '') ?: 'BlogSite'));
        $same = array_values(array_filter(array_map('trim', explode(',', (string) Env::get('AUTHOR_SAMEAS', ''))), static fn($u) => preg_match('#^https://[^\s,"<>]{4,190}$#', $u) === 1));
        return array_filter(['@type' => 'Person', 'name' => $name, 'url' => self::abs('/'), 'sameAs' => $same]);
    }

    /**
     * Metadaten für den <head>: Canonical (ohne Such-/Sitzungsparameter), Beschreibung, Open Graph/Twitter, JSON-LD.
     * @param array<string,mixed>|null $article @param list<array{lang:string,kind:string,slug:string}> $alternates
     * @return array{canonical:string,description:string,og:array<string,string>,ld:list<string>,noindex:bool}
     */
    public static function meta(string $path, ?array $article, string $section, array $alternates, bool $searchLike, string $title): array
    {
        $desc = I18n::t('site.desc');
        $ld = [];
        $og = ['og:site_name' => 'BlogSite', 'og:locale' => ($article !== null && in_array((string) ($article['lang'] ?? ''), ['de', 'en'], true) ? $article['lang'] : I18n::lang()) === 'en' ? 'en_US' : 'de_DE'];
        $author = self::author();
        if ($article !== null) {
            $tr = $alternates !== [];
            $canonical = self::articleUrl((string) $article['kind'], (string) $article['slug'], (string) ($article['lang'] ?? ''), $tr);
            $d = trim((string) ($article['summary'] ?? '')) !== '' ? (string) $article['summary'] : mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($article['body_text'] ?? ''))), 0, 160);
            $desc = $d !== '' ? $d : $desc;
            $img = self::articleImage((string) ($article['body_html'] ?? ''));
            $og += ['og:type' => 'article', 'og:title' => (string) $article['title'], 'og:description' => $desc, 'og:url' => $canonical, 'og:image' => $img];
            $ld[] = (string) json_encode(array_filter([
                '@context' => 'https://schema.org', '@type' => 'BlogPosting', 'headline' => (string) $article['title'], 'description' => $desc, 'url' => $canonical,
                'mainEntityOfPage' => $canonical, 'inLanguage' => (string) ($article['lang'] ?? 'de'),
                'datePublished' => self::iso((string) ($article['published_at'] ?? '')), 'dateModified' => self::iso((string) ($article['updated_at'] ?? $article['published_at'] ?? '')),
                'keywords' => $article['topics'] ? implode(', ', array_map('strval', (array) $article['topics'])) : '',
                'publisher' => ['@type' => 'Organization', 'name' => 'BlogSite'], 'author' => $author, 'image' => [$img],
            ]), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $ld[] = (string) json_encode(['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'BlogSite', 'item' => self::abs('/')],
                ['@type' => 'ListItem', 'position' => 2, 'name' => View::kindLabel((string) $article['kind']), 'item' => self::abs('/' . $section)],
                ['@type' => 'ListItem', 'position' => 3, 'name' => (string) $article['title'], 'item' => $canonical],
            ]], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } else {
            $canonical = self::abs($path === '' ? '/' : $path);
            $og += ['og:type' => 'website', 'og:title' => $title, 'og:description' => $desc, 'og:url' => $canonical, 'og:image' => self::abs('/assets/img/og-default.png')];
            if ($path === '/' || $path === '') {
                $ld[] = (string) json_encode(['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => 'BlogSite', 'url' => self::abs('/'), 'description' => $desc, 'inLanguage' => I18n::lang(), 'publisher' => $author], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
        return ['canonical' => self::base() === '' ? '' : $canonical, 'description' => $desc, 'og' => $og, 'twitter_card' => 'summary_large_image', 'ld' => self::base() === '' ? [] : $ld, 'noindex' => $searchLike];
    }
}
