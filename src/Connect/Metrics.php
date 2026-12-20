<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use PDO;

/**
 * Betriebsmesswerte (ADR-UX-006): ausschließlich technische Zahlen der Runtime – nie Inhalte, Namen von Quellen oder Prompts.
 * Ein Rohwert je Runtime und Minute, Stundenaggregate für längere Zeiträume. Fehlende Werte bleiben NULL („nicht verfügbar“).
 */
final class Metrics
{
    public const RAW_DAYS = 7;
    public const HOURLY_DAYS = 90;

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private static function pct(mixed $v): ?int
    {
        return is_int($v) && $v >= 0 && $v <= 100 ? $v : (is_float($v) && $v >= 0 && $v <= 100 ? (int) round($v) : null);
    }

    private static function cnt(mixed $v, int $max): int
    {
        return is_int($v) && $v >= 0 && $v <= $max ? $v : 0;
    }

    /** @param mixed $m Feld `metrics` der Synchronisation; ungültige Form wird still ignoriert (Messwerte sind optional) */
    public function record(int $conn, mixed $m, int $outboxPending, int $outboxFailed): void
    {
        if (!is_array($m)) {
            return;
        }
        $now = ($this->now)()->setTimezone(new \DateTimeZone('UTC'));
        $ts = $now->setTime((int) $now->format('H'), (int) $now->format('i'), 0)->format('Y-m-d H:i:s');
        $hour = $now->setTime((int) $now->format('H'), 0, 0)->format('Y-m-d H:i:s');
        $cpu = self::pct($m['cpu_pct'] ?? null);
        $mem = self::pct($m['mem_pct'] ?? null);
        $disk = self::pct($m['disk_pct'] ?? null);
        $jobs = self::cnt($m['running_jobs'] ?? 0, 1000);
        $up = isset($m['uptime_s']) && is_int($m['uptime_s']) && $m['uptime_s'] >= 0 ? min($m['uptime_s'], 4294967295) : null;
        $st = $this->pdo->prepare('INSERT IGNORE INTO runtime_metrics (connection_id, ts, cpu_pct, mem_pct, disk_pct, running_jobs, outbox_pending, outbox_failed, uptime_s) VALUES (?,?,?,?,?,?,?,?,?)');
        $st->execute([$conn, $ts, $cpu, $mem, $disk, $jobs, $outboxPending, $outboxFailed, $up]);
        if ($st->rowCount() === 0) {
            return; // höchstens ein Wert je Minute
        }
        $this->pdo->prepare('INSERT INTO runtime_metrics_hourly (connection_id, hour, samples, cpu_sum, cpu_max, mem_sum, mem_max, disk_max, jobs_max, outbox_max) VALUES (?,?,1,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE samples = samples + 1, cpu_sum = cpu_sum + VALUES(cpu_sum), cpu_max = GREATEST(cpu_max, VALUES(cpu_max)), mem_sum = mem_sum + VALUES(mem_sum), mem_max = GREATEST(mem_max, VALUES(mem_max)),
            disk_max = GREATEST(disk_max, VALUES(disk_max)), jobs_max = GREATEST(jobs_max, VALUES(jobs_max)), outbox_max = GREATEST(outbox_max, VALUES(outbox_max))')
            ->execute([$conn, $hour, $cpu ?? 0, $cpu ?? 0, $mem ?? 0, $mem ?? 0, $disk ?? 0, $jobs, $outboxPending]);
        if (random_int(1, 50) === 1) {
            $this->prune();
        }
    }

    public function prune(): void
    {
        $now = ($this->now)()->setTimezone(new \DateTimeZone('UTC'));
        $this->pdo->prepare('DELETE FROM runtime_metrics WHERE ts < ?')->execute([$now->modify('-' . self::RAW_DAYS . ' days')->format('Y-m-d H:i:s')]);
        $this->pdo->prepare('DELETE FROM runtime_metrics_hourly WHERE hour < ?')->execute([$now->modify('-' . self::HOURLY_DAYS . ' days')->format('Y-m-d H:i:s')]);
    }

    /**
     * @return list<array{t:string,cpu:?int,mem:?int,disk:?int,jobs:int,outbox:int}> höchstens 60 Punkte
     */
    public function series(int $conn, string $period): array
    {
        $secs = ['1h' => 3600, '24h' => 86400, '7d' => 7 * 86400, '30d' => 30 * 86400][$period] ?? 86400;
        $since = ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->modify("-{$secs} seconds")->format('Y-m-d H:i:s');
        if ($secs <= 86400) {
            $st = $this->pdo->prepare('SELECT ts AS t, cpu_pct AS cpu, mem_pct AS mem, disk_pct AS disk, running_jobs AS jobs, outbox_pending AS outbox FROM runtime_metrics WHERE connection_id = ? AND ts >= ? ORDER BY ts');
        } else {
            $st = $this->pdo->prepare('SELECT hour AS t, ROUND(cpu_sum / samples) AS cpu, ROUND(mem_sum / samples) AS mem, disk_max AS disk, jobs_max AS jobs, outbox_max AS outbox FROM runtime_metrics_hourly WHERE connection_id = ? AND hour >= ? ORDER BY hour');
        }
        $st->execute([$conn, $since]);
        $rows = $st->fetchAll();
        $n = count($rows);
        if ($n > 60) { // gleichmäßig ausdünnen
            $step = $n / 60;
            $out = [];
            for ($i = 0; $i < 60; $i++) {
                $out[] = $rows[(int) floor($i * $step)];
            }
            $rows = $out;
        }
        return array_map(static fn($r) => ['t' => (string) $r['t'], 'cpu' => $r['cpu'] === null ? null : (int) $r['cpu'], 'mem' => $r['mem'] === null ? null : (int) $r['mem'], 'disk' => $r['disk'] === null ? null : (int) $r['disk'], 'jobs' => (int) $r['jobs'], 'outbox' => (int) $r['outbox']], $rows);
    }
}
