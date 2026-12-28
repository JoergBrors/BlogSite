<?php

declare(strict_types=1);

namespace BlogSite;

use PDO;

/**
 * Aggregierte Nutzungszähler (ADR-PUBLIC-004): nur Tag + Messgröße + Bereich → Anzahl.
 * Keine IP, kein Referer, kein User-Agent, keine Suchtexte, keine Personen. Standardmäßig aus (USAGE_STATS=1).
 */
final class Usage
{
    public const METRICS = ['article' => 'Artikelaufrufe', 'feed' => 'Feed-Abrufe', 'api' => 'API-Abrufe', 'mcp' => 'MCP-Aufrufe'];
    public const RETENTION_DAYS = 90;

    public static function enabled(): bool
    {
        return Env::get('USAGE_STATS', '') === '1';
    }

    /** Zählt einen Aufruf; Fehler dürfen nie die Seite stören. */
    public static function record(string $metric, string $area = ''): void
    {
        if (!self::enabled() || !isset(self::METRICS[$metric]) || ($area !== '' && !isset(App::AREAS[$area]))) {
            return;
        }
        try {
            $pdo = Db::pdo();
            $pdo->prepare('INSERT INTO usage_daily (day, metric, area, n) VALUES (UTC_DATE(), ?, ?, 1) ON DUPLICATE KEY UPDATE n = n + 1')->execute([$metric, $area]);
            if (random_int(1, 200) === 1) {
                $pdo->prepare('DELETE FROM usage_daily WHERE day < DATE_SUB(UTC_DATE(), INTERVAL ' . (int) self::RETENTION_DAYS . ' DAY)')->execute();
            }
        } catch (\Throwable) {
            // bewusst still: Zähler sind optional
        }
    }

    /** @return list<array{metric:string,area:string,n:int}> Summen der letzten $days Tage */
    public static function totals(PDO $pdo, int $days = 30): array
    {
        $st = $pdo->prepare('SELECT metric, area, SUM(n) AS n FROM usage_daily WHERE day >= DATE_SUB(UTC_DATE(), INTERVAL ? DAY) GROUP BY metric, area ORDER BY metric, area');
        $st->execute([max(1, min($days, self::RETENTION_DAYS))]);
        return array_map(static fn($r) => ['metric' => (string) $r['metric'], 'area' => (string) $r['area'], 'n' => (int) $r['n']], $st->fetchAll());
    }

    /** @return list<array{day:string,n:int}> Artikelaufrufe je Tag */
    public static function daily(PDO $pdo, string $metric = 'article', int $days = 30): array
    {
        $st = $pdo->prepare('SELECT day, SUM(n) AS n FROM usage_daily WHERE metric = ? AND day >= DATE_SUB(UTC_DATE(), INTERVAL ? DAY) GROUP BY day ORDER BY day DESC');
        $st->execute([$metric, max(1, min($days, self::RETENTION_DAYS))]);
        return array_map(static fn($r) => ['day' => (string) $r['day'], 'n' => (int) $r['n']], $st->fetchAll());
    }
}
