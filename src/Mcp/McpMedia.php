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

    /** @param ?\Closure(string,array<string>):string $fetch Test-Einhängepunkt: lädt die URL (https, Bytes) */
    public function __construct(private readonly PDO $pdo, private readonly ?\Closure $fetch = null)
    {
    }

    /** Erlaubte Hosts (Endungen) für Dateiübergaben von ChatGPT; über MCP_FILE_HOSTS (kommagetrennt) änderbar. */
    public static function allowedHosts(): array
    {
        $cfg = trim((string) \BlogSite\Env::get('MCP_FILE_HOSTS', ''));
        $list = $cfg !== '' ? explode(',', $cfg) : ['oaiusercontent.com', 'openai.com', 'chatgpt.com', 'openaiusercontent.com'];
        return array_values(array_filter(array_map(static fn($h) => strtolower(trim($h)), $list)));
    }

    /**
     * ChatGPT-Dateiübergabe (openai/fileParams): lädt das Original von der übergebenen Adresse. Nur https, nur erlaubte Hosts,
     * keine privaten/lokalen Adressen (Auflösung wird festgenagelt), keine Weiterleitungen, höchstens 2 MB.
     * @param array<string,mixed> $a @return array<string,mixed> @throws \InvalidArgumentException
     */
    public function uploadFromUrl(string $oid, array $a): array
    {
        $url = (string) ($a['file']['download_url'] ?? '');
        $p = parse_url($url);
        $host = strtolower((string) ($p['host'] ?? ''));
        if (($p['scheme'] ?? '') !== 'https' || $host === '' || isset($p['user']) || isset($p['port']) && (int) $p['port'] !== 443) {
            throw new MediaError('FILE_URL_NOT_ALLOWED', 'Dateiadresse ungültig (nur https).');
        }
        $ok = false;
        foreach (self::allowedHosts() as $h) {
            if ($host === $h || str_ends_with($host, '.' . $h)) {
                $ok = true;
            }
        }
        if (!$ok) {
            throw new MediaError('FILE_URL_NOT_ALLOWED', 'Dateiadresse nicht erlaubt (Host ' . $host . ' ist nicht freigegeben, siehe MCP_FILE_HOSTS).');
        }
        $bytes = $this->fetch !== null ? ($this->fetch)($url, []) : $this->download($url, $host);
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new MediaError('FILE_TOO_LARGE', 'Datei leer oder größer als 2 MB.');
        }
        unset($a['file']);
        return $this->upload($oid, $a + ['dataBase64' => base64_encode($bytes)]);
    }

    /** @param array<string,mixed> $a Widget-Felder (downloadUrl, fileId, fileName, mimeType) in das Format der Dateiübergabe @return array<string,mixed> */
    private static function widgetFile(array $a): array
    {
        return ['download_url' => (string) ($a['downloadUrl'] ?? ''), 'file_id' => (string) ($a['fileId'] ?? ''), 'file_name' => (string) ($a['fileName'] ?? ''), 'mime_type' => (string) ($a['mimeType'] ?? '')];
    }

    /**
     * Widget: Prüfen ohne Speichern. Immer eine strukturierte Antwort mit ok/code/message, nie die Adresse.
     * @param array<string,mixed> $a @return array<string,mixed>
     */
    public function probeWidget(array $a): array
    {
        $t0 = microtime(true);
        $cid = bin2hex(random_bytes(6));
        $r = $this->probeFile(['file' => self::widgetFile($a)]);
        unset($r['download_host']);
        $ok = ($r['status'] ?? '') === 'ok';
        self::diag($cid, 'media_probe_widget', (string) $r['stage'], (int) ($r['size_bytes'] ?? 0), (string) ($r['detected_mime_type'] ?? ''), $ok ? 'ok' : (string) ($r['error_code'] ?? 'error'), $t0);
        return ['ok' => $ok, 'correlationId' => $cid] + ($ok ? ['sizeBytes' => $r['size_bytes'], 'mimeType' => $r['detected_mime_type'], 'width' => $r['width'], 'height' => $r['height'], 'fileName' => $r['file_name']]
            : ['code' => $r['error_code'] ?? 'FILE_DOWNLOAD_FAILED', 'message' => $r['error'] ?? 'Prüfung fehlgeschlagen.', 'stage' => $r['stage']]);
    }

    /**
     * Widget: Import. Gleiche Prüfung und Speicherung wie media_upload_file; wiederholte Aufrufe (gleiches Bild, gleicher Idempotency-Key) liefern dieselbe mediaId.
     * @param array<string,mixed> $a @return array<string,mixed>
     */
    public function uploadWidget(string $oid, array $a): array
    {
        $t0 = microtime(true);
        $cid = bin2hex(random_bytes(6));
        try {
            $r = $this->uploadFromUrl($oid, ['file' => self::widgetFile($a), 'alt' => $a['alt'] ?? '', 'caption' => $a['caption'] ?? '', 'creator' => $a['creator'] ?? '', 'license' => $a['license'] ?? '']);
            self::diag($cid, 'media_upload_widget', 'stored', 0, '', $r['duplicate'] ? 'duplicate' : 'ok', $t0);
            return ['ok' => true, 'correlationId' => $cid] + $r;
        } catch (MediaError $e) {
            self::diag($cid, 'media_upload_widget', 'failed', 0, '', $e->errorCode, $t0);
            return ['ok' => false, 'correlationId' => $cid, 'code' => $e->errorCode, 'message' => $e->getMessage()];
        }
    }

    /** Nicht vertrauliche Diagnosezeile (keine Adresse, keine Tokens, keine Binärdaten). */
    private static function diag(string $cid, string $tool, string $step, int $size, string $mime, string $result, float $t0): void
    {
        error_log(sprintf('BlogSite media cid=%s tool=%s step=%s size=%d mime=%s result=%s ms=%d', $cid, $tool, $step, $size, $mime, $result, (int) ((microtime(true) - $t0) * 1000)));
    }

    /**
     * Diagnose der Dateiübergabe: lädt die Datei, prüft sie und speichert nichts. Nennt die Stufe, an der es scheitert; die (temporäre) Adresse wird nie ausgegeben.
     * @param array<string,mixed> $a @return array<string,mixed>
     */
    public function probeFile(array $a): array
    {
        $f = is_array($a['file'] ?? null) ? $a['file'] : [];
        $r = ['file_received' => $f !== [], 'file_name' => (string) ($f['file_name'] ?? ''), 'declared_mime_type' => (string) ($f['mime_type'] ?? ''),
            'download_url_received' => (string) ($f['download_url'] ?? '') !== '', 'stage' => 'handoff', 'download_successful' => false, 'status' => 'error'];
        if (!$r['download_url_received']) {
            return $r + ['error' => 'ChatGPT hat keine download_url übergeben (Dateiübergabe nicht ausgelöst).'];
        }
        $host = strtolower((string) (parse_url((string) $f['download_url'], PHP_URL_HOST) ?? ''));
        $r['download_host'] = $host;
        $r['stage'] = 'download';
        try {
            $url = (string) $f['download_url'];
            $p = parse_url($url);
            $allowed = false;
            foreach (self::allowedHosts() as $h) {
                $allowed = $allowed || $host === $h || str_ends_with($host, '.' . $h);
            }
            if (($p['scheme'] ?? '') !== 'https' || $host === '' || isset($p['user'])) {
                throw new MediaError('FILE_URL_NOT_ALLOWED', 'Adresse ungültig (nur https).');
            }
            if (!$allowed) {
                throw new MediaError('FILE_URL_NOT_ALLOWED', 'Host nicht freigegeben (MCP_FILE_HOSTS).');
            }
            $bytes = $this->fetch !== null ? ($this->fetch)($url, []) : $this->download($url, $host);
            $r['download_successful'] = true;
            $r['size_bytes'] = strlen($bytes);
            $r['stage'] = 'validation';
            $info = MediaValidator::inspect($bytes);
            return ['stage' => 'done', 'status' => 'ok', 'detected_mime_type' => $info['mime'], 'width' => $info['width'], 'height' => $info['height']] + $r + ['note' => 'Nichts gespeichert. Für die Übernahme media_upload_file aufrufen.'];
        } catch (\InvalidArgumentException | DraftRejected $e) {
            return $r + ['error' => $e->getMessage(), 'error_code' => $e instanceof MediaError ? $e->errorCode : ($r['stage'] === 'validation' ? 'INVALID_IMAGE' : 'FILE_DOWNLOAD_FAILED')];
        }
    }

    private function download(string $url, string $host): string
    {
        $ips = array_merge((array) @gethostbynamel($host), []);
        $safe = array_values(array_filter($ips, static fn(string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false));
        if (!$ips || count($safe) !== count($ips)) {
            throw new MediaError('FILE_URL_NOT_ALLOWED', 'Dateiadresse nicht erreichbar oder verweist auf ein privates Netz.');
        }
        $buf = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RESOLVE => [$host . ':443:' . $safe[0]], CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => ['Accept: image/jpeg,image/png,image/webp'], CURLOPT_USERAGENT => 'BlogSite-MCP',
            CURLOPT_WRITEFUNCTION => static function ($c, string $d) use (&$buf): int {
                $buf .= $d;
                return strlen($buf) > self::MAX_BYTES ? 0 : strlen($d); // Abbruch bei Überschreitung
            }]);
        $okc = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_errno($ch);
        unset($ch); // curl_close() ist seit PHP 8.5 veraltet und ohne Wirkung; die Meldung zerstörte die JSON-Antwort
        if ($okc === false || $code !== 200) {
            if (in_array($code, [401, 403, 404, 410], true)) {
                throw new MediaError('FILE_URL_EXPIRED', 'Die temporäre Download-Adresse ist abgelaufen oder nicht mehr gültig (HTTP ' . $code . '). Datei im Widget erneut auswählen.');
            }
            throw new MediaError('FILE_DOWNLOAD_FAILED', 'Datei konnte nicht geladen werden (' . ($code > 0 ? 'HTTP ' . $code : 'Verbindungsfehler ' . $err) . ', oder größer als 2 MB).');
        }
        return $buf;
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
            throw new MediaError($bytes !== false && $bytes !== '' ? 'FILE_TOO_LARGE' : 'INVALID_IMAGE', 'Bilddaten ungültig oder größer als 2 MB (Base64 von JPEG, PNG oder WebP).');
        }
        try {
            $info = MediaValidator::inspect($bytes);
        } catch (DraftRejected $e) {
            throw new MediaError(str_contains($e->getMessage(), 'nicht erlaubt') ? 'UNSUPPORTED_MIME_TYPE' : 'INVALID_IMAGE', $e->getMessage());
        }
        $f = [];
        foreach (['alt' => [1, 200], 'caption' => [0, 300], 'creator' => [1, 120], 'license' => [1, 120], 'source' => [0, 300]] as $k => [$min, $max]) {
            $v = trim((string) ($a[$k] ?? ''));
            if (mb_strlen($v) < $min || mb_strlen($v) > $max || preg_match('/[\x00-\x1F\x7F]/u', $v)) {
                throw new MediaError('MISSING_ATTRIBUTION', match ($k) { 'alt' => 'Alternativtext (alt) ist Pflicht.', 'creator' => 'Urheber (creator) ist Pflicht.', 'license' => 'Lizenz (license) ist Pflicht.', default => "Angabe {$k} ungültig." });
            }
            $f[$k] = $v;
        }
        $sha = hash('sha256', $bytes);
        $ex = $this->pdo->prepare('SELECT id FROM mcp_media WHERE owner = ? AND sha256 = ?');
        $ex->execute([$owner, $sha]);
        $id = $ex->fetchColumn();
        $duplicate = $id !== false;
        if ($id === false) {
            $n = $this->pdo->prepare('SELECT COUNT(*) FROM mcp_media WHERE owner = ?');
            $n->execute([$owner]);
            if ((int) $n->fetchColumn() >= self::MAX_PENDING) {
                throw new MediaError('QUOTA_EXCEEDED', 'Zu viele offene Bilder (höchstens ' . self::MAX_PENDING . '). Ein Mensch muss sie erst übernehmen; sie verfallen nach 14 Tagen.');
            }
            $this->pdo->prepare('INSERT INTO mcp_media (owner, sha256, ext, mime, width, height, data, alt, caption, creator, license, source, created_at, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(), INTERVAL 14 DAY))')
                ->execute([$owner, $sha, $info['ext'], $info['mime'], $info['width'], $info['height'], $bytes, $f['alt'], $f['caption'], $f['creator'], $f['license'], $f['source']]);
            $id = $this->pdo->lastInsertId();
        }
        return ['mediaId' => (int) $id, 'duplicate' => $duplicate, 'sha256' => $sha, 'width' => $info['width'], 'height' => $info['height'], 'note' => 'Bild liegt zur menschlichen Übernahme bereit; es wird nie automatisch veröffentlicht. Mit article_set_cover_image oder article_attach_media einem Artikel zuordnen.'];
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
                throw new MediaError('ACCESS_DENIED', 'Bild nicht gefunden (eigene, nicht abgelaufene Bilder).');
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
