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
    public const BODY_MAX_FULL = 200000;

    private ?\BlogSite\Content\ArticleContentService $content = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function iso(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? (new \DateTimeImmutable($v, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z') : null;
    }

    /** Gemeinsamer Artikelabruf (ADR-PUBLIC-013): dieselbe Implementierung für REST, Public MCP und geschützten MCP. */
    public function content(): \BlogSite\Content\ArticleContentService
    {
        return $this->content ??= new \BlogSite\Content\ArticleContentService($this->pdo, (string) Env::get('APP_SECRET', ''));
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
            'published_at' => self::iso($r['published_at'] ?? null),
            'updated_at' => self::iso($r['updated_at'] ?? null),
            'ai_assisted' => (bool) ($r['ai_assisted'] ?? false),
            'url' => Discovery::abs('/' . View::section((string) $r['kind']) . '/' . $slug),
        ];
    }

    /** Erlaubte Eingabe für updated_since/Cursor: ISO-8601 (UTC) oder JJJJ-MM-TT; sonst leer. */
    public static function parseSince(string $v): string
    {
        $v = trim($v);
        if ($v === '' || preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?(Z|\.\d+Z)?)?$/', $v) !== 1) {
            return '';
        }
        try {
            return (new \DateTimeImmutable(rtrim($v, 'Z'), new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return '';
        }
    }

    /**
     * @param string $updatedSince nur Artikel, die seit diesem Zeitpunkt geändert wurden (stabil nach updated_at, id aufsteigend)
     * @param string $cursor       Fortsetzung aus next_cursor („<updated_at>|<id>“, base64url)
     * @return array{total:int,items:list<array<string,mixed>>,next_cursor?:?string,withdrawn?:list<array<string,mixed>>}
     */
    public function posts(string $area, string $lang, string $q, int $limit, int $offset, string $updatedSince = '', string $cursor = ''): array
    {
        $kind = App::AREAS[$area] ?? '';
        $lang = in_array($lang, ['de', 'en'], true) ? $lang : '';
        $q = mb_substr(trim($q), 0, 100);
        $like = $q === '' ? '' : '%' . addcslashes($q, '%_\\') . '%';
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $offset = max(0, min($offset, 10000));
        $since = self::parseSince($updatedSince);
        $cur = null;
        if ($cursor !== '') {
            $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
            if (is_string($raw) && preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d{1,10})$/', $raw, $m) === 1) {
                $cur = [$m[1], (int) $m[2]];
            }
        }
        $inc = $since !== '' || $cur !== null; // inkrementeller Abruf: aufsteigend nach Änderung, Cursor statt Offset
        $cond = "a.status = 'published' AND a.is_test_data = 0 AND (? = '' OR a.kind = ?) AND (? = '' OR a.lang = ?) AND (? = '' OR a.title LIKE ? OR a.summary LIKE ?)";
        $args = [$kind, $kind, $lang, $lang, $like, $like, $like];
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM articles a WHERE $cond" . ($since !== '' ? ' AND a.updated_at >= ?' : ''));
        $c->execute($since !== '' ? [...$args, $since] : $args);
        $total = (int) $c->fetchColumn();
        $extra = '';
        $xargs = [];
        if ($since !== '') {
            $extra .= ' AND a.updated_at >= ?';
            $xargs[] = $since;
        }
        if ($cur !== null) {
            $extra .= ' AND (a.updated_at > ? OR (a.updated_at = ? AND a.id > ?))';
            array_push($xargs, $cur[0], $cur[0], $cur[1]);
        }
        $sel = 'SELECT a.id, a.slug, a.lang, a.kind, a.title, a.summary, a.category, a.published_at, a.updated_at, a.ai_assisted FROM articles a WHERE ';
        $condAll = $cond . $extra;
        $st = $inc
            ? $this->pdo->prepare($sel . "$condAll ORDER BY a.updated_at ASC, a.id ASC LIMIT " . ($limit + 1))
            : $this->pdo->prepare($sel . "$condAll ORDER BY a.published_at DESC, a.id DESC LIMIT " . $limit . ' OFFSET ' . $offset);
        $st->execute([...$args, ...$xargs]);
        $rows = $st->fetchAll();
        $out = ['total' => $total];
        if ($inc) {
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            $last = $rows ? end($rows) : null;
            $out['next_cursor'] = $more && $last ? rtrim(strtr(base64_encode((string) $last['updated_at'] . '|' . (int) $last['id']), '+/', '-_'), '=') : null;
            $out['withdrawn'] = $since === '' ? [] : $this->withdrawn($since, $kind, $lang);
        }
        $out['items'] = array_map(fn($r) => $this->item($r), $rows);
        return $out;
    }

    /** Seit $since zurückgenommene (archivierte) Artikel: nur Adresse und Zeitpunkt, damit Clients Kopien entfernen können. @return list<array<string,mixed>> */
    private function withdrawn(string $since, string $kind, string $lang): array
    {
        $st = $this->pdo->prepare("SELECT slug, lang, kind, updated_at FROM articles WHERE status = 'archived' AND is_test_data = 0 AND published_at IS NOT NULL AND updated_at >= ? AND (? = '' OR kind = ?) AND (? = '' OR lang = ?) ORDER BY updated_at, id LIMIT 100");
        $st->execute([$since, $kind, $kind, $lang, $lang]);
        return array_map(static fn($r) => ['slug' => (string) $r['slug'], 'area' => (string) (array_search((string) $r['kind'], App::AREAS, true) ?: ''), 'lang' => (string) $r['lang'], 'withdrawn_at' => self::iso($r['updated_at'])], $st->fetchAll());
    }

    /** @return array<string,mixed>|null */
    public function post(string $area, string $slug, string $lang = '', bool $full = false): ?array
    {
        $kind = App::AREAS[$area] ?? '';
        if ($kind === '' || !preg_match('/^[a-z0-9][a-z0-9-]{0,118}$/', $slug)) {
            return null;
        }
        $lang = in_array($lang, ['de', 'en'], true) ? $lang : '';
        $st = $this->pdo->prepare("SELECT a.id, a.slug, a.lang, a.kind, a.title, a.summary, a.category, a.published_at, a.updated_at, a.checked_at, a.ai_assisted, a.body_html, a.body_md FROM articles a
            WHERE a.status = 'published' AND a.is_test_data = 0 AND a.kind = ? AND a.slug = ? AND (? = '' OR a.lang = ?) ORDER BY a.id LIMIT 1");
        $st->execute([$kind, $slug, $lang, $lang]);
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $r['body_html']), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $max = $full ? self::BODY_MAX_FULL : self::BODY_MAX;
        $o = $this->item($r);
        $o['canonical_url'] = $o['url'];
        $o['content_language'] = $o['lang'];
        $o['author'] = (string) (Env::get('SITE_AUTHOR', '') ?: (Env::get('SITE_TITLE', '') ?: 'BlogSite'));
        $o['checked_at'] = self::iso($r['checked_at'] ?? null);
        $v = $this->pdo->prepare('SELECT version_no FROM article_versions WHERE article_id = ? AND is_current = 1 ORDER BY version_no DESC LIMIT 1');
        $v->execute([(int) $r['id']]);
        $vn = $v->fetchColumn();
        $o['version'] = $vn === false ? null : (int) $vn;
        $o['content_hash'] = hash('sha256', (string) $r['body_md']);
        $t = $this->pdo->prepare('SELECT t.name FROM article_topics at JOIN topics t ON t.id = at.topic_id WHERE at.article_id = ? ORDER BY t.name');
        $t->execute([(int) $r['id']]);
        $o['topics'] = array_map('strval', $t->fetchAll(PDO::FETCH_COLUMN));
        $so = $this->pdo->prepare('SELECT title, url FROM article_sources WHERE article_id = ? ORDER BY position');
        $so->execute([(int) $r['id']]);
        $o['sources'] = array_map(static fn($x) => ['title' => (string) $x['title'], 'url' => (string) $x['url']], $so->fetchAll());
        $o['truncated'] = mb_strlen($text) > $max;
        $o['content_truncated'] = $o['truncated'];
        $o['content_url'] = Discovery::abs('/api/public/posts/' . $area . '/' . $slug) . ($lang !== '' ? '?lang=' . $lang : '');
        $o['text'] = mb_substr($text, 0, $max);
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
