<?php
declare(strict_types=1);

namespace BlogSite;

use PDO;

/** Öffentlicher Lesezugriff: ausschließlich Artikel mit Status "published" (ADR-009, SEC-06). */
final class ArticleRepository
{
    public const SECTIONS = ['blog' => 'blog', 'recherche' => 'research'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array{q?:string,thema?:string,kind?:string} $f kind: blog|research|'' 
     * @return list<array<string,mixed>>
     */
    public function search(array $f, int $limit = 100): array
    {
        $where = ["a.status = 'published'"];
        $args = [];
        if (($f['kind'] ?? '') !== '') {
            $where[] = 'a.kind = ?';
            $args[] = $f['kind'];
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
        $sql = 'SELECT a.id, a.slug, a.kind, a.title, a.summary, a.category, a.ai_assisted, a.checked_at, a.published_at, a.is_test_data
                FROM articles a WHERE ' . implode(' AND ', $where) . '
                ORDER BY a.published_at DESC, a.id DESC LIMIT ' . (int) $limit;
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function find(string $kind, string $slug): ?array
    {
        $st = $this->pdo->prepare("SELECT * FROM articles WHERE status = 'published' AND kind = ? AND slug = ?");
        $st->execute([$kind, $slug]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        $row['topics'] = $this->topicsOf((int) $row['id']);
        $src = $this->pdo->prepare('SELECT title, url FROM article_sources WHERE article_id = ? ORDER BY position');
        $src->execute([$row['id']]);
        $row['sources'] = $src->fetchAll();
        return $row;
    }

    /** @return list<array{name:string,n:int}> */
    public function topics(): array
    {
        return $this->pdo->query("SELECT t.name, COUNT(*) AS n FROM topics t
            JOIN article_topics atp ON atp.topic_id = t.id JOIN articles a ON a.id = atp.article_id AND a.status = 'published'
            GROUP BY t.id ORDER BY t.name")->fetchAll();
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
