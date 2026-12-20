<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Agents\McpServers;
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

    public function testUpdateKeepsIdentityAndDisabledStateIsListed(): void
    {
        $id = $this->mcp()->save('test-srv2', 'https://mcp.example.org/v1', '', 'search', null);
        $this->assertSame($id, $this->mcp()->save('test-srv2', 'https://mcp.example.org/v2', '', 'search, fetch', null), 'Aktualisierung behält die ID');
        $this->mcp()->setEnabled($id, false);
        $row = array_values(array_filter($this->mcp()->all(), static fn($s) => $s['name'] === 'test-srv2'))[0];
        $this->assertFalse($row['enabled']);
        $this->assertSame(['search', 'fetch'], $row['tools']);
        $this->mcp()->delete($id);
        $this->assertSame([], array_filter($this->mcp()->all(), static fn($s) => $s['name'] === 'test-srv2'));
    }
}
