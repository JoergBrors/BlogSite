<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Connect\ConfigService;
use BlogSite\Mcp\{McpServer, ResearchAdminTools};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Admin-MCP für KI-Recherchen (ADR-RESEARCH-010): Lesen, Hinweis auf abgeschnittenen Text, Einstellungen mit Versionskontrolle, feste Grenzen. */
final class ResearchAdminToolsTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private ResearchAdminTools $tools;
    /** @var list<array<int,?string>> */
    private array $audit = [];
    private const KEY = 'tst-ra-comp';
    private const SLUG = 'tst-ra-artikel';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM workloads LIMIT 1');
            $this->pdo->query('SELECT 1 FROM articles LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        $this->t = new \DateTimeImmutable('2026-12-29 10:00:00', new \DateTimeZone('UTC'));
        $this->tools = new ResearchAdminTools($this->pdo, fn() => $this->t, function (...$a): void {
            $this->audit[] = $a;
        });
        $this->clean();
        (new ConfigService($this->pdo, fn() => $this->t))->saveWorkload(self::KEY, 'custom', 'Test-Recherche', [
            'name' => 'Test-Recherche', 'task' => 'Aufgabe', 'instructions' => 'GEHEIMER ANWEISUNGSTEXT', 'provider' => 'mock', 'review' => true, 'component' => 'research',
            'catalogs' => ['blogsite.security-radar'], 'schedule' => ['kind' => 'manual'], 'research' => ['articleMode' => 'update', 'asResearch' => true, 'depth' => 'deep', 'budgetEur' => 1.0],
        ], 'admin');
        $this->article("# Titel\n\nEin vollständiger Absatz.\n\nQuellen- und Lizenzhinweise\n\n- NVD\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM workloads WHERE workload_key = '" . self::KEY . "'");
        $this->pdo->exec("DELETE FROM articles WHERE slug = '" . self::SLUG . "'");
    }

    private function article(string $md): void
    {
        $this->pdo->exec("DELETE FROM articles WHERE slug = '" . self::SLUG . "'");
        $this->pdo->prepare("INSERT INTO articles (slug, lang, kind, title, summary, category, body_md, body_html, body_text, ai_assisted, status, published_at, is_test_data) VALUES (?, 'de', 'research', 'Testartikel', 'Kurz', 'Test', ?, '', ?, 1, 'published', ?, 1)")
            ->execute([self::SLUG, $md, $md, $this->t->format('Y-m-d H:i:s')]);
    }

    /** @return array<string,mixed> */
    private function personal(): array
    {
        return ['oid' => 'test-oid-ra', 'kind' => 'personal', 'scopes' => ['catalog:admin']];
    }

    public function testListAndReadArticleWithPaging(): void
    {
        $l = $this->tools->run('research_admin_list_articles', ['query' => 'Testartikel', 'limit' => 5], $this->personal());
        self::assertContains(self::SLUG, array_column($l['articles'], 'slug'));
        $long = "# Lang\n\n" . str_repeat("Satz eins. ", 3000) . "\n";
        $this->article($long);
        $g = $this->tools->run('research_admin_get_article', ['slug' => self::SLUG, 'limit' => 1000], $this->personal());
        self::assertSame(1000, mb_strlen($g['markdown']));
        self::assertSame(mb_strlen($long), $g['length']);
        self::assertSame(1000, $g['nextOffset']);
        $g2 = $this->tools->run('research_admin_get_article', ['slug' => self::SLUG, 'offset' => 1000, 'limit' => 40000], $this->personal());
        self::assertNull($g2['nextOffset'], 'letzte Seite');
        self::assertSame(mb_substr($long, 1000), $g2['markdown']);
    }

    public function testDraftsAndMissingArticlesAreNeverReadable(): void
    {
        $this->pdo->exec("UPDATE articles SET status = 'in_review' WHERE slug = '" . self::SLUG . "'");
        $this->expectException(\InvalidArgumentException::class);
        $this->tools->run('research_admin_get_article', ['slug' => self::SLUG], $this->personal());
    }

    public function testSuspectedTruncationHeuristic(): void
    {
        self::assertSame([], ResearchAdminTools::suspectedTruncation("# T\n\nVollständig.\n\nQuellen- und Lizenzhinweise\n\n- NVD"));
        self::assertNotSame([], ResearchAdminTools::suspectedTruncation("# T\n\nLaut Referenz wird die Erweiterung bei der ersten Ausführung eines `az comm"));
        self::assertContains('offener Codeblock', ResearchAdminTools::suspectedTruncation("# T\n\n```bash\naz comm"));
        self::assertContains('endet ohne Satzzeichen', ResearchAdminTools::suspectedTruncation("# T\n\nDer Satz bricht mitten im Wo"));
        self::assertSame([], ResearchAdminTools::suspectedTruncation("# T\n\n- Liste\n- Ende der Liste\n"), 'Listenende ist kein Abbruch');
        $this->article("# T\n\nDer Satz bricht mitten im Wo\n\nQuellen- und Lizenzhinweise\n\n- NVD\n");
        $g = $this->tools->run('research_admin_get_article', ['slug' => self::SLUG], $this->personal());
        self::assertTrue($g['suspectedTruncation'], 'Hinweisblock am Ende täuscht keinen vollständigen Text vor');
    }

    public function testGetComponentHidesInstructionsAndCredentials(): void
    {
        $c = $this->tools->run('research_admin_get_component', ['component' => self::KEY], $this->personal());
        self::assertSame(1, $c['version']);
        self::assertSame('deep', $c['research']['depth']);
        self::assertSame('update', $c['research']['articleMode']);
        self::assertStringNotContainsString('GEHEIMER', json_encode($c));
        self::assertSame(ResearchAdminTools::PATCHABLE, $c['editable']);
    }

    public function testUpdateCreatesNewVersionWithAuditAndKeepsEverythingElse(): void
    {
        $r = $this->tools->run('research_admin_update_component', ['component' => self::KEY, 'baseVersion' => 1, 'research' => ['depth' => 'detail', 'budgetEur' => 2.5, 'slugTemplate' => '{komponente}-{jahr}']], $this->personal());
        self::assertSame(2, $r['version']);
        self::assertSame(['from' => 'deep', 'to' => 'detail'], $r['changed']['depth']);
        self::assertSame('mcp.write.research_admin_update_component', $this->audit[0][0]);
        $c = $this->tools->run('research_admin_get_component', ['component' => self::KEY], $this->personal());
        self::assertSame(['detail', 2.5, 'update', true, '{komponente}-{jahr}'], [$c['research']['depth'], $c['research']['budgetEur'], $c['research']['articleMode'], $c['research']['asResearch'], $c['research']['slugTemplate']], 'nicht Genanntes bleibt');
        $def = json_decode((string) $this->pdo->query("SELECT v.definition FROM workload_versions v JOIN workloads w ON w.id = v.workload_id WHERE w.workload_key = '" . self::KEY . "' AND v.version_no = 2")->fetchColumn(), true);
        self::assertSame('GEHEIMER ANWEISUNGSTEXT', $def['instructions']);
        self::assertSame(['blogsite.security-radar'], $def['catalogs']);
        self::assertSame('mock', $def['provider']);
    }

    public function testVersionConflictLimitsAndForbiddenFields(): void
    {
        $this->tools->run('research_admin_update_component', ['component' => self::KEY, 'baseVersion' => 1, 'research' => ['depth' => 'quick']], $this->personal());
        $bad = [
            [['component' => self::KEY, 'baseVersion' => 1, 'research' => ['depth' => 'deep']], 'Konflikt'],
            [['component' => self::KEY, 'baseVersion' => 2, 'research' => ['budgetEur' => 50]], 'höchstens'],
            [['component' => self::KEY, 'baseVersion' => 2, 'research' => ['provider' => 'openai']], 'Nicht änderbar'],
            [['component' => self::KEY, 'baseVersion' => 2, 'research' => ['instructions' => 'x']], 'Nicht änderbar'],
            [['component' => self::KEY, 'baseVersion' => 2, 'research' => ['depth' => 'extrem']], 'research.depth'],
            [['component' => self::KEY, 'baseVersion' => 2, 'research' => []], 'mindestens'],
            [['component' => self::KEY, 'baseVersion' => 2, 'research' => ['webSearch' => true]], 'KI-Websuche gibt es nur'], // Serverregel gilt auch über MCP (Anbieter mock)
            [['component' => self::KEY, 'baseVersion' => 2, 'research' => ['slugTemplate' => '{titel}']], 'slugTemplate'], // bei „aktualisieren“ muss die Adresse stabil bleiben
            [['component' => 'tst-ra-gibtsnicht', 'baseVersion' => 1, 'research' => ['depth' => 'deep']], 'nicht gefunden'],
        ];
        foreach ($bad as [$args, $msg]) {
            try {
                $this->tools->run('research_admin_update_component', $args, $this->personal());
                self::fail('erwartet: ' . $msg);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($msg, $e->getMessage());
            }
        }
        self::assertCount(1, $this->audit, 'nur die erfolgreiche Änderung wird auditiert');
        self::assertSame(2, (int) $this->pdo->query("SELECT current_version FROM workloads WHERE workload_key = '" . self::KEY . "'")->fetchColumn(), 'abgelehnte Änderungen erzeugen keine Version');
    }

    public function testOnlyResearchComponentsAndOnlyPersonalTokensWrite(): void
    {
        (new ConfigService($this->pdo, fn() => $this->t))->saveWorkload('tst-ra-other', 'custom', 'Andere', ['name' => 'Andere', 'task' => 'T', 'instructions' => 'I', 'provider' => 'mock', 'review' => true, 'schedule' => ['kind' => 'manual']], 'admin');
        try {
            $this->tools->run('research_admin_get_component', ['component' => 'tst-ra-other'], $this->personal());
            self::fail('Nicht-Recherche-Komponente darf nicht gelesen werden');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('nicht gefunden', $e->getMessage());
        } finally {
            $this->pdo->exec("DELETE FROM workloads WHERE workload_key = 'tst-ra-other'");
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->tools->run('research_admin_update_component', ['component' => self::KEY, 'baseVersion' => 1, 'research' => ['depth' => 'quick']], ['oid' => 'x', 'kind' => 'oauth', 'scopes' => ['catalog:admin']]);
    }

    public function testToolsRegisteredWithAdminScopeAndOAuthNeverGetsIt(): void
    {
        foreach (['research_admin_list_articles', 'research_admin_get_article', 'research_admin_get_component', 'research_admin_update_component'] as $n) {
            self::assertSame('catalog:admin', McpServer::catalog()[$n][2], $n);
        }
        self::assertNotContains('catalog:admin', \BlogSite\Mcp\Tokens::oauthScopes());
    }

    public function testViaJsonRpcSchemaScopeAndGrant(): void
    {
        $granted = true;
        $srv = new McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => $this->t), function () use (&$granted): bool { return $granted; }, fn() => null, null, null, function (...$a): void {
            $this->audit[] = $a;
        });
        $call = fn(string $tool, array $args, array $scopes = ['catalog:admin'], string $kind = 'personal') => $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]), ['scopes' => $scopes, 'oid' => 'test-oid-ra', 'kind' => $kind])[1];
        $ok = $call('research_admin_update_component', ['component' => self::KEY, 'baseVersion' => 1, 'research' => ['depth' => 'standard', 'deepLinks' => true, 'budgetEur' => 3]]);
        self::assertFalse($ok['result']['isError'], json_encode($ok));
        self::assertSame(2, $ok['result']['structuredContent']['version']);
        self::assertArrayHasKey('error', $call('research_admin_update_component', ['component' => self::KEY, 'baseVersion' => 2, 'research' => ['depth' => 'quick', 'unbekannt' => 1]]), 'Zusatzfeld im Objekt wird vom Schema abgelehnt');
        self::assertArrayHasKey('error', $call('research_admin_update_component', ['component' => 'GROSS!', 'baseVersion' => 2, 'research' => ['depth' => 'quick']]), 'Kennung nach Muster');
        self::assertArrayHasKey('error', $call('research_admin_get_component', ['component' => self::KEY], ['articles:read']), 'ohne Scope catalog:admin');
        self::assertTrue($call('research_admin_update_component', ['component' => self::KEY, 'baseVersion' => 2, 'research' => ['depth' => 'quick']], ['catalog:admin'], 'oauth')['result']['isError'], 'OAuth-Token darf nicht schreiben');
        $granted = false;
        self::assertArrayHasKey('error', $call('research_admin_get_component', ['component' => self::KEY]), 'ohne Freigabe der Plattform-Seite (Standard aus)');
        $list = $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']), ['scopes' => ['catalog:admin'], 'oid' => 'x', 'kind' => 'personal'])[1]['result']['tools'];
        self::assertSame([], $list, 'nicht freigegebene Werkzeuge erscheinen nicht in der Liste');
    }
}
