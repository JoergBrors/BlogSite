<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Agents\{McpServers, Registry};
use PHPUnit\Framework\TestCase;

final class McpTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM mcp_servers LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema (Migration 006) verfügbar.');
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        $this->pdo?->exec("DELETE FROM agents WHERE agent_key LIKE 'test-%'");
        $this->pdo?->exec("DELETE FROM mcp_servers WHERE name LIKE 'test-%'");
    }

    private function mcp(): McpServers
    {
        return new McpServers($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    private function def(array $mcp): string
    {
        return json_encode(['provider' => 'mock', 'model' => 'm', 'instructions_ref' => 'a.md', 'recipients' => ['age1' . str_repeat('q', 58)], 'schedule' => ['kind' => 'manual'], 'mcp_servers' => $mcp]);
    }

    public function testValidationRejectsUnsafeUrlsNamesAndEmptyToolLists(): void
    {
        $ok = McpServers::validate('test-ok', 'https://mcp.example.org/v1', 'Suche', 'search, fetch_page');
        $this->assertSame(['search', 'fetch_page'], $ok['tools']);
        foreach (['http://mcp.example.org', 'https://127.0.0.1/x', 'https://[::1]/', 'https://localhost/', 'https://intranet.corp/', 'https://u:p@mcp.example.org', 'https://mcp.example.org:8443',
            'https://mcp.example.org/?k=v', 'https://mcp.example.org/#x', 'https://mcp.example.org/../x', 'ftp://mcp.example.org', 'https://10.0.0.5/', 'https://169.254.169.254/latest', 'javascript:alert(1)', 'https://mcp.example.org//x', 'https://exa mple.org'] as $bad) {
            try {
                McpServers::validate('test-x', $bad, '', 'a');
                $this->fail("akzeptiert: {$bad}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([['Bad Name', 'a'], ['x', 'a'], ['test-x', ''], ['test-x', '*'], ['test-x', 'a b'], ['test-x', '../x']] as [$n, $t]) {
            try {
                McpServers::validate($n, 'https://mcp.example.org', '', $t);
                $this->fail("akzeptiert: {$n}/{$t}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        McpServers::validate('test-x', 'https://mcp.example.org', '<script>', 'a');
    }

    public function testAgentsMayOnlyNameRegisteredActiveServers(): void
    {
        $reg = new Registry($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        try {
            $reg->save('test-mcp-a', $this->def(['test-unbekannt']), 'test-admin');
            $this->fail('unbekannter Server');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('nicht freigegeben', $e->getMessage());
        }
        $id = $this->mcp()->save('test-srv', 'https://mcp.example.org/v1', 'Test', 'search', 'test-admin');
        $reg->save('test-mcp-a', $this->def(['test-srv']), 'test-admin');
        $this->mcp()->setEnabled($id, false);
        $this->assertSame([], $this->mcp()->resolve(['test-srv']), 'deaktivierte Server werden nicht ausgeliefert');
        try {
            $reg->save('test-mcp-a', $this->def(['test-srv']), 'test-admin');
            $this->fail('deaktivierter Server');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->mcp()->setEnabled($id, true);
        $r = $this->mcp()->resolve(['test-srv', 'nicht-genannt']);
        $this->assertSame([['name' => 'test-srv', 'url' => 'https://mcp.example.org/v1', 'allowed_tools' => ['search']]], $r);
        $this->assertArrayNotHasKey('enabled', $r[0]);
    }

    public function testServerInUseCannotBeDeletedAndUpdateKeepsIdentity(): void
    {
        $id = $this->mcp()->save('test-srv2', 'https://mcp.example.org/v1', '', 'search', null);
        $reg = new Registry($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $reg->save('test-mcp-b', $this->def(['test-srv2']), null);
        try {
            $this->mcp()->delete($id);
            $this->fail('in Benutzung');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('test-mcp-b', $e->getMessage());
        }
        $this->assertSame($id, $this->mcp()->save('test-srv2', 'https://mcp.example.org/v2', '', 'search, fetch', null), 'Aktualisierung behält die ID');
        $this->assertSame(['search', 'fetch'], $this->mcp()->resolve(['test-srv2'])[0]['allowed_tools']);
        $this->pdo->exec("DELETE FROM agents WHERE agent_key = 'test-mcp-b'");
        $this->mcp()->delete($id);
        $this->assertSame([], $this->mcp()->resolve(['test-srv2']));
    }
}
