<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Mcp\{AdapterExecTools, McpServer, Profiles};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ADR-PLATFORM-013: ausführende Adapter-Werkzeuge (Scope adapter:test): nur persönliches Token, nur Befehl, nie ohne Ergebnis PASS. */
final class AdapterExecToolsTest extends TestCase
{
    private \PDO $pdo;
    private int $conn = 0;
    private const OID = 'tst-adx-admin';
    private array $audit = [];

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM connect_commands LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        $this->clean();
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['0test-adx-' . bin2hex(random_bytes(2))]);
        $this->conn = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO connect_runtime (connection_id, reported_at, agent_version, commands_supported, scheduler_state, outbox_pending, outbox_failed) VALUES (?, UTC_TIMESTAMP(), '0.2.8', 'adapter.test,engineering.run', 'running', 0, 0)")->execute([$this->conn]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM connect_commands WHERE created_by = '" . self::OID . "'");
        $this->pdo->exec("DELETE FROM connect_runtime WHERE connection_id IN (SELECT id FROM connect_connections WHERE name LIKE '0test-adx-%')");
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE '0test-adx-%'");
    }

    private function tools(): AdapterExecTools
    {
        return new AdapterExecTools($this->pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')), function (...$a): void {
            $this->audit[] = $a;
        });
    }

    private const AUTH = ['kind' => 'personal', 'oid' => self::OID];

    public function testSuiteTestIsQueuedAsFixtureCommandForTheChosenRuntimeOnly(): void
    {
        $r = $this->tools()->run('adapter_test_suite', ['suite' => 'transport-faults', 'runtime' => $this->conn], self::AUTH);
        self::assertSame('queued', $r['state']);
        self::assertSame('fixture', $r['mode']);
        $row = $this->pdo->query("SELECT kind, connection_id, params FROM connect_commands WHERE id = '" . $r['executionId'] . "'")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('adapter.test', $row['kind']);
        self::assertSame($this->conn, (int) $row['connection_id']);
        self::assertSame(['suite' => 'transport-faults'], json_decode((string) $row['params'], true));
        self::assertCount(1, $this->audit);
    }

    public function testStatusWithoutResultIsNeverPassAndReportShowsAgentReceipt(): void
    {
        $id = $this->tools()->run('adapter_test', ['adapterId' => 'http.transport', 'runtime' => $this->conn], self::AUTH)['executionId'];
        $s = $this->tools()->run('adapter_test_status', ['executionId' => $id], self::AUTH);
        self::assertSame('UNKNOWN', $s['overall']);
        $data = json_encode(['x' => 'abc', 's' => 'transport-faults', 'sv' => '1.0.0', 'o' => 'FAIL', 'c' => ['PASS' => 13, 'FAIL' => 1], 'ms' => 40, 'm' => 'fixture', 'b' => 'abc1234', 'v' => '0.2.8', 'f' => ['dns-failure:expectation_mismatch'], 'k' => []]);
        $this->pdo->prepare("UPDATE connect_commands SET status = 'acknowledged', acked_at = UTC_TIMESTAMP(), result_code = 'ok', result_data = ? WHERE id = ?")->execute([$data, $id]);
        $r = $this->tools()->run('adapter_test_report', ['executionId' => $id], self::AUTH);
        self::assertSame('done', $r['state']);
        self::assertSame('FAIL', $r['overall']);
        self::assertSame(['dns-failure:expectation_mismatch'], $r['report']['failed']);
        $this->pdo->prepare("UPDATE connect_commands SET result_code = 'unknown_suite', result_data = NULL WHERE id = ?")->execute([$id]);
        self::assertSame('FAIL', $this->tools()->run('adapter_test_status', ['executionId' => $id], self::AUTH)['overall'], 'abgelehnter Test ist nie PASS');
    }

    public function testCompareAndRegressionListUseOnlyOwnReceiptsAndFlagNewFailures(): void
    {
        $mk = function (array $failed, string $overall): string {
            $id = $this->tools()->run('adapter_test_suite', ['suite' => 'transport-faults', 'runtime' => $this->conn], self::AUTH)['executionId'];
            $this->pdo->prepare("UPDATE connect_commands SET status = 'acknowledged', acked_at = UTC_TIMESTAMP(), result_code = 'ok', result_data = ? WHERE id = ?")->execute([json_encode(['x' => 'e', 's' => 'transport-faults', 'sv' => '1.0.0', 'o' => $overall, 'c' => ['PASS' => 13 - count($failed), 'FAIL' => count($failed)], 'ms' => 5, 'b' => 'abc', 'v' => '0.2.8', 'f' => $failed, 'k' => []]), $id]);
            return $id;
        };
        $a = $mk([], 'PASS');
        usleep(1100000);
        $b = $mk(['dns-failure:expectation_mismatch'], 'FAIL');
        $c = $this->tools()->run('adapter_compare', ['fromExecutionId' => $a, 'toExecutionId' => $b], self::AUTH);
        self::assertTrue($c['comparable']);
        self::assertTrue($c['regression']);
        self::assertSame(['dns-failure:expectation_mismatch'], $c['newFailures']);
        $open = $this->tools()->run('adapter_test_suite', ['suite' => 'transport-faults', 'runtime' => $this->conn], self::AUTH)['executionId'];
        self::assertFalse($this->tools()->run('adapter_compare', ['fromExecutionId' => $a, 'toExecutionId' => $open], self::AUTH)['comparable'], 'ohne Quittung kein Vergleich');
        $list = $this->tools()->run('adapter_regression_list', ['limit' => 10], self::AUTH)['executions'];
        self::assertCount(3, $list);
        $byId = array_column($list, null, 'executionId');
        self::assertSame('UNKNOWN', $byId[$open]['overall'], 'offen ⇒ nie PASS');
        self::assertSame(['dns-failure:expectation_mismatch'], $byId[$b]['newFailuresVsPrevious']);
        self::assertSame([], $this->tools()->run('adapter_regression_list', [], ['kind' => 'personal', 'oid' => 'tst-adx-other'])['executions']);
    }

    /** Regression P0 „Adapter MCP Discovery“: tools/list, mcp_diagnose und Profil müssen dieselben Adapter-Werkzeuge nennen. */
    public function testToolsListDiagnoseAndProfilesAgree(): void
    {
        $srv = new McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))), fn() => true, fn() => null);
        $diag = new \BlogSite\Mcp\Diagnostics($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')), 'https://blog.example');
        $adapter = array_merge(\BlogSite\Mcp\AdapterTools::TOOLS, AdapterExecTools::TOOLS);
        foreach (['catalog_engineer' => ['articles:read', 'engineering:propose'], 'adapter_engineer' => ['articles:read', 'engineering:propose', 'adapter:test']] as $profile => $scopes) {
            $listed = array_column($srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']), ['scopes' => $scopes, 'oid' => 'x', 'kind' => 'personal'])[1]['result']['tools'], 'name');
            $d = $diag->forAuth(['oid' => 'x', 'scopes' => $scopes, 'client_id' => null, 'kind' => 'personal'], $scopes, $profile, static fn() => true);
            $ready = array_keys(array_filter($d['adapterTools'], static fn($t) => $t['state'] === 'READY'));
            self::assertSame(array_values(array_intersect($adapter, $listed)), array_values(array_intersect($adapter, $ready)), "$profile: tools/list = Diagnose");
            self::assertSame($ready, array_values(array_intersect($ready, \BlogSite\Mcp\Profiles::toolsOf($profile))), "$profile: Profil enthält alle nutzbaren");
        }
        // Lesende Adapter-Werkzeuge mit Engineering-Scope, Ausführung nur mit adapter:test
        $eng = $diag->forAuth(['oid' => 'x', 'scopes' => ['articles:read', 'engineering:propose'], 'client_id' => null, 'kind' => 'personal'], ['articles:read', 'engineering:propose'], 'catalog_engineer', static fn() => true)['adapterTools'];
        self::assertSame('READY', $eng['adapter_list']['state']);
        self::assertSame('SCOPE_MISSING', $eng['adapter_test_suite']['state']);
        self::assertSame('adapter:test', $eng['adapter_test_suite']['requiredScope']);
        $off = $diag->forAuth(['oid' => 'x', 'scopes' => ['articles:read', 'engineering:propose'], 'client_id' => null, 'kind' => 'personal'], ['articles:read', 'engineering:propose'], 'catalog_engineer', static fn(string $t) => $t !== 'adapter_health')['adapterTools'];
        self::assertSame('TOOL_DISABLED', $off['adapter_health']['state']);
        self::assertContains('adapter:test', \BlogSite\Mcp\Profiles::get('adapter_engineer')['scopes']);
        self::assertSame(['personal'], \BlogSite\Mcp\Profiles::get('adapter_engineer')['auth'], 'nie über OAuth');
    }

    public function testOnlyPersonalTokensOwnResultsAndValidInput(): void
    {
        $this->expectExceptionMessage('not_authorized');
        try {
            $this->tools()->run('adapter_test_suite', ['suite' => 'transport-faults'], ['kind' => 'access', 'oid' => self::OID, 'client_id' => 'x']);
        } finally {
            $id = $this->tools()->run('adapter_test_suite', ['suite' => 'transport-faults', 'runtime' => $this->conn], self::AUTH)['executionId'];
            try {
                $this->tools()->run('adapter_test_status', ['executionId' => $id], ['kind' => 'personal', 'oid' => 'tst-adx-other']);
                self::fail('fremder Auftrag');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('nicht gefunden', $e->getMessage());
            }
            try {
                $this->tools()->run('adapter_test_suite', ['suite' => '../x'], self::AUTH);
                self::fail('ungültig');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('ungültig', $e->getMessage());
            }
        }
    }

    public function testScopeIsPersonalOnlyPrivilegedAndRuntimeWithoutCommandIsRefused(): void
    {
        self::assertContains('adapter:test', Profiles::PERSONAL_ONLY);
        self::assertContains('adapter:test', Profiles::PRIVILEGED);
        foreach (AdapterExecTools::TOOLS as $t) {
            self::assertSame('adapter:test', McpServer::catalog()[$t][2]);
        }
        $this->pdo->prepare("UPDATE connect_runtime SET commands_supported = 'engineering.run' WHERE connection_id = ?")->execute([$this->conn]);
        $this->expectExceptionMessage('no_runtime');
        $this->tools()->run('adapter_test_suite', ['suite' => 'transport-faults', 'runtime' => $this->conn], self::AUTH);
    }
}
