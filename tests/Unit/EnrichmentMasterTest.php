<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, CatalogSchema, EnrichmentMaster, ProfileRepository};
use BlogSite\Connect\LlmKit;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Master-Migration, MCP-Lesezugriff nur öffentlich, Vorschläge wirken erst nach Freigabe (ADR-CATALOG-026). */
final class EnrichmentMasterTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private EnrichmentMaster $m;
    private CatalogRepository $repo;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM enrichment_proposals LIMIT 1');
            $this->pdo->query('SELECT 1 FROM enrichment_profiles LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 057.');
        }
        $this->t = new \DateTimeImmutable('2026-12-29 10:00:00', new \DateTimeZone('UTC'));
        $this->m = new EnrichmentMaster($this->pdo, fn() => $this->t);
        $this->repo = new CatalogRepository($this->pdo, fn() => $this->t);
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
        $this->pdo->exec("DELETE FROM enrichment_proposals WHERE proposer = 'tst-oid'");
    }

    /** @return array<string,mixed> */
    private function def(string $id, string $vis = 'public', string $host = 'example.org'): array
    {
        $r = ['id' => 'art', 'name' => 'Artikel', 'type' => 'article_url', 'input' => ['field' => 'canonical_url'],
            'http' => ['method' => 'GET', 'allowedHosts' => [$host], 'allowedContentTypes' => ['text/html'], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2],
            'limits' => ['maxPerRun' => 10, 'cacheDays' => 7, 'minIntervalMs' => 2000], 'extract' => ['title' => true, 'identifiers' => ['cve']],
            'output' => ['target' => 'enrichment.art', 'includeProvenance' => true, 'persistRawBody' => false]];
        return CatalogSchema::validate(['schemaVersion' => 2, 'id' => $id, 'name' => 'T ' . $id, 'category' => 'other', 'visibility' => $vis,
            'sources' => [['id' => 'feed', 'name' => 'F', 'type' => 'rss', 'url' => 'https://example.org/feed', 'enabled' => false]],
            'processing' => [['type' => 'normalize']], 'enrichment' => ['enabled' => false, 'rules' => [$r]]]);
    }

    public function testMigrationSharesIdenticalRulesAndLinksCatalogs(): void
    {
        $this->repo->save($this->def('tst-m-a'), 'o');
        $this->repo->save($this->def('tst-m-b'), 'o');
        $this->repo->save($this->def('tst-m-c', 'public', 'other.example'), 'o');
        $plan = array_values(array_filter($this->m->migrationPlan(), fn($x) => str_starts_with($x['catalog'], 'tst-m-')));
        $this->assertCount(3, $plan);
        $this->assertSame($plan[0]['profile'], $plan[1]['profile'], 'gleiche Regel = ein Master');
        $this->assertNotSame($plan[0]['profile'], $plan[2]['profile']);
        $r = $this->m->migrate('o');
        $this->assertGreaterThanOrEqual(3, $r['rules']);
        $ref = $this->repo->get('tst-m-b')['definition']['enrichment']['rules'][0]['profile'];
        $this->assertSame($plan[0]['profile'], $ref['id']);
        $this->assertSame([], array_filter($this->m->migrationPlan(), fn($x) => str_starts_with($x['catalog'], 'tst-m-')), 'danach nichts mehr offen');
        $this->assertFalse($this->repo->get('tst-m-a')['definition']['enrichment']['rules'][0]['enabled']);
        $this->pdo->exec("DELETE FROM enrichment_profiles WHERE profile_key LIKE 'tst-m-%'");
    }

    public function testMcpReadsOnlyPublicCatalogs(): void
    {
        $this->repo->save($this->def('tst-r-pub'), 'o');
        $this->repo->save($this->def('tst-r-priv', 'private'), 'o');
        $keys = array_column($this->m->catalogList(), 'key');
        $this->assertContains('tst-r-pub', $keys);
        $this->assertNotContains('tst-r-priv', $keys);
        $this->assertSame('tst-r-pub', $this->m->catalog('tst-r-pub')['definition']['id']);
        $this->expectException(\InvalidArgumentException::class);
        $this->m->catalog('tst-r-priv');
    }

    public function testProposalChangesNothingUntilApprovedAndBuiltinIsProtected(): void
    {
        $rule = $this->def('tst-p-x')['enrichment']['rules'][0];
        $prop = ['title' => 'Vorschlag', 'rule' => $rule];
        $id = $this->m->propose('profile', 'tst-prof', $prop, 'besser', 'tst-oid')['id'];
        $this->assertNull((new ProfileRepository($this->pdo, fn() => $this->t))->get('tst-prof'));
        $this->assertCount(1, array_filter($this->m->pending(), fn($p) => (int) $p['id'] === $id));
        $this->m->decide($id, true, 'admin');
        $this->assertSame(1, (new ProfileRepository($this->pdo, fn() => $this->t))->get('tst-prof')['version']);
        $id2 = $this->m->propose('profile', 'tst-prof', $prop, '', 'tst-oid')['id'];
        $this->m->decide($id2, false, 'admin');
        $this->assertSame(1, (new ProfileRepository($this->pdo, fn() => $this->t))->get('tst-prof')['version'], 'abgelehnt: keine neue Version');
        $this->expectException(\InvalidArgumentException::class);
        $this->m->propose('profile', 'article-reader', $prop, '', 'tst-oid');
    }

    public function testCatalogProposalRejectsPrivateTargetAndWrongId(): void
    {
        $this->repo->save($this->def('tst-q-priv', 'private'), 'o');
        $this->repo->save($this->def('tst-q-pub'), 'o');
        try {
            $this->m->propose('catalog', 'tst-q-priv', $this->def('tst-q-priv', 'private'), '', 'tst-oid');
            $this->fail('privat');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->m->propose('catalog', 'tst-q-pub', $this->def('tst-q-priv'), '', 'tst-oid');
    }

    public function testKitIsDynamicAndValid(): void
    {
        (new ProfileRepository($this->pdo, fn() => $this->t))->save(['id' => 'tst-kit', 'title' => 'Kit', 'rule' => $this->def('tst-k')['enrichment']['rules'][0]], 'o');
        $f = LlmKit::files();
        $this->assertArrayHasKey('profile/tst-kit.json', $f, 'neues Profil steht sofort im ZIP');
        $this->assertArrayHasKey('06-anreicherung-v2.md', $f);
        $this->assertStringContainsString('legacy_lookup', $f['06-anreicherung-v2.md']);
        $this->assertStringContainsString('catalog_propose_change', $f['06-anreicherung-v2.md']);
        $this->assertSame(2, CatalogSchema::validate(json_decode($f['vorlagen/catalog-v2-leer.json'], true))['schemaVersion']);
        $this->assertSame(2, CatalogSchema::validate(json_decode($f['beispiele/catalog-v2-mit-anreicherung.json'], true))['schemaVersion']);
        $st = json_decode($f['stand.json'], true);
        $this->assertContains('tst-kit', array_column($st['profiles'], 'id'));
    }

    public function testMcpToolsEnforceScopesAndPublicOnly(): void
    {
        $this->repo->save($this->def('tst-s-pub'), 'o');
        $this->repo->save($this->def('tst-s-priv', 'private'), 'o');
        $srv = new \BlogSite\Mcp\McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => $this->t), fn() => true, fn() => null);
        $call = function (string $tool, array $args, array $scopes) use ($srv): array {
            [$st, $out] = $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]), ['scopes' => $scopes, 'oid' => 'tst-oid']);
            return $out;
        };
        $ok = $call('catalog_get', ['key' => 'tst-s-pub'], ['articles:read']);
        $this->assertArrayNotHasKey('error', $ok);
        $this->assertTrue($call('catalog_get', ['key' => 'tst-s-priv'], ['articles:read'])['result']['isError'] ?? false);
        $this->assertArrayHasKey('error', $call('catalog_propose_change', ['key' => 'tst-s-pub', 'json' => '{}'], ['articles:read']), 'ohne drafts:write kein Vorschlag');
        $r = $call('catalog_propose_change', ['key' => 'tst-s-pub', 'json' => json_encode($this->def('tst-s-pub'))], ['drafts:write']);
        $this->assertArrayNotHasKey('error', $r);
        $this->assertSame('pending', $r['result']['structuredContent']['state'] ?? 'pending');
    }
}
