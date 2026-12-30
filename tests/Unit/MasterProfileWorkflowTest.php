<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, CatalogSchema, EnrichmentMaster, ProfileRepository};
use BlogSite\Mcp\{Jobs, McpServer};
use BlogSite\{ArticleRepository, Db, Env};
use PHPUnit\Framework\TestCase;

/**
 * Master-Profil-Workflow über den echten MCP-Server (tools/call): Liste/Lesen → Vorschlag → Prüfung durch einen Menschen (Freigabe/Ablehnung) → Version, Nutzung.
 * Schreibend nur lokal (Testdatenbank, `tst-`-Daten). Der MCP-Weg ändert nie ein Profil; die Entscheidung liegt ausschließlich bei EnrichmentMaster::decide (Admin-Oberfläche).
 */
final class MasterProfileWorkflowTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private EnrichmentMaster $m;
    private ProfileRepository $profiles;
    private McpServer $srv;
    /** @var list<array<int,mixed>> */
    private array $audit = [];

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
        $this->profiles = new ProfileRepository($this->pdo, fn() => $this->t);
        $this->srv = new McpServer(new ArticleRepository($this->pdo), new Jobs($this->pdo, fn() => $this->t), fn() => true, fn() => null, null, null, function (...$a): void {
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
        $this->pdo->exec("DELETE FROM enrichment_proposals WHERE proposer = 'tst-oid'");
    }

    /** @return array<string,mixed> */
    private function rule(string $host = 'example.org', array $o = []): array
    {
        return $o + ['id' => 'art', 'name' => 'Artikel', 'type' => 'article_url', 'input' => ['field' => 'canonical_url'],
            'http' => ['method' => 'GET', 'allowedHosts' => [$host], 'allowedContentTypes' => ['text/html'], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2],
            'limits' => ['maxPerRun' => 10, 'cacheDays' => 7, 'minIntervalMs' => 2000], 'extract' => ['title' => true, 'identifiers' => ['cve']],
            'output' => ['target' => 'enrichment.art', 'includeProvenance' => true, 'persistRawBody' => false]];
    }

    /** @param list<string> $scopes @return array<string,mixed> JSON-RPC-Antwort */
    private function call(string $tool, array $args, array $scopes = ['drafts:write', 'articles:read']): array
    {
        [, $out] = $this->srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]), ['scopes' => $scopes, 'oid' => 'tst-oid']);
        return $out;
    }

    private function isError(array $r): bool
    {
        return isset($r['error']) || ($r['result']['isError'] ?? false) === true;
    }

    /** @return array<string,mixed> */
    private function ok(array $r): array
    {
        $this->assertFalse($this->isError($r), json_encode($r));
        return $r['result']['structuredContent'] ?? json_decode((string) ($r['result']['content'][0]['text'] ?? '{}'), true);
    }

    public function testWorkflowProposeApproveCreatesVersionsAndRejectChangesNothing(): void
    {
        $prop = json_encode(['title' => 'Vorschlag', 'rule' => $this->rule()]);
        $this->assertNotContains('tst-wf', array_column($this->ok($this->call('enrichment_list_profiles', []))['profiles'], 'id'));
        $r = $this->ok($this->call('enrichment_propose_profile', ['id' => 'tst-wf', 'json' => $prop, 'note' => 'neu']));
        $this->assertSame('pending', $r['state']);
        $pid = (int) $r['proposalId'];
        $this->assertNotContains('tst-wf', array_column($this->ok($this->call('enrichment_list_profiles', []))['profiles'], 'id'), 'Vorschlag ändert nichts');
        $this->assertTrue($this->isError($this->call('enrichment_get_profile', ['id' => 'tst-wf'])));
        $this->assertContains($pid, array_map('intval', array_column($this->m->pending(), 'id')));

        $this->m->decide($pid, true, 'admin');
        $g = $this->ok($this->call('enrichment_get_profile', ['id' => 'tst-wf']));
        $this->assertSame(1, (int) $g['version']);
        $this->assertSame('article_url', $g['rule']['type']);

        $r2 = $this->ok($this->call('enrichment_propose_profile', ['id' => 'tst-wf', 'json' => json_encode(['title' => 'Version zwei', 'rule' => $this->rule('docs.example.org')])]));
        $this->m->decide((int) $r2['proposalId'], true, 'admin');
        $this->assertSame(2, (int) $this->ok($this->call('enrichment_get_profile', ['id' => 'tst-wf']))['version'], 'zweite Freigabe → neue Version');

        $r3 = $this->ok($this->call('enrichment_propose_profile', ['id' => 'tst-wf', 'json' => json_encode(['title' => 'Abgelehnt', 'rule' => $this->rule('evil.example.net')])]));
        $this->m->decide((int) $r3['proposalId'], false, 'admin');
        $after = $this->ok($this->call('enrichment_get_profile', ['id' => 'tst-wf']));
        $this->assertSame(2, (int) $after['version']);
        $this->assertSame('Version zwei', $after['title'], 'abgelehnt: unverändert');
        $row = $this->pdo->query("SELECT status, decided_by FROM enrichment_proposals WHERE id = " . (int) $r3['proposalId'])->fetch();
        $this->assertSame(['rejected', 'admin'], [$row['status'], $row['decided_by']], 'Entscheidung samt Entscheider festgehalten');
    }

    public function testDecisionsAreOneShotAndUnknownProposalsFail(): void
    {
        $r = $this->ok($this->call('enrichment_propose_profile', ['id' => 'tst-once', 'json' => json_encode(['title' => 'X', 'rule' => $this->rule()])]));
        $this->m->decide((int) $r['proposalId'], true, 'admin');
        foreach ([[(int) $r['proposalId'], true], [(int) $r['proposalId'], false], [999999999, true]] as [$id, $apply]) {
            try {
                $this->m->decide($id, $apply, 'admin');
                $this->fail('zweite/unbekannte Entscheidung muss scheitern');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, $this->profiles->get('tst-once')['version'], 'keine doppelte Version');
    }

    public function testInvalidProposalsAreRejectedAtProposalTime(): void
    {
        $bad = [
            'ohne Titel' => ['id' => 'tst-b1', 'json' => json_encode(['title' => '', 'rule' => $this->rule()])],
            'Skript im Titel' => ['id' => 'tst-b2', 'json' => json_encode(['title' => '<script>x</script>', 'rule' => $this->rule()])],
            'http-Host intern' => ['id' => 'tst-b3', 'json' => json_encode(['title' => 'X', 'rule' => $this->rule('localhost')])],
            'IP-Host' => ['id' => 'tst-b4', 'json' => json_encode(['title' => 'X', 'rule' => $this->rule('169.254.169.254')])],
            'Rohtext speichern' => ['id' => 'tst-b5', 'json' => json_encode(['title' => 'X', 'rule' => $this->rule('example.org', ['output' => ['target' => 'enrichment.art', 'includeProvenance' => true, 'persistRawBody' => true]])])],
            'ID ungültig' => ['id' => 'Ungültig ID!', 'json' => json_encode(['title' => 'X', 'rule' => $this->rule()])],
            'Hinweis mit Tag' => ['id' => 'tst-b6', 'json' => json_encode(['title' => 'X', 'rule' => $this->rule()]), 'note' => '<b>x</b>'],
            'kein JSON' => ['id' => 'tst-b7', 'json' => 'nicht json'],
            'eingebautes Profil' => ['id' => 'article-reader', 'json' => json_encode(['title' => 'X', 'rule' => $this->rule()])],
        ];
        foreach ($bad as $why => $args) {
            $this->assertTrue($this->isError($this->call('enrichment_propose_profile', $args)), $why);
        }
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM enrichment_proposals WHERE proposer = 'tst-oid'")->fetchColumn(), 'nichts gespeichert');
    }

    public function testPendingLimitAndPayloadLimit(): void
    {
        $ok = json_encode(['title' => 'X', 'rule' => $this->rule()]);
        for ($i = 0; $i < EnrichmentMaster::MAX_PENDING; $i++) {
            $this->ok($this->call('enrichment_propose_profile', ['id' => 'tst-lim' . $i, 'json' => $ok]));
        }
        $this->assertTrue($this->isError($this->call('enrichment_propose_profile', ['id' => 'tst-limx', 'json' => $ok])), 'Obergrenze offener Vorschläge je Antragsteller');
        $this->clean();
        $big = json_encode(['title' => 'X', 'note' => str_repeat('x', 150000), 'rule' => $this->rule()]);
        $this->assertTrue($this->isError($this->call('enrichment_propose_profile', ['id' => 'tst-big', 'json' => $big])), 'zu großer Vorschlag');
    }

    public function testScopesAndReadOnlyPathsNeverWrite(): void
    {
        $args = ['id' => 'tst-sc', 'json' => json_encode(['title' => 'X', 'rule' => $this->rule()])];
        $this->assertTrue($this->isError($this->call('enrichment_propose_profile', $args, ['articles:read'])), 'ohne drafts:write kein Vorschlag');
        $this->assertFalse($this->isError($this->call('enrichment_list_profiles', [], ['articles:read'])));
        $this->assertFalse($this->isError($this->call('enrichment_get_profile', ['id' => 'article-reader'], ['articles:read'])));
        $this->assertTrue($this->isError($this->call('enrichment_update_profile', ['newId' => 'tst-sc2', 'json' => '{}'], ['drafts:write'])), 'Admin-Werkzeug ohne Admin-Scope');
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM enrichment_proposals WHERE proposer = 'tst-oid'")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM enrichment_profiles WHERE profile_key LIKE 'tst-sc%'")->fetchColumn());
    }

    public function testBuiltinAndPlannedProfilesAreListedWithTheirStateAndStayImmutable(): void
    {
        $list = $this->ok($this->call('enrichment_list_profiles', ['limit' => 50]))['profiles'];
        $ids = array_column($list, 'id');
        foreach (['article-reader', 'cve-intelligence', 'generic-json-api', 'apple-updates', 'microsoft-cloud', 'threat-research', 'legal-research', 'research-papers'] as $id) {
            $this->assertContains($id, $ids, $id);
        }
        $before = json_encode($this->ok($this->call('enrichment_get_profile', ['id' => 'cve-intelligence'])));
        $this->assertTrue($this->isError($this->call('enrichment_propose_profile', ['id' => 'cve-intelligence', 'json' => json_encode(['title' => 'Überschrieben', 'rule' => $this->rule()])])));
        $this->assertSame($before, json_encode($this->ok($this->call('enrichment_get_profile', ['id' => 'cve-intelligence']))), 'eingebautes Profil unverändert');
    }

    public function testApprovedProfileIsUsedByPublicCatalogsOnly(): void
    {
        $repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $mk = fn(string $id, string $vis) => CatalogSchema::validate(['schemaVersion' => 2, 'id' => $id, 'name' => 'T ' . $id, 'category' => 'other', 'visibility' => $vis,
            'sources' => [['id' => 'feed', 'name' => 'F', 'type' => 'rss', 'url' => 'https://example.org/feed', 'enabled' => false]], 'processing' => [['type' => 'normalize']],
            'enrichment' => ['enabled' => false, 'rules' => [['id' => 'art', 'name' => 'A', 'profile' => ['id' => 'tst-use', 'version' => 1], 'enabled' => false] + $this->rule()]]]);
        $this->profiles->save(['id' => 'tst-use', 'title' => 'Nutzung', 'rule' => $this->rule()], 'o');
        $repo->save($mk('tst-use-pub', 'public'), 'o');
        $repo->save($mk('tst-use-priv', 'private'), 'o');
        $g = $this->ok($this->call('enrichment_get_profile', ['id' => 'tst-use']));
        $this->assertSame(['tst-use-pub'], $g['usedBy'], 'private Catalogs erscheinen nie');
    }

    public function testDecisionsOfProposalsAreAuditedInTheAdminRoute(): void
    {
        // Statische Prüfung (kein HTTP-Test): Freigabe, Ablehnung und Master-Migration müssen in der Admin-Route ins Audit schreiben (F-29: fehlte zuvor).
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Catalog/CatalogRoutes.php');
        foreach (['enrichment.proposal_apply', 'enrichment.proposal_reject', 'enrichment.master_migrate'] as $type) {
            $this->assertStringContainsString($type, $src, $type);
        }
        $this->assertStringContainsString("decided_by", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Catalog/EnrichmentMaster.php'), 'Entscheider zusätzlich in der Vorschlagstabelle');
    }
}
