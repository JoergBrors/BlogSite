<?php
declare(strict_types=1);

namespace BlogSite\Security;

use PDO;

/** Festes Zeitfenster pro Schlüssel; IP wird nur als HMAC gespeichert. */
final class RateLimiter
{
    public function __construct(private readonly PDO $pdo, private readonly string $secret)
    {
    }

    /** @return bool true, wenn die Anfrage erlaubt ist */
    public function allow(string $name, string $subject, int $limit, int $windowSeconds): bool
    {
        $now = time();
        $bucket = intdiv($now, $windowSeconds);
        $key = hash_hmac('sha256', "$name|$subject|$bucket", $this->secret);
        $st = $this->pdo->prepare('INSERT INTO rate_limits (bucket_key, hits, expires_at) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE hits = hits + 1');
        $st->execute([$key, ($bucket + 1) * $windowSeconds + 60]);
        $hits = $this->pdo->prepare('SELECT hits FROM rate_limits WHERE bucket_key = ?');
        $hits->execute([$key]);
        if (random_int(1, 50) === 1) { // gelegentliche Bereinigung
            $this->pdo->prepare('DELETE FROM rate_limits WHERE expires_at < ?')->execute([$now]);
        }
        return (int) $hits->fetchColumn() <= $limit;
    }

    public function subject(): string
    {
        return substr(hash_hmac('sha256', self::clientIp($_SERVER), $this->secret), 0, 16);
    }

    /**
     * Adresse des Aufrufers. Kommt die Verbindung von einem vorgeschalteten Dienst im eigenen Netz (Loopback/privat, z. B. Tunnel oder Reverse-Proxy),
     * ist REMOTE_ADDR für alle gleich und die Begrenzung träfe alle gemeinsam; dann zählt CF-Connecting-IP bzw. der letzte X-Forwarded-For-Eintrag.
     * Von öffentlichen Adressen werden diese Kopfzeilen ignoriert (sonst wären Begrenzungen per Kopfzeile zu umgehen).
     * @param array<string,mixed> $server
     */
    public static function clientIp(array $server): string
    {
        $remote = (string) ($server['REMOTE_ADDR'] ?? '');
        $public = filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        if ($public || filter_var($remote, FILTER_VALIDATE_IP) === false) {
            return $remote;
        }
        $cf = trim((string) ($server['HTTP_CF_CONNECTING_IP'] ?? ''));
        if (filter_var($cf, FILTER_VALIDATE_IP) !== false) {
            return $cf;
        }
        $xff = array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '')));
        $last = end($xff);
        return $last !== false && filter_var($last, FILTER_VALIDATE_IP) !== false ? $last : $remote;
    }
}
