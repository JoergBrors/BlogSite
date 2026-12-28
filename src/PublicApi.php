<?php

declare(strict_types=1);

namespace BlogSite;

use PDO;

/**
 * Öffentliche, rein lesende Projektion veröffentlichter Artikel (ADR-PUBLIC-003).
 * Gemeinsame Grundlage für /api/public/posts und /mcp/public: nur status=published, nie Testdaten,
 * nur Allowlist-Felder, begrenzte Mengen. Keine privaten Inhalte, keine Entwürfe.
 */
final class PublicApi
{
    public const MAX_LIMIT = 50;
    public const BODY_MAX = 20000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private function item(array $r): array
    {
        $area = array_search((string) $r['kind'], App::AREAS, true);
        $slug = (string) $r['slug'];
        return [
            'title' => (string) $r['title'],
            'slug' => $slug,
            'area' => $area === false ? '' : (string) $area,
            'lang' => (string) $r['lang'],
            'summary' => (string) ($r['summary'] ?? ''),
            'category' => (string) ($r['category'] ?? ''),
            'published_at' => $r['published_at'] ? (new \DateTimeImmutable((string) $r['published_at'], new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z') : null,
            'ai_assisted' => (bool) ($r['ai_assisted'] ?? false),
            'url' => Discovery::abs('/' . View::section((string) $r['kind']) . '/' . $slug),
        ];
    }

    /** @return array{total:int,items:list<array<string,mixed>>} */
    public function posts(string $area, string $lang, string $q, int $limit, int $offset): array
    {
        $kind = App::AREAS[$area] ?? '';
        $lang = in_array($lang, ['de', 'en'], true) ? $lang : '';
        $q = mb_substr(trim($q), 0, 100);
        $like = $q === '' ? '' : '%' . addcslashes($q, '%_\\') . '%';
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $offset = max(0, min($offset, 10000));
        $cond = "a.status = 'published' AND a.is_test_data = 0 AND (? = '' OR a.kind = ?) AND (? = '' OR a.lang = ?) AND (? = '' OR a.title LIKE ? OR a.summary LIKE ?)";
        $args = [$kind, $kind, $lang, $lang, $like, $like, $like];
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM articles a WHERE $cond");
        $c->execute($args);
        $st = $this->pdo->prepare("SELECT a.slug, a.lang, a.kind, a.title, a.summary, a.category, a.published_at, a.ai_assisted FROM articles a WHERE $cond ORDER BY a.published_at DESC, a.id DESC LIMIT " . (int) $limit . " OFFSET " . (int) $offset);
        $st->execute($args);
        return ['total' => (int) $c->fetchColumn(), 'items' => array_map(fn($r) => $this->item($r), $st->fetchAll())];
    }

    /** @return array<string,mixed>|null */
    public function post(string $area, string $slug, string $lang = ''): ?array
    {
        $kind = App::AREAS[$area] ?? '';
        if ($kind === '' || !preg_match('/^[a-z0-9][a-z0-9-]{0,118}$/', $slug)) {
            return null;
        }
        $lang = in_array($lang, ['de', 'en'], true) ? $lang : '';
        $st = $this->pdo->prepare("SELECT a.slug, a.lang, a.kind, a.title, a.summary, a.category, a.published_at, a.ai_assisted, a.body_html FROM articles a
            WHERE a.status = 'published' AND a.is_test_data = 0 AND a.kind = ? AND a.slug = ? AND (? = '' OR a.lang = ?) ORDER BY a.id LIMIT 1");
        $st->execute([$kind, $slug, $lang, $lang]);
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $r['body_html']), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $o = $this->item($r);
        $o['truncated'] = mb_strlen($text) > self::BODY_MAX;
        $o['text'] = mb_substr($text, 0, self::BODY_MAX);
        return $o;
    }

    /** @return list<array{category:string,n:int}> */
    public function tags(): array
    {
        $st = $this->pdo->query("SELECT a.category AS category, COUNT(*) AS n FROM articles a WHERE a.status = 'published' AND a.is_test_data = 0 AND a.category <> '' GROUP BY a.category ORDER BY a.category LIMIT 200");
        return array_map(static fn($r) => ['category' => (string) $r['category'], 'n' => (int) $r['n']], $st->fetchAll());
    }

    /** @return array<string,mixed> */
    public static function site(): array
    {
        return ['name' => (string) (Env::get('SITE_TITLE', '') ?: 'BlogSite'), 'url' => Discovery::base(), 'areas' => array_keys(App::AREAS), 'languages' => ['de', 'en'],
            'feeds' => [Discovery::abs('/feed.atom'), Discovery::abs('/feed.xml')], 'license_note' => 'Inhalte nur gemäß Quellenangabe und Urheberrecht verwenden.'];
    }
}
