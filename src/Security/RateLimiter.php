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
        return substr(hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $this->secret), 0, 16);
    }
}
