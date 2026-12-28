<?php

declare(strict_types=1);

namespace BlogSite\ShortLinks;

use PDO;

/**
 * HTTP-API der Kurz-URLs (docs/API-SHORTLINKS.md): POST /api/shortlinks, GET|DELETE /api/shortlinks/{code}.
 * Schlüssel liegen nur als SHA-256 vor; je Schlüssel gilt ein Tageslimit. Keine Cookies, kein CORS.
 */
final class ShortLinkApi
{
    public const MAX_BODY = 4096;

    public function __construct(private readonly PDO $pdo, private readonly string $baseUrl, private readonly ?\Closure $now = null)
    {
    }

    /** @return array{id:int,key:string} neuer Schlüssel (Klartext nur einmal) */
    public static function createKey(PDO $pdo, string $label, int $maxPerDay = 200, ?\DateTimeImmutable $now = null): array
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 80 || preg_match('/[\x00-\x1F]/', $label)) {
            throw new \InvalidArgumentException('Bezeichnung: 1–80 Zeichen.');
        }
        $key = 'slk_' . bin2hex(random_bytes(24));
        $pdo->prepare('INSERT INTO short_link_keys (label, key_hash, max_per_day, created_at) VALUES (?,?,?,?)')
            ->execute([$label, hash('sha256', $key), max(1, min(5000, $maxPerDay)), ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')]);
        return ['id' => (int) $pdo->lastInsertId(), 'key' => $key];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function handle(string $method, string $path, string $authorization, string $body): array
    {
        if (!preg_match('/^Bearer (slk_[0-9a-f]{48})$/', $authorization, $m)) {
            return [401, ['error' => 'unauthorized', 'message' => 'Bearer-Schlüssel fehlt oder ist ungültig.']];
        }
        $k = $this->pdo->prepare('SELECT id, max_per_day FROM short_link_keys WHERE key_hash = ? AND revoked_at IS NULL');
        $k->execute([hash('sha256', $m[1])]);
        $row = $k->fetch();
        if (!$row) {
            return [401, ['error' => 'unauthorized', 'message' => 'Bearer-Schlüssel fehlt oder ist ungültig.']];
        }
        $svc = new LocalShortLinks($this->pdo, $this->baseUrl, (int) $row['id'], $this->now);
        $this->pdo->prepare('UPDATE short_link_keys SET last_used_at = ? WHERE id = ?')->execute([($this->now ? ($this->now)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'), $row['id']]);
        try {
            if ($method === 'POST' && $path === '/api/shortlinks') {
                if (strlen($body) > self::MAX_BODY) {
                    return [413, ['error' => 'too_large', 'message' => 'Anfrage zu groß.']];
                }
                $j = json_decode($body, true);
                if (!is_array($j) || !is_string($j['url'] ?? null)) {
                    return [400, ['error' => 'invalid_request', 'message' => 'JSON mit „url“ erwartet.']];
                }
                if ($svc->createdToday() >= (int) $row['max_per_day']) {
                    return [429, ['error' => 'rate_limited', 'message' => 'Tageslimit erreicht.']];
                }
                $opts = [];
                foreach (['code', 'expiresAt'] as $f) {
                    if (isset($j[$f])) {
                        $opts[$f] = (string) $j[$f];
                    }
                }
                $r = $svc->create($j['url'], $opts);
                return [$r['created'] ? 201 : 200, ['code' => $r['code'], 'short' => $r['short'], 'url' => $r['url']]];
            }
            if (preg_match('#^/api/shortlinks/([a-z0-9]{4,16})$#', $path, $p)) {
                if ($method === 'GET') {
                    $i = $svc->info($p[1]);
                    return $i ? [200, $i + ['short' => rtrim($this->baseUrl, '/') . '/' . $i['code']]] : [404, ['error' => 'not_found', 'message' => 'Unbekannter Code.']];
                }
                if ($method === 'DELETE') {
                    return $svc->deactivate($p[1]) ? [200, ['code' => $p[1], 'active' => false]] : [404, ['error' => 'not_found', 'message' => 'Unbekannter Code.']];
                }
            }
        } catch (\InvalidArgumentException $e) {
            return [422, ['error' => 'invalid_value', 'message' => $e->getMessage()]];
        }
        return [405, ['error' => 'method_not_allowed', 'message' => 'POST /api/shortlinks, GET|DELETE /api/shortlinks/{code}.']];
    }
}
