<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use PDO;

/**
 * Archiv (ADR-UX-010): Beim Archivieren wird der schwere Inhalt (Versionstexte, Medien, Entwurfsdaten) als gzip-JSON-Paket
 * in archive_items abgelegt und in den Originaltabellen geleert; Zurückholen stellt ihn wieder her. Kein eigenes Krypto:
 * verschlüsselte Entwürfe bleiben age-Chiffrat (nur komprimiert). Methoden öffnen keine Transaktion – das tut der Aufrufer.
 */
final class Archive
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function archiveArticle(int $articleId, string $actorOid): void
    {
        $a = $this->pdo->prepare('SELECT id, title FROM articles WHERE id = ?');
        $a->execute([$articleId]);
        $art = $a->fetch();
        if (!$art) {
            return;
        }
        $vers = $this->pdo->prepare('SELECT id, body_md FROM article_versions WHERE article_id = ?');
        $vers->execute([$articleId]);
        $versions = [];
        foreach ($vers->fetchAll() as $v) {
            $versions[(string) $v['id']] = (string) $v['body_md'];
        }
        $med = $this->pdo->prepare('SELECT id, data FROM media WHERE article_id = ?');
        $med->execute([$articleId]);
        $media = [];
        foreach ($med->fetchAll() as $m) {
            $media[(string) $m['id']] = base64_encode((string) $m['data']);
        }
        $this->store('article', (string) $articleId, (string) $art['title'], $actorOid, ['versions' => $versions, 'media' => $media]);
        $this->pdo->prepare("UPDATE article_versions SET body_md = '' WHERE article_id = ?")->execute([$articleId]);
        $this->pdo->prepare("UPDATE media SET data = '' WHERE article_id = ?")->execute([$articleId]);
    }

    /** Legt Entwurfsdaten ins Archiv; der Aufrufer leert danach body_plain/ciphertext. */
    public function archiveDraft(string $draftId, string $actorOid, ?string $plain, string $cipher): void
    {
        $this->store('draft', $draftId, '', $actorOid, ['plain' => $plain, 'cipher' => base64_encode($cipher)]);
    }

    public function restoreArticle(int $articleId): void
    {
        $data = $this->load('article', (string) $articleId);
        if ($data === null) {
            return; // Altbestand ohne Paket: nichts wiederherzustellen
        }
        $uv = $this->pdo->prepare('UPDATE article_versions SET body_md = ? WHERE id = ? AND article_id = ?');
        foreach ($data['versions'] as $id => $body) {
            $uv->execute([$body, (int) $id, $articleId]);
        }
        $um = $this->pdo->prepare('UPDATE media SET data = ? WHERE id = ? AND article_id = ?');
        foreach ($data['media'] as $id => $b64) {
            $um->execute([base64_decode((string) $b64, true) ?: '', (int) $id, $articleId]);
        }
        $this->pdo->prepare("DELETE FROM archive_items WHERE kind = 'article' AND ref = ?")->execute([(string) $articleId]);
    }

    /** Versionstext eines archivierten Artikels (für die Versionsansicht). */
    public function versionBody(int $articleId, int $versionRowId): ?string
    {
        $data = $this->load('article', (string) $articleId);
        return $data['versions'][(string) $versionRowId] ?? null;
    }

    /** @return list<array<string,mixed>> */
    public function list(): array
    {
        return $this->pdo->query('SELECT id, kind, ref, title, archived_by, archived_at, raw_bytes, gz_bytes FROM archive_items ORDER BY archived_at DESC LIMIT 500')->fetchAll();
    }

    /** @return array{0:string,1:string}|null [Dateiname, gzip-Bytes] */
    public function download(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT kind, ref, payload FROM archive_items WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch();
        return $r ? ['archiv-' . $r['kind'] . '-' . $r['ref'] . '.json.gz', (string) $r['payload']] : null;
    }

    /** @param array<string,mixed> $data */
    private function store(string $kind, string $ref, string $title, string $actorOid, array $data): void
    {
        $raw = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $gz = (string) gzencode($raw, 9);
        $this->pdo->prepare('REPLACE INTO archive_items (kind, ref, title, archived_by, archived_at, raw_bytes, gz_bytes, sha256, payload) VALUES (?,?,?,?,UTC_TIMESTAMP(),?,?,?,?)')
            ->execute([$kind, $ref, mb_substr($title, 0, 300), $actorOid, strlen($raw), strlen($gz), hash('sha256', $raw), $gz]);
    }

    /** @return array<string,mixed>|null */
    private function load(string $kind, string $ref): ?array
    {
        $s = $this->pdo->prepare('SELECT payload, sha256 FROM archive_items WHERE kind = ? AND ref = ?');
        $s->execute([$kind, $ref]);
        $r = $s->fetch();
        if (!$r) {
            return null;
        }
        $raw = gzdecode((string) $r['payload']);
        if ($raw === false || !hash_equals((string) $r['sha256'], hash('sha256', $raw))) {
            throw new DraftRejected('Das Archivpaket ist beschädigt (Prüfsumme).');
        }
        $d = json_decode($raw, true);
        return is_array($d) ? $d : null;
    }
}
