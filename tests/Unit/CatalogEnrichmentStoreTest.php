<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\CatalogRepository;
use BlogSite\Connect\AgentPush;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Server-Ablage der Anreicherung (ADR-CATALOG-024): nur öffentliche aktive V2-Catalogs, Hosts der Regel werden erneut erzwungen. */
final class CatalogEnrichmentStoreTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private CatalogRepository $repo;
    private AgentPush $push;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM catalog_enrichment_results LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 055.');
        }
        $this->t = new \DateTimeImmutable('2026-12-28 10:00:00', new \DateTimeZone('UTC'));
        $this->repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $this->push = new AgentPush($this->pdo, fn() => $this->t);
        $this->clean();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    /** @param array<string,mixed> $r @return array<string,int> */
    private function counts(array $r): array
    {
        return array_intersect_key($r, ['stored' => 1, 'rejected' => 1, 'runs' => 1]);
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-%'");
    }

    /** @return array<string,mixed> */
    private function def(string $id, string $vis = 'public', bool $ruleOn = true, bool $enrOn = true): array
    {
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
        $d['id'] = $id;
        $d['visibility'] = $vis;
        $d['enrichment']['enabled'] = $enrOn;
        $d['enrichment']['rules'][0]['enabled'] = $ruleOn;
        $d['enrichment']['rules'] = [$d['enrichment']['rules'][0]];
        $d['sources'] = [$d['sources'][0]];
        $d['sources'][0]['enabled'] = true;
        return $d;
    }

    private function setup2(string $id, array $args = []): void
    {
        $this->repo->save($this->def($id, ...$args), 'oid');
        $this->repo->setEnabled($id, true);
        $this->push->catalogs(1, ['op' => 'ingest', 'catalog' => $id, 'source' => 'heise-security', 'records' => [['external_id' => 'urn:bid:5225479', 'title' => 'Titel', 'summary' => 'x', 'canonical_url' => 'https://www.heise.de/news/a-5225479.html', 'published_at' => '2026-12-28T08:00:00Z']]]);
    }

    /** @return array<string,mixed> */
    private function res(string $url = 'https://www.heise.de/news/a-5225479.html'): array
    {
        return ['external_id' => 'urn:bid:5225479', 'rule' => 'heise-article', 'status' => 'ok', 'code' => 'ok', 'configHash' => 'abcdef0123456789', 'data' => ['url' => $url, 'title' => 'Titel'], 'identifiers' => ['cve' => ['CVE-2026-1111', 'bad; DROP'], 'zzz' => ['x']], 'references' => ['https://vendor.example/a', 'http://insecure.example/', 'https://u:p@x.example/'], 'provenance' => [['field' => 'title', 'method' => 'json-ld']]];
    }

    public function testStoresValidatedResultsIdentifiersAndReferences(): void
    {
        $this->setup2('tst-enr');
        $r = $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => 'tst-enr', 'results' => [$this->res()], 'runs' => [['rule' => 'heise-article', 'requests' => 1, 'cacheHits' => 0, 'ok' => 1, 'bytes' => 1234, 'ms' => 80, 'codes' => ['ok' => 1, 'Bad Code!' => 5]]]])['result'];
        $this->assertSame(['stored' => 1, 'rejected' => 0, 'runs' => 1], $this->counts($r));
        $this->assertSame(['CVE-2026-1111'], $this->pdo->query('SELECT id_value FROM catalog_item_identifiers')->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame(['https://vendor.example/a'], $this->pdo->query('SELECT r.url FROM catalog_item_references r JOIN catalog_records c ON c.id = r.record_id JOIN catalogs k ON k.id = c.catalog_id WHERE k.catalog_key = \'tst-enr\'')->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame('{"ok":1}', $this->pdo->query("SELECT codes FROM catalog_enrichment_runs e JOIN catalogs k ON k.id = e.catalog_id WHERE k.catalog_key = 'tst-enr'")->fetchColumn());
        $this->assertSame('universal', $this->pdo->query("SELECT kind FROM catalog_enrichment_runs e JOIN catalogs k ON k.id = e.catalog_id WHERE k.catalog_key = 'tst-enr'")->fetchColumn());
        $again = $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => 'tst-enr', 'results' => [$this->res()]])['result']; // idempotent
        $this->assertSame(1, $again['stored']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM catalog_enrichment_results e JOIN catalogs k ON k.id = e.catalog_id WHERE k.catalog_key = 'tst-enr'")->fetchColumn());
    }

    public function testStoresLifecycleOfEvaluationAndIgnoresInvalidValues(): void
    {
        $this->setup2('tst-enr');
        $lc = ['ruleHash' => 'abcdef0123456789', 'linkPolicyHash' => 'off', 'factSchemaHash' => 'none', 'adapterVersion' => '1', 'evaluatedConfigHash' => '0123456789abcdef', 'evaluatedAt' => '2026-12-28T09:00:00Z'];
        $q = "SELECT rule_hash, link_policy_hash, fact_schema_hash, adapter_version, evaluated_config_hash, evaluated_at, lifecycle_state FROM catalog_enrichment_results e JOIN catalogs k ON k.id = e.catalog_id WHERE k.catalog_key = 'tst-enr'";
        $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => 'tst-enr', 'results' => [['lifecycle' => $lc] + $this->res()]]);
        $this->assertSame(['rule_hash' => 'abcdef0123456789', 'link_policy_hash' => 'off', 'fact_schema_hash' => 'none', 'adapter_version' => '1', 'evaluated_config_hash' => '0123456789abcdef', 'evaluated_at' => '2026-12-28 09:00:00', 'lifecycle_state' => 'complete'], $this->pdo->query($q)->fetch(\PDO::FETCH_ASSOC));
        // ungültige Angaben: Spalten bleiben wie zuvor (nie geraten), Ergebnis wird trotzdem gespeichert
        $bad = ['ruleHash' => 'zz', 'evaluatedConfigHash' => '0123456789abcdef'];
        $r = $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => 'tst-enr', 'results' => [['lifecycle' => $bad] + $this->res()]])['result'];
        $this->assertSame(1, $r['stored']);
        $this->assertSame('abcdef0123456789', $this->pdo->query($q)->fetch(\PDO::FETCH_ASSOC)['rule_hash']);
    }

    public function testRejectsForeignHostsUnknownRulesUnknownRecordsAndOversize(): void
    {
        $this->setup2('tst-enr');
        $bad = [$this->res('https://evil.example/x'), $this->res('http://www.heise.de/x'), $this->res('https://u:p@www.heise.de/x'), ['rule' => 'nope'] + $this->res(), ['external_id' => 'unknown'] + $this->res(), ['status' => 'weird'] + $this->res(), ['data' => ['url' => 'https://www.heise.de/a', 'x' => str_repeat('a', 70000)]] + $this->res()];
        $r = $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => 'tst-enr', 'results' => $bad])['result'];
        $this->assertSame(['stored' => 0, 'rejected' => 7, 'runs' => 0], $this->counts($r));
    }

    public function testRefusesPrivateDisabledV1AndInactiveRules(): void
    {
        $this->repo->save($this->def('tst-priv', 'private'), 'oid');
        $this->repo->setEnabled('tst-priv', true);
        $this->setup2('tst-enroff', ['public', true, false]);
        $this->repo->save(['id' => 'tst-v1', 'name' => 'V1', 'visibility' => 'public', 'retention_days' => 30, 'sources' => [['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/f.xml', 'trust' => 'official']], 'processing' => [['type' => 'normalize']]], 'oid');
        $this->repo->setEnabled('tst-v1', true);
        foreach (['tst-priv', 'tst-enroff', 'tst-v1', 'tst-unknown'] as $id) {
            try {
                $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => $id, 'results' => [$this->res()]]);
                $this->fail($id . ' darf nicht angenommen werden');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('enrichment_not_allowed', $e->getMessage(), $id);
            }
        }
        $this->setup2('tst-ruleoff', ['public', false]); // Regel aus: nichts wird abgelegt
        $this->assertSame(['stored' => 0, 'rejected' => 1, 'runs' => 0], $this->counts($this->push->catalogs(1, ['op' => 'enrich', 'catalog' => 'tst-ruleoff', 'results' => [$this->res()]])['result']));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM catalog_enrichment_results')->fetchColumn());
    }

    public function testCachedReturnsFreshPublicResultAcrossCatalogsOnly(): void
    {
        $this->setup2('tst-enr');
        $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => 'tst-enr', 'results' => [$this->res()]]);
        $u = 'https://www.heise.de/news/a-5225479.html';
        $hit = $this->push->catalogs(1, ['op' => 'enrich_cached', 'url' => $u, 'configHash' => 'abcdef0123456789'])['cached'];
        $this->assertSame('Titel', $hit['data']['title']);
        $this->assertNull($this->push->catalogs(1, ['op' => 'enrich_cached', 'url' => $u, 'configHash' => '0000000000000000'])['cached'], 'andere Konfiguration');
        $this->assertNull($this->push->catalogs(1, ['op' => 'enrich_cached', 'url' => 'http://www.heise.de/x', 'configHash' => 'abcdef0123456789'])['cached'], 'nur https');
        $this->t = $this->t->modify('+10 days');
        $this->assertNull((new AgentPush($this->pdo, fn() => $this->t))->catalogs(1, ['op' => 'enrich_cached', 'url' => $u, 'configHash' => 'abcdef0123456789', 'maxAgeDays' => 7])['cached'], 'abgelaufen');
    }

    public function testDeleteRemovesCatalogWithResultsAndV2CopyKeepsOriginal(): void
    {
        $this->setup2('tst-enr');
        $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => 'tst-enr', 'results' => [$this->res()], 'runs' => [['rule' => 'heise-article', 'requests' => 1]]]);
        $this->assertTrue($this->repo->delete('tst-enr'));
        $this->assertFalse($this->repo->delete('tst-enr'));
        $this->assertNull($this->repo->get('tst-enr'));
        foreach (['catalog_enrichment_results', 'catalog_item_identifiers', 'catalog_item_references', 'catalog_enrichment_runs'] as $t) {
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn(), $t);
        }
        $v1 = ['id' => 'tst-v1', 'name' => 'Alt', 'visibility' => 'public', 'retention_days' => 30, 'sources' => [['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/f.xml', 'trust' => 'official', 'enabled' => true]], 'processing' => [['type' => 'normalize']]];
        $this->repo->save($v1, 'oid');
        $copy = CatalogRepository::v2Copy($this->repo->get('tst-v1')['definition'], 'tst-v2');
        $this->assertSame(2, $copy['schemaVersion']);
        $this->assertFalse($copy['sources'][0]['enabled']);
        $this->assertFalse($copy['enrichment']['enabled']);
        $this->assertSame([], $copy['enrichment']['rules']);
        $this->repo->save($copy, 'oid');
        $this->assertSame(1, $this->repo->get('tst-v1')['definition']['schemaVersion'] ?? 1);
        $this->assertTrue($this->repo->get('tst-v1')['definition']['sources'][0]['enabled']);
        $this->expectException(\InvalidArgumentException::class);
        CatalogRepository::v2Copy($copy, 'tst-v3');
    }

    public function testEnrichTestProbeIsValidatedAndResultIsShownWithoutSideEffects(): void
    {
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['tst-rt-' . bin2hex(random_bytes(3))]);
        $conn = (int) $this->pdo->lastInsertId();
        try {
            $pr = new \BlogSite\Connect\Probes($this->pdo, fn() => $this->t);
            $id = $pr->request($conn, 'catalog', ['catalog' => 'tst-lab', 'mode' => 'enrich_test', 'rule' => 'heise-article', 'url' => 'https://www.heise.de/news/a-1.html'], 'oid');
            foreach ([['rule' => 'Bad Rule'], ['rule' => 'x'], ['rule' => 'heise-article', 'url' => 'http://www.heise.de/x'], ['rule' => 'heise-article', 'url' => 'https://x.example/' . str_repeat('a', 300)]] as $bad) {
                try {
                    $pr->request($conn, 'catalog', ['catalog' => 'tst-lab', 'mode' => 'enrich_test'] + $bad, 'oid');
                    $this->fail('akzeptiert');
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
            $this->assertSame([], $pr->catalogResults('tst-lab'), 'Testlabor erscheint nicht im Health-Check');
            $this->assertFalse($pr->enrichTestResult('tst-lab', 'heise-article')['done']);
            $this->pdo->prepare("UPDATE connect_commands SET status = 'acknowledged', result_code = 'ok', result_data = ? WHERE id = ?")->execute([json_encode(['rec' => 'T', 'steps' => [['r' => 'heise-article', 's' => 'ok', 'c' => 'ok', 'q' => 1, 'h' => 0, 'b' => 10, 'ms' => 5]], 'req' => 1]), $id]);
            $this->assertSame('T', $pr->enrichTestResult('tst-lab', 'heise-article')['data']['rec']);
            $this->assertNull($pr->enrichTestResult('tst-lab', 'other'));
            $c = ['definition' => json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true), 'version_no' => 1, 'enabled' => true];
            $html = \BlogSite\View::render('_catalog-enrich', ['c' => $c, 'key' => 'x', 'base' => '/admin/catalogs/x', 'hidden' => '', 'canManage' => true, 'draft' => null, 'csrf' => 't', 'warnings' => [], 'runtimes' => [['id' => $conn, 'name' => 'rt']], 'test' => ['rule' => 'heise-article', 'res' => $pr->enrichTestResult('tst-lab', 'heise-article')]]);
            $this->assertStringContainsString('Testlabor', $html);
            $this->assertStringContainsString('Vorher / Nachher', $html);
            $this->assertStringContainsString('Test starten', $html);
        } finally {
            $this->pdo->prepare('DELETE FROM connect_connections WHERE id = ?')->execute([$conn]);
        }
    }

    public function testMonitorSummarisesOnlyMeasuredRuns(): void
    {
        $mon = new \BlogSite\Catalog\EnrichmentMonitor($this->pdo, fn() => $this->t);
        $before = $mon->summary(7);
        $this->setup2('tst-enr');
        $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => 'tst-enr', 'results' => [], 'runs' => [['rule' => 'heise-article', 'requests' => 4, 'cacheHits' => 6, 'ok' => 8, 'failed' => 2, 'skipped' => 1, 'bytes' => 1000, 'ms' => 50]]]);
        $id = (int) $this->pdo->query("SELECT id FROM catalogs WHERE catalog_key = 'tst-enr'")->fetchColumn();
        $this->pdo->prepare("INSERT INTO catalog_enrichment_runs (catalog_id, rule_id, kind, requests, cache_hits, n_ok, n_failed, n_skipped, bytes, ms, codes, created_at) VALUES (?, 'x', 'legacy', 1, 0, 5, 0, 0, 0, 0, '{}', ?)")->execute([$id, $this->t->modify('-1 day')->format('Y-m-d H:i:s')]);
        $this->pdo->prepare("INSERT INTO catalog_enrichment_runs (catalog_id, rule_id, kind, requests, cache_hits, n_ok, n_failed, n_skipped, bytes, ms, codes, created_at) VALUES (?, 'old', 'legacy', 1, 0, 99, 0, 0, 0, 0, '{}', ?)")->execute([$id, $this->t->modify('-20 days')->format('Y-m-d H:i:s')]);
        $s = $mon->summary(7);
        $this->assertCount(7, $s['days']);
        $this->assertSame($before['enriched'] + 13, $s['enriched'], 'Läufe außerhalb des Zeitraums zählen nicht');
        $this->assertSame($before['processed'] + 16, $s['processed']);
        $this->assertSame(5, array_values(array_filter($s['days'], fn($d) => $d['day'] === '2026-12-27'))[0]['legacy'] - ($before['days'][5]['legacy'] ?? 0));
        $this->assertSame(8, array_values(array_filter($s['days'], fn($d) => $d['day'] === '2026-12-28'))[0]['universal'] - ($before['days'][6]['universal'] ?? 0));
        $this->assertFalse($s['empty']);
        $this->assertIsInt($s['cache_rate']);
    }

    public function testActiveTemplatesAppearOnlyInInternalEnrichmentOverview(): void
    {
        $active = 'tst-ov-active-template';
        $inactive = 'tst-ov-inactive-template';
        $normal = 'tst-ov-normal';
        $private = 'tst-ov-private';
        $privateTemplate = 'tst-ov-private-template';
        $this->repo->save($this->def($active), 'oid', true);
        $this->repo->save($this->def($inactive), 'oid', true);
        $this->repo->save($this->def($normal), 'oid');
        $this->repo->save($this->def($private, 'private'), 'oid');
        $this->repo->save($this->def($privateTemplate, 'private'), 'oid', true);
        foreach ([$active, $normal, $private, $privateTemplate] as $key) {
            $this->repo->setEnabled($key, true);
        }

        $mon = new \BlogSite\Catalog\EnrichmentMonitor($this->pdo, fn() => $this->t);
        $overview = array_column($mon->overview()['v2'], null, 'key');
        $activity = array_column($mon->activity(), null, 'key');
        foreach ([$active, $normal, $private, $privateTemplate] as $key) {
            self::assertArrayHasKey($key, $overview);
            self::assertArrayHasKey($key, $activity);
        }
        self::assertArrayNotHasKey($inactive, $overview);
        self::assertArrayNotHasKey($inactive, $activity);
        self::assertTrue($overview[$active]['enabled']);
        self::assertTrue($overview[$active]['on']);
        self::assertTrue($overview[$active]['is_template']);
        self::assertFalse($overview[$normal]['is_template']);
        self::assertSame('private', $overview[$privateTemplate]['visibility']);

        // Die Administrationsansicht ändert weder Vorlagenstatus noch öffentliche Freigabe.
        self::assertTrue($this->repo->get($active)['is_template']);
        $public = new \BlogSite\PublicCatalog($this->pdo);
        $mcp = new \BlogSite\Catalog\EnrichmentMaster($this->pdo, fn() => $this->t);
        foreach ([array_column($public->catalogs(), 'key'), array_column($mcp->catalogList(), 'key')] as $keys) {
            self::assertContains($normal, $keys);
            foreach ([$active, $inactive, $private, $privateTemplate] as $hidden) {
                self::assertNotContains($hidden, $keys);
            }
        }
        self::assertNull($public->items($active, '', '', '', '', 10));
        self::assertNull($public->items($privateTemplate, '', '', '', '', 10));
    }

    public function testComponentContextCarriesIdentifiersAndReferencesAsData(): void
    {
        $this->setup2('tst-enr');
        $this->pdo->exec("UPDATE catalog_records SET published_at = NOW(), retrieved_at = NOW() WHERE external_id = 'urn:bid:5225479'");
        $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => 'tst-enr', 'results' => [$this->res()]]);
        $rows = (new \BlogSite\Knowledge\KnowledgeQuery($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))))->select(['tst-enr'], gmdate('Y-m-d H:i:s', time() - 86400), 10);
        $this->assertCount(1, $rows);
        $this->assertSame(['cve:CVE-2026-1111'], $rows[0]['identifiers']);
        $this->assertSame(['https://vendor.example/a'], $rows[0]['references']);
    }
}
