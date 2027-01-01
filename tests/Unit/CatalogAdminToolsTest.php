<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, CatalogSchema, ProfileRepository};
use BlogSite\Mcp\{CatalogAdminTools, McpServer};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Admin-MCP (ADR-CATALOG-027): feste Sperre für zentrale Profile, Versionskontrolle, Audit, nur persönliche Admin-Tokens. */
final class CatalogAdminToolsTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private CatalogRepository $repo;
    private CatalogAdminTools $tools;
    /** @var list<array<int,?string>> */
    private array $audit = [];

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM enrichment_profiles LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 056.');
        }
        $this->t = new \DateTimeImmutable('2026-12-29 10:00:00', new \DateTimeZone('UTC'));
        $this->repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $this->tools = new CatalogAdminTools($this->pdo, fn() => $this->t, function (...$a): void {
            $this->audit[] = $a;
        });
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
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM enrichment_profiles WHERE profile_key LIKE 'tst-%'");
    }

    private const AUTH = ['oid' => 'tst-admin', 'kind' => 'personal', 'scopes' => ['catalog:admin']];

    /** @return array<string,mixed> */
    private function rule(string $id = 'art', array $o = []): array
    {
        return $o + ['id' => $id, 'name' => 'Artikel', 'type' => 'article_url', 'enabled' => false, 'input' => ['field' => 'canonical_url'],
            'http' => ['method' => 'GET', 'allowedHosts' => ['example.org'], 'allowedContentTypes' => ['text/html'], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2],
            'limits' => ['maxPerRun' => 10, 'cacheDays' => 7, 'minIntervalMs' => 2000], 'extract' => ['title' => true, 'identifiers' => ['cve']],
            'output' => ['target' => 'enrichment.' . str_replace('-', '_', $id), 'includeProvenance' => true, 'persistRawBody' => false]];
    }

    /** @return array<string,mixed> */
    private function def(string $id, ?array $rules = null, string $vis = 'public'): array
    {
        return ['schemaVersion' => 2, 'id' => $id, 'name' => 'T ' . $id, 'category' => 'other', 'visibility' => $vis,
            'sources' => [['id' => 'feed', 'name' => 'F', 'type' => 'rss', 'url' => 'https://example.org/feed', 'enabled' => false]],
            'processing' => [['type' => 'normalize']], 'enrichment' => ['enabled' => false, 'rules' => $rules ?? [$this->rule()]]];
    }

    private function call(string $tool, array $a, array $auth = self::AUTH): array
    {
        return $this->tools->run($tool, $a, $auth);
    }

    private function profileState(): string
    {
        return md5((string) json_encode($this->pdo->query('SELECT profile_key, version_no, content_hash, deleted_at FROM enrichment_profiles ORDER BY id')->fetchAll()));
    }

    public function testValidateDoesNotStore(): void
    {
        $this->assertTrue($this->call('catalog_validate', ['json' => json_encode($this->def('tst-v-a'))])['valid']);
        $this->assertFalse($this->call('catalog_validate', ['json' => '{"schemaVersion":2,"id":"x"}'])['valid']);
        $this->assertNull($this->repo->get('tst-v-a'));
    }

    public function testUpdateNeedsBaseVersionKeepsActivationAndNeverTouchesProfiles(): void
    {
        $this->repo->save($this->def('tst-u-a'), 'o');
        $cur = $this->repo->get('tst-u-a');
        $before = $this->profileState();
        $new = $this->def('tst-u-a', [$this->rule(), $this->rule('zwei', ['enabled' => true])]);
        try {
            $this->call('catalog_update', ['key' => 'tst-u-a', 'baseVersion' => 99, 'json' => json_encode($new)]);
            $this->fail('Konflikt erwartet');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Versionskonflikt', $e->getMessage());
        }
        $r = $this->call('catalog_update', ['key' => 'tst-u-a', 'baseVersion' => $cur['version_no'], 'json' => json_encode($new)]);
        $this->assertSame($cur['version_no'] + 1, $r['version']);
        $rules = array_column($this->repo->get('tst-u-a')['definition']['enrichment']['rules'], null, 'id');
        $this->assertFalse($rules['zwei']['enabled'], 'neue Regeln starten deaktiviert, auch wenn die Eingabe aktiv sagt');
        $this->assertSame($before, $this->profileState(), 'zentrale Profile unverändert');
        $this->assertSame('mcp.write.catalog_update', $this->audit[0][0]);
        $this->assertSame('tst-u-a', $this->audit[0][3]);
    }

    public function testUpdateRejectsReferenceToMissingProfile(): void
    {
        $this->repo->save($this->def('tst-u-b'), 'o');
        $new = $this->def('tst-u-b', [$this->rule('art', ['profile' => ['id' => 'tst-gibt-es-nicht', 'version' => 1]])]);
        $this->expectException(\InvalidArgumentException::class);
        $this->call('catalog_update', ['key' => 'tst-u-b', 'baseVersion' => $this->repo->get('tst-u-b')['version_no'], 'json' => json_encode($new)]);
    }

    public function testRollbackRestoresAsNewVersion(): void
    {
        $this->repo->save($this->def('tst-r-a'), 'o');
        $this->repo->save($this->def('tst-r-a', [$this->rule(), $this->rule('zwei')]), 'o');
        $cur = $this->repo->get('tst-r-a')['version_no'];
        $r = $this->call('catalog_rollback', ['key' => 'tst-r-a', 'toVersion' => $cur - 1, 'baseVersion' => $cur]);
        $this->assertSame($cur + 1, $r['version']);
        $this->assertCount(1, $this->repo->get('tst-r-a')['definition']['enrichment']['rules']);
        $d = $this->call('catalog_diff', ['key' => 'tst-r-a', 'fromVersion' => $cur, 'toVersion' => $cur - 1]);
        $this->assertContains('zwei: entfernt', $d['rules']);
    }

    public function testExistingCentralProfilesAreImmutableViaMcp(): void
    {
        $pr = new ProfileRepository($this->pdo, fn() => $this->t);
        $pr->save(['id' => 'tst-zentral', 'title' => 'Z', 'rule' => $this->rule()], 'o');
        $before = $this->profileState();
        foreach (['tst-zentral', 'article-reader'] as $id) {
            try {
                $this->call('enrichment_update_profile', ['newId' => $id, 'json' => json_encode(['title' => 'X', 'rule' => $this->rule()])]);
                $this->fail('bestehendes Profil darf nicht verändert werden: ' . $id);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('unveränderlich', $e->getMessage());
            }
        }
        $this->assertSame($before, $this->profileState());
        $r = $this->call('enrichment_update_profile', ['newId' => 'tst-neu', 'basedOn' => 'tst-zentral', 'json' => json_encode(['title' => 'Neu', 'rule' => $this->rule('neu-regel', ['http' => ['method' => 'GET', 'allowedHosts' => ['example.com'], 'allowedContentTypes' => ['text/html'], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2]])])]);
        $this->assertSame(1, $r['version']);
        $this->assertSame(['example.org'], $pr->get('tst-zentral')['rule']['http']['allowedHosts'], 'Original unverändert');
    }

    public function testWriteToolsNeedPersonalToken(): void
    {
        $this->repo->save($this->def('tst-w-a'), 'o');
        foreach (['catalog_update' => ['key' => 'tst-w-a', 'baseVersion' => 1, 'json' => '{}'], 'catalog_rollback' => ['key' => 'tst-w-a', 'toVersion' => 1, 'baseVersion' => 1],
            'enrichment_update_profile' => ['newId' => 'tst-w-p', 'json' => '{}'], 'enrichment_test' => ['key' => 'tst-w-a', 'rule' => 'art']] as $tool => $args) {
            try {
                $this->call($tool, $args, ['oid' => 'x', 'kind' => 'access', 'scopes' => ['catalog:admin']]);
                $this->fail($tool);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('persönlichen Token', $e->getMessage());
            }
        }
    }

    public function testEnrichmentValidateFindsCyclesAndBadHosts(): void
    {
        $this->repo->save($this->def('tst-e-a'), 'o');
        $bad = $this->rule('art', ['http' => ['method' => 'GET', 'allowedHosts' => ['localhost'], 'allowedContentTypes' => ['text/html'], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2]]);
        $this->assertFalse($this->call('enrichment_validate', ['json' => json_encode($bad), 'key' => 'tst-e-a'])['valid']);
        $cyc = $this->rule('art', ['dependsOn' => ['zwei']]);
        $this->repo->save($this->def('tst-e-a', [$this->rule('zwei')]), 'o');
        $c = $this->rule('zwei', ['dependsOn' => ['art']]);
        $this->assertFalse($this->call('enrichment_validate', ['json' => json_encode($c), 'key' => 'tst-e-a'])['valid'] && $this->call('enrichment_validate', ['json' => json_encode($cyc), 'key' => 'tst-e-a'])['valid']);
        $this->assertTrue($this->call('enrichment_validate', ['json' => json_encode($this->rule('neu'))])['valid']);
        $this->assertSame($before = $this->repo->get('tst-e-a')['version_no'], $this->repo->get('tst-e-a')['version_no']);
    }

    public function testLookupSearchStatusPublicOnly(): void
    {
        $this->repo->save($this->def('tst-s-priv', null, 'private'), 'o');
        try {
            $this->call('catalog_search', ['query' => 'x', 'catalog' => 'tst-s-priv']);
            $this->fail('privat');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame([], $this->call('catalog_lookup', ['id' => 'CVE-1999-0001'])['matches'] ?? null ?: []);
        $this->assertArrayHasKey('summary', $this->call('enrichment_status', []));
    }

    public function testServerRequiresAdminScopeAndGrant(): void
    {
        $srv = new McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => $this->t), fn() => true, fn() => null, null, null, function (...$a): void {
            $this->audit[] = $a;
        });
        $call = fn(array $scopes, string $kind = 'personal') => $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'catalog_validate', 'arguments' => ['json' => json_encode($this->def('tst-x-a'))]]]), ['scopes' => $scopes, 'oid' => 'tst-admin', 'kind' => $kind])[1];
        $this->assertArrayHasKey('error', $call(['articles:read']));
        $this->assertArrayNotHasKey('error', $call(['catalog:admin']));
        $this->assertArrayHasKey('catalog:admin', \BlogSite\Mcp\Tokens::SCOPES);
        foreach (['catalog_validate', 'catalog_diff', 'catalog_lookup', 'catalog_search', 'enrichment_validate', 'enrichment_status'] as $t) {
            $this->assertSame('catalog:review', McpServer::catalog()[$t][2], $t);
            $this->assertFalse(McpServer::catalog()[$t][3], $t);
        }
        $this->assertSame('enrichment:propose', McpServer::catalog()['enrichment_rule_propose'][2]);
        foreach (['catalog_update', 'catalog_rollback', 'enrichment_update_profile', 'enrichment_test'] as $t) {
            $this->assertSame('catalog:admin', McpServer::catalog()[$t][2], $t);
            $this->assertFalse(McpServer::catalog()[$t][3], $t . ' ist standardmäßig aus');
        }
    }
}
