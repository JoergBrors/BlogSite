<?php
declare(strict_types=1);

namespace BlogSite\Security;

use PDO;

/**
 * Aufbewahrung des Audits. Es gibt keine automatische Löschung im Webprozess: Löschen läuft nur über tools/audit-prune.php
 * (Cron oder von Hand), standardmäßig als Trockenlauf, und nur nach Sicherung in eine Archivdatei mit SHA-256.
 * Mindestfrist 90 Tage, damit Vorfälle nicht durch zu kurze Fristen verschwinden. Ohne gesetzte Frist wird nie gelöscht.
 */
final class AuditRetention
{
    public const MIN_DAYS = 90;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return ?int Frist in Tagen oder null, wenn nicht (gültig) konfiguriert */
    public static function days(mixed $raw): ?int
    {
        if (!is_string($raw) || !ctype_digit($raw) || strlen($raw) > 5) {
            return null;
        }
        $d = (int) $raw;
        return $d >= self::MIN_DAYS ? $d : null;
    }

    public function cutoff(\DateTimeImmutable $now, int $days): string
    {
        return $now->setTimezone(new \DateTimeZone('UTC'))->modify("-{$days} days")->format('Y-m-d H:i:s');
    }

    /** @return array{count:int, max_id:?int, oldest:?string} Ereignisse, die älter als der Stichtag sind */
    public function expired(string $cutoff): array
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) AS n, MAX(id) AS m, MIN(at_utc) AS o FROM audit_events WHERE at_utc < ?');
        $st->execute([$cutoff]);
        $r = $st->fetch();
        return ['count' => (int) $r['n'], 'max_id' => $r['m'] !== null ? (int) $r['m'] : null, 'oldest' => $r['o'] ?: null];
    }

    /** Schreibt genau die Ereignisse, die auch gelöscht würden (id ≤ $maxId und älter als der Stichtag), als JSON-Lines. @return array{rows:int, sha256:string} */
    public function archive(int $maxId, string $cutoff, string $path): array
    {
        $h = @fopen($path, 'xb'); // 'x': vorhandene Dateien werden nie überschrieben
        if ($h === false) {
            throw new \RuntimeException('Archivdatei existiert bereits oder ist nicht schreibbar.');
        }
        $ctx = hash_init('sha256');
        $n = 0;
        $st = $this->pdo->prepare('SELECT id, at_utc, type, outcome, actor_oid, object_id, ip_hash, detail FROM audit_events WHERE id <= ? AND at_utc < ? ORDER BY id');
        $st->execute([$maxId, $cutoff]);
        while ($row = $st->fetch()) {
            $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            fwrite($h, $line);
            hash_update($ctx, $line);
            $n++;
        }
        fclose($h);
        return ['rows' => $n, 'sha256' => hash_final($ctx)];
    }

    /** Löscht bis einschließlich $maxId, aber nie Ereignisse, die jünger als der Stichtag sind. @return int gelöschte Zeilen */
    public function prune(int $maxId, string $cutoff): int
    {
        $st = $this->pdo->prepare('DELETE FROM audit_events WHERE id <= ? AND at_utc < ?');
        $st->execute([$maxId, $cutoff]);
        return $st->rowCount();
    }
}
