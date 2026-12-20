<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Connect\ConfigService;
use BlogSite\Db;
use BlogSite\Env;
use PHPUnit\Framework\TestCase;

/** Kosten gemessen/unbekannt/geschätzt, Duplizieren und Archivieren (ADR-UX-003/-004). Synthetische Daten. */
final class CostHistoryTest extends TestCase
{
    private \PDO $pdo;
    private ConfigService $cfg;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT archived_at FROM workloads LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 024.');
        }
        $this->cfg = new ConfigService($this->pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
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
        $this->pdo->exec("DELETE FROM agents WHERE agent_key LIKE 'tst-ch-%'");
        $this->pdo->exec("DELETE FROM workloads WHERE workload_key LIKE 'tst-ch-%'");
    }

    private function def(): array
    {
        return ['name' => 'X', 'task' => 't', 'instructions' => 'i', 'provider' => 'mock', 'review' => true, 'recipients' => ['age1' . str_repeat('q', 58)], 'schedule' => ['kind' => 'manual']];
    }

    public function testCostSummaryKeepsMeasuredUnknownAndEstimatedApart(): void
    {
        $this->pdo->exec("INSERT INTO agents (agent_key, enabled, current_version, created_at, local_key) VALUES ('tst-ch-a', 1, 1, NOW(), 'tst-ch-a')");
        $id = (int) $this->pdo->lastInsertId();
        $ins = $this->pdo->prepare("INSERT INTO agent_jobs (agent_id, config_version, idempotency_key, trigger_kind, state, available_at, cost_cents, created_at) VALUES (?,?,?,?, 'succeeded', NOW(), ?, NOW())");
        foreach ([[10, 'k1'], [30, 'k2'], [null, 'k3'], [null, 'k4']] as [$c, $k]) {
            $ins->execute([$id, 1, hash('sha256', 'tst-ch' . $k), 'manual', $c]);
        }
        $s = $this->cfg->costSummary('tst-ch-a', '', '2000-01-01 00:00:00');
        self::assertSame(40, $s['known']);
        self::assertSame(2, $s['unknown']);
        self::assertSame(40, $s['estimated'], 'Durchschnitt 20 × 2 unbekannte Läufe');
        self::assertSame(4, $s['runs']);
        $none = $this->cfg->costSummary('tst-ch-gibt-es-nicht', '', '2000-01-01 00:00:00');
        self::assertNull($none['estimated']);
        self::assertSame(0, $none['known']);
        self::assertCount(4, $this->cfg->history('tst-ch-a')['jobs']);
    }

    public function testDuplicateAndArchive(): void
    {
        $this->cfg->saveWorkload('tst-ch-w1', 'research', 'Original', $this->def(), 'test');
        $r = $this->cfg->duplicate('tst-ch-w1', 'tst-ch-w2', 'test');
        self::assertTrue($r['created']);
        self::assertSame('Kopie von Original', $this->cfg->workload('tst-ch-w2')['w']['name']);
        try {
            $this->cfg->duplicate('tst-ch-w1', 'tst-ch-w2', 'test');
            self::fail('doppelte Kennung muss abgelehnt werden');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        $wid = (int) $this->cfg->workload('tst-ch-w1')['w']['id'];
        $this->cfg->archive($wid);
        $active = array_column($this->cfg->listWorkloads(), 'workload_key');
        $arch = array_column($this->cfg->listWorkloads(true), 'workload_key');
        self::assertNotContains('tst-ch-w1', $active);
        self::assertContains('tst-ch-w1', $arch);
        self::assertContains('tst-ch-w2', $active);
        $this->cfg->unarchive($wid);
        self::assertContains('tst-ch-w1', array_column($this->cfg->listWorkloads(), 'workload_key'));
    }
}
