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
