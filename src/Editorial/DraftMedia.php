<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use PDO;

/**
 * Bilder in Klartext-Entwürfen (ADR-UX-011). Enthält ein Entwurf Bilder, steht in drafts.body_plain das Veröffentlichungspaket
 * (Bundle-JSON mit Markdown und Medien); sonst nur das Markdown. So bleiben Prüfsumme, Freigabe und Veröffentlichung unverändert.
 * Der Editor arbeitet mit dem Markdown; die Bilder liegen im Paket, im Upload-Pool (mcp_media) oder im veröffentlichten Artikel (media).
 */
final class DraftMedia
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{markdown:string,media:array<string,array<string,mixed>>} Medien nach Pfad */
    public static function split(string $stored): array
    {
        if (!Bundle::isBundle($stored)) {
            return ['markdown' => $stored, 'media' => []];
        }
        $b = Bundle::parse($stored);
        $m = [];
        foreach ($b['media'] as $x) {
            $m[$x['path']] = $x;
        }
        return ['markdown' => $b['markdown'], 'media' => $m];
    }

    /**
     * Baut aus dem Editor-Markdown den zu speichernden Text. Bilder werden aus dem bisherigen Paket, dem Pool oder den veröffentlichten Medien aufgelöst.
     * @param array<string,array<string,mixed>> $existing bisherige Medien nach Pfad @throws DraftRejected
     */
    public function compose(string $markdown, array $existing = [], ?string $owner = null): string
    {
        $paths = Bundle::imagePaths($markdown);
        if ($paths === []) {
            return $markdown;
        }
        $media = [];
        foreach ($paths as $p) {
            if (!preg_match('#^media/([0-9a-f]{64})\.(jpg|png|webp)$#', $p, $m)) {
                throw new DraftRejected('Bilder nur aus dem Bildpool („Bild“ in der Werkzeugleiste), keine externen Adressen.');
            }
            $x = $existing[$p] ?? $this->resolve($m[1], $owner);
            if ($x === null) {
                throw new DraftRejected('Ein Bild des Textes wurde nicht gefunden (Pool-Bilder verfallen nach 14 Tagen). Bitte erneut hochladen.');
            }
            $media[$p] = $x;
        }
        ksort($media);
        $out = [];
        foreach ($media as $x) {
            $out[] = ['path' => $x['path'], 'sha256' => $x['sha256'], 'mime' => $x['mime'], 'data' => base64_encode((string) $x['bytes']), 'alt' => $x['alt'], 'caption' => $x['caption'], 'creator' => $x['creator'], 'license' => $x['license'], 'source' => $x['source']];
        }
        return (string) json_encode(['v' => 1, 'markdown' => $markdown, 'media' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed>|null Medium im Paketformat (mit bytes) */
    public function resolve(string $sha, ?string $owner = null): ?array
    {
        // Pool-Bilder gehören dem Hochladenden: ohne Besitzerangabe werden sie nie ausgeliefert (SEC: Zuordnung privater Bilder).
        $s = $this->pdo->prepare('SELECT sha256, ext, mime, width, height, data AS bytes, alt, caption, creator, license, source FROM mcp_media WHERE sha256 = ? AND (owner = ? OR owner LIKE \'mcp:%\') AND expires_at >= UTC_TIMESTAMP() LIMIT 1');
        $s->execute([$sha, $owner === null ? '-' : 'user:' . substr(hash('sha256', $owner), 0, 12)]); // eigene Uploads und die öffentlich freigegebenen MCP-Eingaben
        $r = $s->fetch();
        if (!$r) {
            // Nur Bilder veröffentlichter Artikel (öffentlich ohnehin abrufbar); nie Bilder zurückgenommener/archivierter oder privater Texte.
            $s = $this->pdo->prepare("SELECT m.sha256, m.ext, m.mime, m.width, m.height, m.data AS bytes, m.alt, m.caption, m.creator, m.license, m.source, 1 AS pool_public FROM media m JOIN articles a ON a.id = m.article_id WHERE m.sha256 = ? AND a.status = 'published' LIMIT 1");
            $s->execute([$sha]);
            $r = $s->fetch();
        }
        return $r ? ['path' => 'media/' . $r['sha256'] . '.' . $r['ext']] + $r : null;
    }

    /** Bild für die Anzeige im Editor: aus dem Entwurf (falls angegeben und berechtigt, Prüfung beim Aufrufer), sonst Pool/veröffentlicht. @return array{mime:string,bytes:string}|null */
    public function serve(string $sha, ?string $storedBody, ?string $owner = null): ?array
    {
        if ($storedBody !== null && Bundle::isBundle($storedBody)) {
            foreach (self::split($storedBody)['media'] as $x) {
                if ($x['sha256'] === $sha) {
                    return ['mime' => (string) $x['mime'], 'bytes' => (string) $x['bytes'], 'private' => true];
                }
            }
        }
        $r = $this->resolve($sha, $owner);
        return $r ? ['mime' => (string) $r['mime'], 'bytes' => (string) $r['bytes'], 'private' => !isset($r['pool_public'])] : null;
    }

    /** Ersetzt media/<sha>.<ext> in gerendertem HTML durch eine Editor-Adresse und merkt den Pfad für die Rückwandlung. */
    public static function rewriteHtml(string $html, ?string $draftId): string
    {
        $q = $draftId !== null ? '?entwurf=' . rawurlencode($draftId) : '';
        return (string) preg_replace('#<img src="media/([0-9a-f]{64})\.(jpg|png|webp)"#', '<img data-md="media/$1.$2" src="/workspace/bild/$1' . $q . '"', $html);
    }
}
