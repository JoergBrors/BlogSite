<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use PDO;

/** Versionsverlauf veröffentlichter Artikel: Liste, einzelne Fassung, Vergleich (ADR-UX-009). */
final class Versions
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string,mixed>|null */
    public function article(int $articleId): ?array
    {
        $s = $this->pdo->prepare('SELECT id, slug, lang, kind, title, status FROM articles WHERE id = ?');
        $s->execute([$articleId]);
        return $s->fetch() ?: null;
    }

    /** @return list<array<string,mixed>> neueste zuerst */
    public function list(int $articleId): array
    {
        $s = $this->pdo->prepare('SELECT version_no, manifest_hash, approved_by, published_by, published_at, is_current, restored_from, LENGTH(body_md) AS size FROM article_versions WHERE article_id = ? ORDER BY version_no DESC');
        $s->execute([$articleId]);
        return $s->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function get(int $articleId, int $no): ?array
    {
        $s = $this->pdo->prepare('SELECT version_no, manifest_hash, body_md, approved_by, published_by, published_at, is_current, restored_from FROM article_versions WHERE article_id = ? AND version_no = ?');
        $s->execute([$articleId, $no]);
        $v = $s->fetch() ?: null;
        if ($v && (string) $v['body_md'] === '') { // archivierter Artikel: Text liegt im gzip-Archivpaket
            $r = $this->pdo->prepare('SELECT id FROM article_versions WHERE article_id = ? AND version_no = ?');
            $r->execute([$articleId, $no]);
            $v['body_md'] = (new Archive($this->pdo))->versionBody($articleId, (int) $r->fetchColumn()) ?? '';
        }
        return $v;
    }

    /** Beschriftung: „v3“ oder „v3 · Wiederherstellung von v1“. @param array<string,mixed> $v */
    public static function label(array $v): string
    {
        return 'v' . (int) $v['version_no'] . ($v['restored_from'] !== null && $v['restored_from'] !== '' ? ' · Wiederherstellung von v' . (int) $v['restored_from'] : '');
    }

    /** @return list<array{op:string,text:string,a:?int,b:?int}> */
    public function diff(int $articleId, int $from, int $to, bool $full = false): array
    {
        $a = $this->get($articleId, $from);
        $b = $this->get($articleId, $to);
        if (!$a || !$b) {
            return [];
        }
        $rows = LineDiff::diff(explode("\n", rtrim((string) $a['body_md'], "\n")), explode("\n", rtrim((string) $b['body_md'], "\n")));
        return $full ? $rows : LineDiff::withContext($rows);
    }
}
