<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

use BlogSite\Editorial\DraftRejected;
use BlogSite\Editorial\MediaValidator;
use PDO;

/**
 * Bilder über MCP (ADR-CONNECT-016). Eingaben sind öffentlich freigegeben; Bilder werden nie automatisch veröffentlicht:
 * Ein Mensch übernimmt sie bei der Freigabe eines Textes. Gültigkeit 14 Tage, je Besitzer höchstens 20 offene Bilder.
 */
final class McpMedia
{
    public const MAX_PENDING = 20;
    public const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function owner(string $oid): string
    {
        return 'mcp:' . substr(hash('sha256', $oid), 0, 12);
    }

    /** @param array<string,mixed> $a @return array<string,mixed> @throws \InvalidArgumentException */
    public function upload(string $oid, array $a): array
    {
        return $this->uploadAs(self::owner($oid), $a);
    }

    /** Upload für einen Redakteur im Browser (Besitzer „user:…“). @param array<string,mixed> $a @return array<string,mixed> */
    public function uploadUser(string $oid, array $a): array
    {
        return $this->uploadAs('user:' . substr(hash('sha256', $oid), 0, 12), $a);
    }

    /** Bilder im Pool für den Editor: eigene Uploads und MCP-Bilder. @return list<array<string,mixed>> */
    public function pool(string $oid): array
    {
        $s = $this->pdo->prepare('SELECT id, sha256, ext, width, height, alt, article_slug AS slug, role, owner FROM mcp_media WHERE (owner = ? OR owner LIKE \'mcp:%\') AND expires_at >= UTC_TIMESTAMP() ORDER BY id DESC LIMIT 60');
        $s->execute(['user:' . substr(hash('sha256', $oid), 0, 12)]);
        return $s->fetchAll();
    }

    /** @param array<string,mixed> $a @return array<string,mixed> */
    private function uploadAs(string $owner, array $a): array
    {
        $this->pdo->prepare('DELETE FROM mcp_media WHERE expires_at < UTC_TIMESTAMP()')->execute();
        $bytes = base64_decode((string) ($a['dataBase64'] ?? ''), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Bilddaten ungültig oder größer als 2 MB (Base64 von JPEG, PNG oder WebP).');
        }
        try {
            $info = MediaValidator::inspect($bytes);
        } catch (DraftRejected $e) {
            throw new \InvalidArgumentException($e->getMessage());
        }
        $f = [];
        foreach (['alt' => [1, 200], 'caption' => [0, 300], 'creator' => [1, 120], 'license' => [1, 120], 'source' => [0, 300]] as $k => [$min, $max]) {
            $v = trim((string) ($a[$k] ?? ''));
            if (mb_strlen($v) < $min || mb_strlen($v) > $max || preg_match('/[\x00-\x1F\x7F]/u', $v)) {
                throw new \InvalidArgumentException(match ($k) { 'alt' => 'Alternativtext (alt) ist Pflicht.', 'creator' => 'Urheber (creator) ist Pflicht.', 'license' => 'Lizenz (license) ist Pflicht.', default => "Angabe {$k} ungültig." });
            }
            $f[$k] = $v;
        }
        $sha = hash('sha256', $bytes);
        $ex = $this->pdo->prepare('SELECT id FROM mcp_media WHERE owner = ? AND sha256 = ?');
        $ex->execute([$owner, $sha]);
        $id = $ex->fetchColumn();
        if ($id === false) {
            $n = $this->pdo->prepare('SELECT COUNT(*) FROM mcp_media WHERE owner = ?');
            $n->execute([$owner]);
            if ((int) $n->fetchColumn() >= self::MAX_PENDING) {
                throw new \InvalidArgumentException('Zu viele offene Bilder (höchstens ' . self::MAX_PENDING . '). Ein Mensch muss sie erst übernehmen; sie verfallen nach 14 Tagen.');
            }
            $this->pdo->prepare('INSERT INTO mcp_media (owner, sha256, ext, mime, width, height, data, alt, caption, creator, license, source, created_at, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(), INTERVAL 14 DAY))')
                ->execute([$owner, $sha, $info['ext'], $info['mime'], $info['width'], $info['height'], $bytes, $f['alt'], $f['caption'], $f['creator'], $f['license'], $f['source']]);
            $id = $this->pdo->lastInsertId();
        }
        return ['mediaId' => (int) $id, 'sha256' => $sha, 'width' => $info['width'], 'height' => $info['height'], 'note' => 'Bild liegt zur menschlichen Übernahme bereit; es wird nie automatisch veröffentlicht. Mit article_set_cover_image oder article_attach_media einem Artikel zuordnen.'];
    }

    /** @return list<array<string,mixed>> */
    public function list(string $oid): array
    {
        $s = $this->pdo->prepare('SELECT id AS mediaId, sha256, ext, width, height, alt, caption, article_slug AS articleSlug, role, expires_at AS expiresAt FROM mcp_media WHERE owner = ? AND expires_at >= UTC_TIMESTAMP() ORDER BY id DESC LIMIT 50');
        $s->execute([self::owner($oid)]);
        return $s->fetchAll();
    }

    /** @throws \InvalidArgumentException */
    public function assign(string $oid, int $mediaId, string $slug, string $role, ?string $caption = null): array
    {
        $a = $this->pdo->prepare("SELECT 1 FROM articles WHERE slug = ? LIMIT 1");
        $a->execute([$slug]);
        $known = $a->fetchColumn() !== false;
        if ($role === 'cover') { // nur ein Titelbild je Artikel und Besitzer
            $this->pdo->prepare("UPDATE mcp_media SET role = 'inline' WHERE owner = ? AND article_slug = ? AND role = 'cover'")->execute([self::owner($oid), $slug]);
        }
        $u = $this->pdo->prepare('UPDATE mcp_media SET article_slug = ?, role = ?, caption = COALESCE(?, caption) WHERE id = ? AND owner = ? AND expires_at >= UTC_TIMESTAMP()');
        $u->execute([$slug, $role, $caption, $mediaId, self::owner($oid)]);
        if ($u->rowCount() < 1) {
            $e = $this->pdo->prepare('SELECT 1 FROM mcp_media WHERE id = ? AND owner = ?');
            $e->execute([$mediaId, self::owner($oid)]);
            if ($e->fetchColumn() === false) {
                throw new \InvalidArgumentException('Bild nicht gefunden (eigene, nicht abgelaufene Bilder).');
            }
        }
        return ['mediaId' => $mediaId, 'articleSlug' => $slug, 'role' => $role, 'articleExists' => $known, 'note' => 'Zuordnung ist ein Vorschlag; bei der Freigabe des Textes entscheidet ein Mensch.'];
    }

    /** Offene Bildvorschläge zu einem Artikel-Slug (für die Freigabe). @return list<array<string,mixed>> */
    public function forSlug(string $slug): array
    {
        if ($slug === '') {
            return [];
        }
        $s = $this->pdo->prepare("SELECT id, sha256, ext, mime, width, height, alt, caption, creator, license, source, role FROM mcp_media WHERE article_slug = ? AND expires_at >= UTC_TIMESTAMP() ORDER BY role = 'cover' DESC, id");
        $s->execute([$slug]);
        return $s->fetchAll();
    }

    /**
     * Bilder im Paketformat (wie Bundle::parse) und Markdown-Zeilen. Cover steht vorn, weitere Bilder am Ende.
     * @param list<int> $ids @return array{media:list<array<string,mixed>>,front:string,back:string}
     */
    public function bundleFor(string $slug, array $ids): array
    {
        $media = [];
        $front = '';
        $back = '';
        foreach ($this->forSlug($slug) as $r) {
            if (!in_array((int) $r['id'], $ids, true)) {
                continue;
            }
            $d = $this->pdo->prepare('SELECT data FROM mcp_media WHERE id = ?');
            $d->execute([$r['id']]);
            $path = 'media/' . $r['sha256'] . '.' . $r['ext'];
            $media[$path] = ['path' => $path, 'sha256' => $r['sha256'], 'ext' => $r['ext'], 'mime' => $r['mime'], 'width' => (int) $r['width'], 'height' => (int) $r['height'], 'bytes' => (string) $d->fetchColumn(),
                'alt' => $r['alt'], 'caption' => $r['caption'], 'creator' => $r['creator'], 'license' => $r['license'], 'source' => $r['source']];
            $line = '![' . str_replace(['[', ']'], '', $r['alt']) . '](' . $path . ')';
            if ($r['role'] === 'cover') {
                $front .= $line . "\n\n";
            } else {
                $back .= "\n" . $line . "\n";
            }
        }
        ksort($media);
        return ['media' => array_values($media), 'front' => $front, 'back' => $back];
    }

    /** @param list<int> $ids */
    public function consume(array $ids): void
    {
        $d = $this->pdo->prepare('DELETE FROM mcp_media WHERE id = ?');
        foreach ($ids as $id) {
            $d->execute([$id]);
        }
    }
}
