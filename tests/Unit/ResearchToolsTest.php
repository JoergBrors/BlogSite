<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Connect\ConfigService;
use BlogSite\Mcp\ResearchTools;
use PHPUnit\Framework\TestCase;

/** MCP-Anreicherung (ADR-RESEARCH-006): Komponenten lesen, Lauf folgt dem Artikel-Verhalten. Synthetische Daten. */
final class ResearchToolsTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM workloads LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        if ($this->pdo) {
            $this->pdo->exec("DELETE FROM workloads WHERE workload_key LIKE 'tst-%'");
            $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-rt-%'");
        }
    }

    public function testListAndRunFollowArticleMode(): void
    {
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $cfg = new ConfigService($this->pdo, $now);
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync,agent.result', 'x', NOW())")->execute(['test-rt-' . bin2hex(random_bytes(3))]);
        $conn = (int) $this->pdo->lastInsertId();
        $def = ['name' => 'T', 'task' => 'Aufgabe', 'instructions' => 'Anweisung', 'provider' => 'mock', 'review' => true, 'component' => 'research', 'catalogs' => ['blogsite.security-radar'], 'schedule' => ['kind' => 'manual'], 'research' => ['articleMode' => 'replace', 'asResearch' => true]];
        $w = $cfg->saveWorkload('tst-radar', 'custom', 'T', $def, 'admin');
        $cfg->assign((int) $w['id'], $conn);
        $t = new ResearchTools($this->pdo, $now);
        $c = $t->component('tst-radar');
        $this->assertNotNull($c);
        $this->assertSame('replace', $c['articleMode']);
        $this->assertSame('KI-Recherche', $c['target']);
        $this->assertSame('tst-radar', $c['articleSlug']);
        $r = $t->run('tst-radar', 'oid-1');
        $this->assertFalse($r['duplicate']);
        $this->assertStringContainsString('ersetzt', $r['note']);
        $this->assertTrue($t->run('tst-radar', 'oid-1')['duplicate']);
        $this->expectException(\InvalidArgumentException::class);
        $t->run('unbekannt', 'oid-1');
    }
}
