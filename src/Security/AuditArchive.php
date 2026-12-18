<?php
declare(strict_types=1);

namespace BlogSite\Security;

/**
 * Prüfung und Aufbewahrung der Audit-Archive (JSON-Lines + .sha256), die tools/audit-prune.php erzeugt.
 * Das Alter eines Archivs richtet sich nach dem neuesten darin enthaltenen Ereignis, nicht nach dem Dateidatum.
 * Löschen betrifft nur Archive, die vollständig und unverändert sind; beschädigte Archive bleiben liegen und werden gemeldet.
 */
final class AuditArchive
{
    public const MIN_DAYS = 365;
    private const NAME = '/^[A-Za-z0-9._-]{1,100}\.jsonl$/';

    public static function days(mixed $raw): ?int
    {
        if (!is_string($raw) || !ctype_digit($raw) || strlen($raw) > 5) {
            return null;
        }
        $d = (int) $raw;
        return $d >= self::MIN_DAYS ? $d : null;
    }

    /** @return array{ok:bool, rows:int, oldest:?string, newest:?string, error:?string} */
    public static function verify(string $path): array
    {
        $bad = static fn(string $e): array => ['ok' => false, 'rows' => 0, 'oldest' => null, 'newest' => null, 'error' => $e];
        if (!is_file($path) || !is_readable($path)) {
            return $bad('Datei fehlt oder ist nicht lesbar');
        }
        $side = $path . '.sha256';
        $expected = is_file($side) ? strtolower(substr((string) file_get_contents($side), 0, 64)) : '';
        if (!preg_match('/^[0-9a-f]{64}$/', $expected)) {
            return $bad('Prüfsummendatei fehlt oder ist ungültig');
        }
        if (!hash_equals($expected, (string) hash_file('sha256', $path))) {
            return $bad('Prüfsumme stimmt nicht (Archiv verändert oder beschädigt)');
        }
        $h = fopen($path, 'rb');
        $rows = 0;
        $oldest = $newest = null;
        $lastId = 0;
        while (($line = fgets($h)) !== false) {
            $r = json_decode($line, true);
            if (!is_array($r) || !isset($r['id'], $r['at_utc'], $r['type']) || !is_numeric($r['id']) || (int) $r['id'] <= $lastId) {
                fclose($h);
                return $bad('Zeile ' . ($rows + 1) . ' ist ungültig oder nicht aufsteigend');
            }
            $lastId = (int) $r['id'];
            $oldest = $oldest === null || $r['at_utc'] < $oldest ? $r['at_utc'] : $oldest;
            $newest = $newest === null || $r['at_utc'] > $newest ? $r['at_utc'] : $newest;
            $rows++;
        }
        fclose($h);
        return $rows === 0 ? $bad('Archiv ist leer') : ['ok' => true, 'rows' => $rows, 'oldest' => $oldest, 'newest' => $newest, 'error' => null];
    }

    /** @return list<array{file:string, status:array, expired:bool}> */
    public static function scan(string $dir, \DateTimeImmutable $now, ?int $days): array
    {
        $out = [];
        $cut = $days === null ? null : $now->setTimezone(new \DateTimeZone('UTC'))->modify("-{$days} days")->format('Y-m-d H:i:s');
        foreach (scandir($dir) ?: [] as $f) {
            if (!preg_match(self::NAME, $f)) {
                continue;
            }
            $st = self::verify($dir . DIRECTORY_SEPARATOR . $f);
            $out[] = ['file' => $f, 'status' => $st, 'expired' => $st['ok'] && $cut !== null && $st['newest'] < $cut];
        }
        return $out;
    }

    /** Löscht abgelaufene, geprüfte Archive samt Prüfsummendatei. @return list<string> gelöschte Dateinamen */
    public static function purge(string $dir, \DateTimeImmutable $now, int $days): array
    {
        $gone = [];
        foreach (self::scan($dir, $now, $days) as $a) {
            if ($a['expired'] && @unlink($dir . DIRECTORY_SEPARATOR . $a['file'])) {
                @unlink($dir . DIRECTORY_SEPARATOR . $a['file'] . '.sha256');
                $gone[] = $a['file'];
            }
        }
        return $gone;
    }
}
