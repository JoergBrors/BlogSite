<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, EnrichmentRuns};
use BlogSite\Connect\AgentPush;
use BlogSite\Mcp\CatalogAdminTools;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Administratives Reenrichment (ADR-CATALOG-031, M2): Server-Teil. Nur synthetische Catalogs `tst-*` und eine eigene Test-Runtime (nie die echte Runtime). */
final class EnrichmentRunsTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private CatalogRepository $repo;
    private EnrichmentRuns $runs;
    private AgentPush $push;
    private int $conn = 0;
    private const AUTH = ['oid' => 'tst-admin', 'kind' => 'personal', 'scopes' => ['catalog:admin', 'catalog:review']];

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM enrichment_runs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 077.');
        }
        $this->t = new \DateTimeImmutable('2027-01-01 10:00:00', new \DateTimeZone('UTC'));
        $this->repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $this->runs = new EnrichmentRuns($this->pdo, fn() => $this->t);
        $this->push = new AgentPush($this->pdo, fn() => $this->t);
        $this->clean();
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['0test-enr-' . bin2hex(random_bytes(2))]);
        $this->conn = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO connect_runtime (connection_id, reported_at, agent_version, commands_supported, scheduler_state, outbox_pending, outbox_failed) VALUES (?, UTC_TIMESTAMP(), '0.2.9', 'enrichment.run,catalog.fetch', 'running', 0, 0)")->execute([$this->conn]);
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
        $d['id'] = 'tst-runs';
        $d['enrichment']['enabled'] = true;
        $d['sources'][0]['enabled'] = true;
        $this->repo->save($d, 'oid');
        $this->repo->setEnabled('tst-runs', true);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM enrichment_runs WHERE catalog_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM connect_commands WHERE connection_id IN (SELECT id FROM connect_connections WHERE name LIKE '0test-enr-%')");
        $this->pdo->exec("DELETE FROM connect_runtime WHERE connection_id IN (SELECT id FROM connect_connections WHERE name LIKE '0test-enr-%')");
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE '0test-enr-%'");
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-%'");
    }

    private function tools(): CatalogAdminTools
    {
        return new CatalogAdminTools($this->pdo, fn() => $this->t, static function (): void {
        });
    }

    public function testRequestQueuesCommandWithStrictParamsAndIsIdempotent(): void
    {
        $r = $this->runs->request('tst-runs', 'stale_only', ['rule' => 'heise-article'], 50, 'mcp:x', 'k1');
        $this->assertSame('queued', $r['state']);
        $this->assertFalse($r['reused']);
        $cmd = $this->pdo->query("SELECT kind, params FROM connect_commands WHERE connection_id = {$this->conn}")->fetch();
        $this->assertSame('enrichment.run', $cmd['kind']);
        $p = json_decode((string) $cmd['params'], true);
        $this->assertSame(['runId' => $r['runId'], 'catalog' => 'tst-runs', 'mode' => 'stale_only', 'scope' => ['rule' => 'heise-article'], 'limit' => 50], $p);
        $again = $this->runs->request('tst-runs', 'stale_only', ['rule' => 'heise-article'], 50, 'mcp:x', 'k1');
        $this->assertTrue($again['reused']);
        $this->assertSame($r['runId'], $again['runId']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM connect_commands WHERE connection_id = {$this->conn}")->fetchColumn());
        $this->expectException(\InvalidArgumentException::class); // zweiter, anderer Lauf für denselben Catalog
        $this->runs->request('tst-runs', 'full', [], 10, 'mcp:x');
    }

    public function testRejectsInvalidModeScopePrivateUnknownAndRuntimeWithoutCapability(): void
    {
        foreach ([['tst-runs', 'alles', []], ['tst-runs', 'full', ['rule' => 'Bad Rule']], ['tst-runs', 'full', ['x' => 'y']], ['nope-none', 'full', []]] as [$c, $m, $s]) {
            try {
                $this->runs->request($c, $m, $s, 10, 'mcp:x');
                $this->fail('muss abgelehnt werden: ' . $m);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // Echte DEV-Runtimes können inzwischen enrichment.run melden: die Fähigkeit wird nur innerhalb dieser Transaktion für alle entzogen und danach zurückgerollt.
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec("UPDATE connect_runtime SET commands_supported = 'catalog.fetch'");
            $this->expectExceptionMessage('enrichment.run');
            $this->runs->request('tst-runs', 'full', [], 10, 'mcp:x');
        } finally {
            $this->pdo->rollBack();
        }
    }

    public function testBudgetIsCappedAndAgentReportClosesRunOnlyOnceAndOnlyFromAssignedConnection(): void
    {
        $r = $this->runs->request('tst-runs', 'dry_run', [], 99999, 'mcp:x');
        $this->assertSame(['records' => 500], $r['budget']);
        $rep = ['runId' => $r['runId'], 'catalog' => 'tst-runs', 'state' => 'completed', 'counters' => ['selected' => 3, 'inScope' => 5, 'byReason' => ['stale_config' => 3, 'Bad Key!' => 1], 'dryRun' => true, 'evil' => 9, 'requests' => -4]];
        $this->assertFalse($this->push->catalogs($this->conn + 999, ['op' => 'enrich_run'] + $rep)['result']['accepted'], 'fremde Verbindung');
        $this->assertTrue($this->push->catalogs($this->conn, ['op' => 'enrich_run'] + $rep)['result']['accepted']);
        $this->assertSame('run_completed', $this->push->catalogs($this->conn, ['op' => 'enrich_run'] + $rep)['result']['reason'], 'nur einmal');
        $s = $this->runs->status($r['runId']);
        $this->assertSame('completed', $s['state']);
        $this->assertSame(['inScope' => 5, 'selected' => 3, 'byReason' => ['stale_config' => 3], 'dryRun' => true], $s['counters'], 'Unbekanntes und Negatives wird verworfen');
    }

    public function testCancelExpireAndRejectedCommandAreReportedHonestly(): void
    {
        $r = $this->runs->request('tst-runs', 'full', [], 10, 'mcp:x');
        $c = $this->runs->cancel($r['runId'], 'mcp:x');
        $this->assertTrue($c['cancelled']);
        $this->assertSame('cancelled', $c['state']);
        $this->assertFalse($this->push->catalogs($this->conn, ['op' => 'enrich_run', 'runId' => $r['runId'], 'catalog' => 'tst-runs', 'state' => 'completed', 'counters' => []])['result']['accepted']);
        $r2 = $this->runs->request('tst-runs', 'full', [], 10, 'mcp:x');
        $this->pdo->prepare("UPDATE connect_commands SET result_code = 'unsupported', status = 'acknowledged' WHERE id = (SELECT command_id FROM enrichment_runs WHERE id = ?)")->execute([$r2['runId']]);
        $s = $this->runs->status($r2['runId']);
        $this->assertSame('failed', $s['state']);
        $this->assertSame('command_unsupported', $s['counters']['code']);
        $r3 = $this->runs->request('tst-runs', 'full', [], 10, 'mcp:x');
        $later = new EnrichmentRuns($this->pdo, fn() => $this->t->modify('+2 days'));
        $this->assertSame('expired', $later->status($r3['runId'])['state']);
    }

    public function testMcpToolsPlanRunStatusReportCancelAndNoOAuthWrites(): void
    {
        $plan = $this->tools()->run('enrichment_plan', ['key' => 'tst-runs', 'scope' => ['source' => 'heise-security']], self::AUTH);
        $this->assertSame('dry_run', $plan['mode']);
        $this->assertArrayHasKey('server', $plan);
        $rep = $this->tools()->run('enrichment_run_report', ['runId' => $plan['runId']], self::AUTH);
        $this->assertSame('PENDING', $rep['verdict']);
        $this->assertArrayHasKey('counters', $rep['unknown']);
        $this->push->catalogs($this->conn, ['op' => 'enrich_run', 'runId' => $plan['runId'], 'catalog' => 'tst-runs', 'state' => 'completed', 'counters' => ['selected' => 0, 'dryRun' => true]]);
        $this->assertSame('PLAN', $this->tools()->run('enrichment_run_report', ['runId' => $plan['runId']], self::AUTH)['verdict']);
        $list = $this->tools()->run('enrichment_run_status', ['key' => 'tst-runs'], self::AUTH);
        $this->assertCount(1, $list['runs']);
        $run = $this->tools()->run('enrichment_request_run', ['key' => 'tst-runs', 'mode' => 'stale_only'], self::AUTH);
        $this->assertSame('cancelled', $this->tools()->run('enrichment_cancel', ['runId' => $run['runId']], self::AUTH)['state']);
        foreach (['enrichment_plan' => ['key' => 'tst-runs'], 'enrichment_request_run' => ['key' => 'tst-runs', 'mode' => 'full'], 'enrichment_cancel' => ['runId' => $run['runId']]] as $tool => $args) {
            try {
                $this->tools()->run($tool, $args, ['oid' => 'c', 'kind' => 'oauth', 'scopes' => ['catalog:admin']]);
                $this->fail($tool . ' darf nicht über OAuth-Clients gehen');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
