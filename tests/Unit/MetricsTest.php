<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Connect\Metrics;
use BlogSite\Db;
use BlogSite\Env;
use PHPUnit\Framework\TestCase;

final class MetricsTest extends TestCase
{
    private \PDO $pdo;
    private int $conn = 987654;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM runtime_metrics LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 023.');
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->prepare('DELETE FROM runtime_metrics WHERE connection_id = ?')->execute([$this->conn]);
        $this->pdo->prepare('DELETE FROM runtime_metrics_hourly WHERE connection_id = ?')->execute([$this->conn]);
    }

    public function testRecordsOnlyTechnicalNumbersOncePerMinuteAndIgnoresGarbage(): void
    {
        $t = new \DateTimeImmutable('2026-12-20 10:15:30', new \DateTimeZone('UTC'));
        $m = new Metrics($this->pdo, static function () use (&$t) { return $t; });
        $m->record($this->conn, 'kein array', 0, 0);
        $m->record($this->conn, ['cpu_pct' => 40, 'mem_pct' => 55, 'disk_pct' => 'viel', 'running_jobs' => 2, 'prompt' => 'geheim'], 3, 1);
        $m->record($this->conn, ['cpu_pct' => 99, 'mem_pct' => 99], 0, 0); // gleiche Minute: ignoriert
        $t = $t->modify('+1 minute');
        $m->record($this->conn, ['cpu_pct' => 60, 'mem_pct' => 45, 'disk_pct' => 70], 0, 0);
        $rows = $this->pdo->query('SELECT * FROM runtime_metrics WHERE connection_id = ' . $this->conn . ' ORDER BY ts')->fetchAll();
        self::assertCount(2, $rows);
        self::assertSame(40, (int) $rows[0]['cpu_pct']);
        self::assertNull($rows[0]['disk_pct'], 'ungültiger Wert bleibt „nicht verfügbar“, nie 0');
        self::assertSame(3, (int) $rows[0]['outbox_pending']);
        $h = $this->pdo->query('SELECT * FROM runtime_metrics_hourly WHERE connection_id = ' . $this->conn)->fetchAll();
        self::assertCount(1, $h);
        self::assertSame(2, (int) $h[0]['samples']);
        self::assertSame(100, (int) $h[0]['cpu_sum']);
        self::assertSame(60, (int) $h[0]['cpu_max']);
        self::assertStringNotContainsString('geheim', json_encode($rows));
    }

    public function testSeriesAndPrune(): void
    {
        $t = new \DateTimeImmutable('2026-12-20 10:00:00', new \DateTimeZone('UTC'));
        $m = new Metrics($this->pdo, static function () use (&$t) { return $t; });
        for ($i = 0; $i < 90; $i++) {
            $m->record($this->conn, ['cpu_pct' => $i % 100], 0, 0);
            $t = $t->modify('+1 minute');
        }
        $s = $m->series($this->conn, '24h');
        self::assertLessThanOrEqual(60, count($s));
        self::assertNotEmpty($s);
        // Rohwerte älter als 7 Tage werden entfernt
        $t = $t->modify('+8 days');
        $m->prune();
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM runtime_metrics WHERE connection_id = ' . $this->conn)->fetchColumn());
        self::assertGreaterThan(0, (int) $this->pdo->query('SELECT COUNT(*) FROM runtime_metrics_hourly WHERE connection_id = ' . $this->conn)->fetchColumn());
    }
}
