<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Connect\{AdapterCatalog, AgentPush};
use BlogSite\Mcp\AdapterTools;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ADR-PLATFORM-013: lesende Adapter-Sicht aus der Selbstauskunft der Runtimes (Validierung, Aktualität, nie „ready“ ohne Meldung). */
final class AdapterCatalogTest extends TestCase
{
    private \PDO $pdo;
    private int $conn = 0;
    private \DateTimeImmutable $t;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT adapters_json FROM connect_runtime LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 075.');
        }
        $this->t = new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC'));
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-adapters-%'");
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['test-adapters-' . bin2hex(random_bytes(2))]);
        $this->conn = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO connect_runtime (connection_id, reported_at, agent_version, scheduler_state) VALUES (?, ?, '0.2.7', 'running')")->execute([$this->conn, $this->t->format('Y-m-d H:i:s')]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec("DELETE FROM connect_runtime WHERE connection_id = " . $this->conn);
            $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-adapters-%'");
        }
    }

    private function snapshot(): array
    {
        return ['v' => 1, 'agent' => '0.2.7', 'build' => 'abc1234', 'engineRev' => 'e1', 'transportRev' => 't1', 'testKinds' => ['fixture', 'fault', 'böse!'], 'items' => [
            ['id' => 'http.transport', 'type' => 'transport', 'version' => 't1', 'supported' => true, 'health' => 'ready', 'binding' => 'available', 'kinds' => ['fixture', 'fault', 'unbekannt'], 'caps' => 4, 'extra' => 'verworfen'],
            ['id' => 'document.pdf', 'type' => 'document', 'version' => null, 'supported' => false, 'health' => 'unsupported', 'binding' => 'none', 'kinds' => [], 'caps' => 0],
            ['id' => 'enrichment.article_url', 'type' => 'enrichment', 'version' => '1', 'supported' => true, 'health' => 'ready', 'binding' => 'planned', 'kinds' => [], 'caps' => 1],
            ['id' => 'BÖSE ID', 'type' => 'x', 'supported' => true]]];
    }

    private function store(?string $json, string $at): void
    {
        $this->pdo->prepare('UPDATE connect_runtime SET adapters_json = ?, adapters_at = ? WHERE connection_id = ?')->execute([$json, $at, $this->conn]);
    }

    public function testAgentMessageIsValidatedStrictlyAndCompact(): void
    {
        $j = AgentPush::adapters($this->snapshot());
        self::assertNotNull($j);
        $d = json_decode((string) $j, true);
        self::assertCount(3, $d['items'], 'ungültige ID verworfen');
        self::assertSame(['fixture', 'fault'], $d['items'][0]['kinds'], 'unbekannte Testart verworfen');
        self::assertArrayNotHasKey('extra', $d['items'][0]);
        self::assertSame(['fixture', 'fault'], $d['testKinds']);
        self::assertNull(AgentPush::adapters('kaputt'));
        self::assertNull(AgentPush::adapters(['items' => []]));
        self::assertNull(AgentPush::adapters(['items' => [['id' => 'X Y']]]));
    }

    public function testNeverReadyWithoutCurrentReportAndStaleIsMarked(): void
    {
        $c = new AdapterCatalog($this->pdo, fn() => $this->t);
        $none = $c->health(['runtime' => $this->conn])['runtimes'][0];
        self::assertSame('unknown', $none['health']);
        self::assertStringContainsString('keine Adapter gemeldet', $none['meta']['note']);
        $this->store(AgentPush::adapters($this->snapshot()), '2026-12-31 09:00:00'); // 1 Stunde alt
        $old = $c->health(['runtime' => $this->conn])['runtimes'][0];
        self::assertSame('unknown', $old['health']);
        self::assertTrue($old['meta']['stale']);
        $this->store(AgentPush::adapters($this->snapshot()), '2026-12-31 09:59:00');
        $fresh = $c->health(['runtime' => $this->conn])['runtimes'][0];
        self::assertSame('ready', $fresh['health']);
        self::assertFalse($fresh['meta']['stale']);
        self::assertSame(['enrichment.article_url'], $fresh['notBound'], 'Adapter ohne Testanbindung sind sichtbar');
    }

    public function testListGetAndRuntimeInfoThroughTheReadOnlyToolsWithFilters(): void
    {
        $this->store(AgentPush::adapters($this->snapshot()), '2026-12-31 09:59:30');
        $tools = new AdapterTools($this->pdo, fn() => $this->t);
        $list = $tools->run('adapter_list', ['runtime' => $this->conn, 'supported' => false])['runtimes'][0];
        self::assertSame(['document.pdf'], array_column($list['adapters'], 'id'));
        $get = $tools->run('adapter_get', ['adapterId' => 'http.transport', 'runtime' => $this->conn])['runtimes'][0];
        self::assertSame('abc1234', $get['adapter']['build']);
        $info = $tools->run('adapter_runtime_info', ['runtime' => $this->conn])['runtimes'][0];
        self::assertSame(['e1', 't1', 'abc1234'], [$info['engineRev'], $info['transportRev'], $info['buildCommit']]);
        try {
            $tools->run('adapter_get', ['adapterId' => 'gibt-es-nicht', 'runtime' => $this->conn]);
            self::fail('unbekannter Adapter');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('adapter_unknown', $e->getMessage());
        }
        self::assertSame(['adapter_list', 'adapter_get', 'adapter_health', 'adapter_runtime_info'], AdapterTools::TOOLS);
    }

    public function testToolsAreReadOnlyScopedAndNotInPublicMcp(): void
    {
        foreach (AdapterTools::TOOLS as $t) {
            self::assertNotContains($t, \BlogSite\PublicMcp::TOOL_NAMES, $t);
            self::assertSame('Anreicherung lesen', \BlogSite\Mcp\Profiles::THEME_OF[$t]);
        }
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Mcp/AdapterTools.php');
        self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/', $src, 'keine Schreibzugriffe');
    }
}
