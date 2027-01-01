<?php
declare(strict_types=1);

namespace BlogSite;

use PDO;

/** Öffentlicher Lesezugriff: ausschließlich Artikel mit Status "published" (ADR-009, SEC-06). */
final class ArticleRepository
{
    public const SECTIONS = ['blog' => 'blog', 'recherche' => 'research', 'outside' => 'outside'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Gemeinsamer Artikelabruf auf derselben Datenbankverbindung (ADR-PUBLIC-013). */
    public function content(string $secret): \BlogSite\Content\ArticleContentService
    {
        return new \BlogSite\Content\ArticleContentService($this->pdo, $secret);
    }

    /**
     * @param array{q?:string,thema?:string,kind?:string,lang?:string} $f kind: blog|research|'' 
     * @return list<array<string,mixed>>
     */
    public function search(array $f, int $limit = 100): array
    {
        $where = ["a.status = 'published'"];
        $args = [];
        if (($f['lang'] ?? '') !== '') {
            [$vis, $visArgs] = self::visible($f['lang'], 'a');
            $where[] = $vis;
            $args = [...$args, ...$visArgs];
        }
        if (($f['kind'] ?? '') !== '') {
            $where[] = 'a.kind = ?';
            $args[] = $f['kind'];
        } elseif (empty($f['all'])) {
            $where[] = "a.kind <> 'outside'"; // Hauptsuche und Listen zeigen nur technische Inhalte; Outside nur im eigenen Kontext (ADR-PUBLIC-001)
        }
        if (($f['thema'] ?? '') !== '') {
            $where[] = 'EXISTS (SELECT 1 FROM article_topics atp JOIN topics t ON t.id = atp.topic_id WHERE atp.article_id = a.id AND t.name = ?)';
            $args[] = $f['thema'];
        }
        foreach (self::terms($f['q'] ?? '') as $term) {
            if (mb_strlen($term) >= 3) {
                $where[] = '(MATCH(a.title, a.summary, a.body_text) AGAINST (? IN BOOLEAN MODE) OR a.title LIKE ? OR a.category LIKE ?)';
                $args[] = '+' . $term . '*';
            } else {
                $where[] = '(a.title LIKE ? OR a.summary LIKE ? OR a.category LIKE ?)';
                $args[] = $like = self::like($term);
                $args[] = $like;
                $args[] = $like;
                continue;
            }
            $args[] = self::like($term);
            $args[] = self::like($term);
        }
        $sql = 'SELECT a.id, a.slug, a.lang, a.kind, a.title, a.summary, a.category, a.ai_assisted, a.checked_at, a.published_at, a.is_test_data
                FROM articles a WHERE ' . implode(' AND ', $where) . '
                ORDER BY a.published_at DESC, a.id DESC LIMIT ' . (int) $limit;
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function find(string $kind, string $slug, string $lang = ''): ?array
    {
        $st = $this->pdo->prepare("SELECT * FROM articles WHERE status = 'published' AND kind = ? AND slug = ? ORDER BY (lang = ?) DESC, id LIMIT 1");
        $st->execute([$kind, $slug, $lang]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        $row['topics'] = $this->topicsOf((int) $row['id']);
        $src = $this->pdo->prepare('SELECT title, url FROM article_sources WHERE article_id = ? ORDER BY position');
        $src->execute([$row['id']]);
        $row['sources'] = $src->fetchAll();
        $row['alternates'] = $this->alternates($row);
        return $row;
    }

    /** @return list<array{name:string,n:int}> */
    /** Kategorien veröffentlichter Artikel mit Anzahl. @return list<array{category:string,n:int|string}> */
    public function categories(string $lang = ''): array
    {
        $vis = '1=1';
        $args = [];
        if ($lang !== '') {
            [$vis, $args] = self::visible($lang, 'a');
        }
        $st = $this->pdo->prepare("SELECT a.category AS category, COUNT(*) AS n FROM articles a
            WHERE a.status = 'published' AND a.category <> '' AND " . $vis . "
            GROUP BY a.category ORDER BY a.category");
        $st->execute($args);
        return $st->fetchAll();
    }

    public function topics(string $lang = '', string $kind = ''): array
    {
        $vis = '1=1';
        $args = [];
        if ($lang !== '') {
            [$vis, $args] = self::visible($lang, 'a');
        }
        $args[] = $kind === 'outside' ? 1 : 0;
        $st = $this->pdo->prepare("SELECT t.name, COUNT(*) AS n FROM topics t
            JOIN article_topics atp ON atp.topic_id = t.id JOIN articles a ON a.id = atp.article_id AND a.status = 'published' AND " . $vis . " AND ((a.kind = 'outside') = (? = 1))
            GROUP BY t.id ORDER BY t.name");
        $st->execute($args);
        return $st->fetchAll();
    }

    /**
     * Sichtbarkeit je Sprache: Fassungen in der Sprache selbst; Fassungen anderer Sprachen nur, wenn es keine
     * Übersetzung in dieser Sprache gibt (Rückfall, ADR-I18N-001).
     * @return array{0:string,1:list<string>}
     */
    public static function visible(string $lang, string $alias): array
    {
        return ["($alias.lang = ? OR NOT EXISTS (SELECT 1 FROM articles lb WHERE lb.status = 'published' AND lb.lang = ? AND lb.translation_group IS NOT NULL AND lb.translation_group = $alias.translation_group))", [$lang, $lang]];
    }

    /** Andere veröffentlichte Sprachfassungen desselben Artikels (für hreflang und Umschalter). @param array<string,mixed> $row @return list<array{lang:string,kind:string,slug:string}> */
    private function alternates(array $row): array
    {
        if (empty($row['translation_group'])) {
            return [];
        }
        $st = $this->pdo->prepare("SELECT lang, kind, slug FROM articles WHERE status = 'published' AND translation_group = ? AND id <> ? ORDER BY lang");
        $st->execute([$row['translation_group'], $row['id']]);
        return $st->fetchAll();
    }

    /** @return list<string> */
    private function topicsOf(int $id): array
    {
        $st = $this->pdo->prepare('SELECT t.name FROM topics t JOIN article_topics atp ON atp.topic_id = t.id WHERE atp.article_id = ? ORDER BY t.name');
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> */
    public static function terms(string $q): array
    {
        $q = mb_substr($q, 0, 120);
        $clean = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $q));
        return $clean === '' ? [] : array_slice(explode(' ', mb_strtolower($clean)), 0, 6);
    }

    private static function like(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }
}
