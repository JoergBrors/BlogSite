<?php
declare(strict_types=1);

namespace BlogSite\Security;

/** Dateibasiertes Limit für die Phase vor der Datenbank (Setup). Speichert nur Zeitstempel je gehashtem Schlüssel. */
final class FileRateLimiter
{
    public function __construct(private readonly string $dir, private readonly string $secret)
    {
    }

    public function allow(string $name, string $subject, int $limit, int $windowSeconds, ?int $now = null): bool
    {
        $now ??= time();
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0700, true);
        }
        $file = $this->dir . '/' . hash_hmac('sha256', "$name|$subject", $this->secret) . '.json';
        $fh = fopen($file, 'c+');
        flock($fh, LOCK_EX);
        $hits = array_values(array_filter((array) json_decode((string) stream_get_contents($fh), true), static fn($t) => is_int($t) && $t > $now - $windowSeconds));
        $hits[] = $now;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($hits));
        flock($fh, LOCK_UN);
        fclose($fh);
        return count($hits) <= $limit;
    }
}
