<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, CatalogSchema};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

final class CatalogTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private CatalogRepository $repo;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM catalogs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 036.');
        }
        $this->t = new \DateTimeImmutable('2026-12-27 10:00:00', new \DateTimeZone('UTC'));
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
    }

    /** @return array<string,mixed> */
    private function def(string $id = 'tst-one', array $over = []): array
    {
        return array_merge(['id' => $id, 'name' => 'Test', 'visibility' => 'public', 'retention_days' => 30, 'sources' => [
            ['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'trust' => 'official'],
        ], 'processing' => [['type' => 'normalize'], ['type' => 'deduplicate']]], $over);
    }

    /** @param array<string,mixed> $over @return array<string,mixed> */
    private function rec(string $id, array $over = []): array
    {
        return array_merge(['external_id' => $id, 'title' => 'Titel ' . $id, 'summary' => 'Text', 'canonical_url' => 'https://example.org/' . $id, 'published_at' => '2026-12-26T08:00:00Z'], $over);
    }

    public function testSchemaRejectsCodeCredentialsAndUnsafeValues(): void
    {
        $bad = [
            $this->def('tst-a', ['apiKey' => 'x']),
            $this->def('tst-b', ['sources' => [['id' => 'x1', 'type' => 'rss', 'url' => 'http://example.org/f', 'trust' => 'official']]]),
            $this->def('tst-c', ['sources' => [['id' => 'x1', 'type' => 'rss', 'url' => 'https://127.0.0.1/f']]]),
            $this->def('tst-d', ['processing' => [['type' => 'shell']]]),
            $this->def('tst-e', ['policy' => ['autoPublish' => true]]),
            $this->def('tst-f', ['retention_days' => 0]),
            $this->def('tst-g', ['retention_days' => 731]),
            $this->def('tst-h', ['sources' => [['id' => 'x1', 'type' => 'rss', 'url' => 'https://example.org/f', 'retention_days' => 60]]]),
            $this->def('tst-i', ['sources' => [['id' => 'x1', 'type' => 'json', 'url' => 'https://example.org/f', 'rules' => ['map' => ['title' => '$(rm -rf)']]]]]),
            $this->def('tst-j', ['sources' => [['id' => 'x1', 'type' => 'rss', 'url' => 'https://example.org/f', 'script' => 'alert(1)']]]),
        ];
        foreach ($bad as $i => $d) {
            try {
                CatalogSchema::validate($d);
                $this->fail('Definition ' . $i . ' wurde akzeptiert');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $ok = CatalogSchema::validate($this->def('tst-ok', ['description' => 'Beschreibung']));
        $this->assertSame(30, $ok['history_days']);
        $this->assertFalse($ok['sources'][0]['enabled']);
    }

    public function testVersionsAndRollback(): void
    {
        $a = $this->repo->save($this->def(), 'oid');
        $this->assertSame(1, $a['version']);
        $this->assertFalse($this->repo->save($this->def(), 'oid')['changed']);
        $b = $this->repo->save($this->def('tst-one', ['name' => 'Neu', 'retention_days' => 45]), 'oid');
        $this->assertSame(2, $b['version']);
        $this->assertSame(2, count($this->repo->versions('tst-one')));
        $r = $this->repo->rollback('tst-one', 1, 'oid');
        $this->assertSame(3, $r['version']);
        $this->assertSame('Test', $this->repo->get('tst-one')['definition']['name']);
    }

    public function testIngestIsIdempotentAndKeepsHistory(): void
    {
        $this->repo->save($this->def(), 'oid');
        $this->repo->setEnabled('tst-one', true);
        $n = $this->repo->ingest('tst-one', 'feed-a', 'rt', [$this->rec('1'), $this->rec('2'), ['title' => 'ohne id']]);
        $this->assertSame(['new' => 2, 'changed' => 0, 'same' => 0, 'dropped' => 1, 'purged' => 0], $n);
        $this->assertSame(2, $this->repo->ingest('tst-one', 'feed-a', 'rt', [$this->rec('1'), $this->rec('2')])['same']);
        $c = $this->repo->ingest('tst-one', 'feed-a', 'rt', [$this->rec('1', ['summary' => 'Geändert'])]);
        $this->assertSame(1, $c['changed']);
        $rows = $this->repo->records('tst-one');
        $this->assertCount(2, $rows);
        $one = array_values(array_filter($rows, fn($r) => $r['external_id'] === '1'))[0];
        $this->assertSame(2, (int) $one['revisions']);
        $this->assertCount(2, $this->repo->history((int) $one['id']));
        $this->assertCount(1, $this->repo->records('tst-one', ['q' => 'Titel 2']));
        $this->assertNotEmpty($this->repo->runs('tst-one'));
    }

    public function testPrivateOrDisabledCatalogsStoreNothing(): void
    {
        $this->repo->save($this->def('tst-priv', ['visibility' => 'private']), 'oid');
        $this->repo->setEnabled('tst-priv', true);
        $this->expectException(\InvalidArgumentException::class);
        $this->repo->ingest('tst-priv', 'feed-a', 'rt', [$this->rec('1')]);
    }

    public function testDisabledCatalogRejectsIngest(): void
    {
        $this->repo->save($this->def(), 'oid');
        $this->expectException(\InvalidArgumentException::class);
        $this->repo->ingest('tst-one', 'feed-a', 'rt', [$this->rec('1')]);
    }

    public function testRetentionIsPerCatalog(): void
    {
        $this->repo->save($this->def('tst-short', ['retention_days' => 10, 'history_days' => 10]), 'oid');
        $this->repo->save($this->def('tst-long', ['retention_days' => 400, 'history_days' => 400]), 'oid');
        foreach (['tst-short', 'tst-long'] as $k) {
            $this->repo->setEnabled($k, true);
            $this->repo->ingest($k, 'feed-a', 'rt', [$this->rec('1')]);
        }
        $this->t = $this->t->modify('+30 days'); // Zeit läuft weiter
        $this->repo->ingest('tst-short', 'feed-a', 'rt', [$this->rec('9')]); // löst Bereinigung des kurzen Catalogs aus
        $this->assertCount(1, $this->repo->records('tst-short', ['q' => 'Titel 9']));
        $this->assertCount(0, $this->repo->records('tst-short', ['q' => 'Titel 1']));
        $long = (int) $this->pdo->query("SELECT id FROM catalogs WHERE catalog_key = 'tst-long'")->fetchColumn();
        $this->assertSame(['records' => 0, 'revisions' => 0], $this->repo->purgeable($long));
        $this->assertSame(1, $this->repo->purgeable($long, 10, 10)['records']); // Vorschau einer kürzeren Frist
        $this->assertCount(1, $this->repo->records('tst-long'));
    }

    public function testAgentApiListsActiveCatalogsAndIngests(): void
    {
        $push = new \BlogSite\Connect\AgentPush($this->pdo, fn() => $this->t);
        $this->repo->save($this->def('tst-api'), 'oid');
        $this->assertNotContains('tst-api', array_column($push->catalogs(1, ['op' => 'list'])['catalogs'], 'key'));
        $this->repo->setEnabled('tst-api', true);
        $list = $push->catalogs(1, ['op' => 'list'])['catalogs'];
        $mine = array_values(array_filter($list, fn($c) => $c['key'] === 'tst-api'))[0];
        $this->assertSame('public', $mine['visibility']);
        $this->assertSame('feed-a', $mine['definition']['sources'][0]['id']);
        $r = $push->catalogs(1, ['op' => 'ingest', 'catalog' => 'tst-api', 'source' => 'feed-a', 'records' => [$this->rec('1')]]);
        $this->assertSame(1, $r['result']['new']);
        $this->expectException(\InvalidArgumentException::class);
        $push->catalogs(1, ['op' => 'ingest', 'catalog' => 'Bad Key', 'records' => []]);
    }

    public function testShippedTemplatesAreValidInactiveAndFree(): void
    {
        $dir = dirname(__DIR__, 2) . '/catalogs/templates';
        $files = glob($dir . '/*.catalog.json') ?: [];
        $this->assertCount(13, $files);
        $tpl = CatalogRepository::templates();
        $this->assertCount(13, $tpl, 'Jede Vorlage muss das Schema erfüllen');
        foreach ($tpl as $t) {
            $this->assertSame('public', $t['visibility']);
            $this->assertNotEmpty($t['sources'], $t['id']);
            foreach ($t['sources'] as $s) {
                $this->assertFalse($s['enabled'], $t['id'] . '/' . $s['id'] . ' muss deaktiviert starten');
                $this->assertStringStartsWith('https://', $s['url']);
            }
            $ids = array_column($t['sources'], 'id');
            $this->assertSame($ids, array_values(array_unique($ids)));
        }
        $copy = array_merge($tpl[0], ['id' => 'tst-tpl']);
        $r = $this->repo->save($copy, 'oid', true);
        $this->assertSame(1, $r['version']);
    }

    public function testCatalogHealthCheckRequestAndResults(): void
    {
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['tst-rt-' . bin2hex(random_bytes(3))]);
        $conn = (int) $this->pdo->lastInsertId();
        try {
            $pr = new \BlogSite\Connect\Probes($this->pdo, fn() => $this->t);
            $id = $pr->request($conn, 'catalog', ['catalog' => 'tst-health', 'source' => 'feed-a'], 'oid');
            $this->assertSame(26, strlen($id));
            foreach ([['catalog' => 'Bad Key'], ['catalog' => 'tst-health', 'source' => 'Bad Src'], []] as $bad) {
                try {
                    $pr->request($conn, 'catalog', $bad, 'oid');
                    $this->fail('akzeptiert');
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
            $pending = $pr->catalogResults('tst-health');
            $this->assertFalse($pending[0]['done'], 'wartet auf den Agent');
            $this->assertSame([], $pending[0]['rows']);
            $this->pdo->prepare("UPDATE connect_commands SET status = 'acknowledged', result_code = 'partial', result_data = ? WHERE id = ?")->execute([json_encode(['s' => [['i' => 'feed-a', 'c' => 'ok', 'n' => 3, 't' => 3, 'd' => '2026-12-20', 'm' => 120], ['i' => 'x', 'c' => 'http_404', 'n' => 0, 't' => 0, 'm' => 5]]]), $id]);
            $r = $pr->catalogResults('tst-health');
            $this->assertCount(1, $r);
            $this->assertTrue($r[0]['done']);
            $this->assertSame('partial', $r[0]['code']);
            $this->assertSame('feed-a', $r[0]['rows'][0]['i']);
            $this->assertSame([], $pr->catalogResults('tst-other'));
            $this->assertStringContainsString('404', \BlogSite\Connect\Probes::sourceHint('http_404'));
        } finally {
            $this->pdo->prepare('DELETE FROM connect_connections WHERE id = ?')->execute([$conn]);
        }
    }

    public function testRuleBuilderProbeModesAndSaveRules(): void
    {
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['tst-rt-' . bin2hex(random_bytes(3))]);
        $conn = (int) $this->pdo->lastInsertId();
        try {
            $pr = new \BlogSite\Connect\Probes($this->pdo, fn() => $this->t);
            $f = $pr->request($conn, 'catalog', ['catalog' => 'tst-rb', 'source' => 'feed-a', 'mode' => 'fields'], 'oid');
            $rules = ['items' => 'data.list', 'map' => ['title' => 'a.b', 'canonical_url' => 'link'], 'filter' => [['field' => 'title', 'op' => 'contains', 'value' => 'x']]];
            $p = $pr->request($conn, 'catalog', ['catalog' => 'tst-rb', 'source' => 'feed-a', 'mode' => 'preview', 'rules' => $rules], 'oid');
            $bad = [['mode' => 'fields'], ['mode' => 'x', 'source' => 'feed-a'], ['mode' => 'preview', 'source' => 'feed-a', 'rules' => ['map' => ['title' => 'a;b()']]], ['mode' => 'preview', 'source' => 'feed-a', 'rules' => ['map' => ['bogus' => 'a']]], ['mode' => 'preview', 'source' => 'feed-a', 'rules' => ['filter' => array_fill(0, 20, ['field' => 'title', 'op' => 'contains', 'value' => str_repeat('v', 99)])]]];
            foreach ($bad as $in) {
                try {
                    $pr->request($conn, 'catalog', ['catalog' => 'tst-rb'] + $in, 'oid');
                    $this->fail('akzeptiert');
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
            $this->assertSame([], $pr->catalogResults('tst-rb'), 'Rule-Builder-Aufträge erscheinen nicht im Health-Check');
            $this->assertFalse($pr->catalogRuleResult('tst-rb', 'feed-a', 'fields')['done']);
            $this->pdo->prepare("UPDATE connect_commands SET status = 'acknowledged', result_code = 'ok', result_data = ? WHERE id = ?")->execute([json_encode(['n' => 2, 'f' => [['p' => 'a.b', 'v' => 'x']]]), $f]);
            $this->assertSame('a.b', $pr->catalogRuleResult('tst-rb', 'feed-a', 'fields')['data']['f'][0]['p']);
            $this->assertNull($pr->catalogRuleResult('tst-rb', 'feed-b', 'fields'));
            $this->assertSame('data.list', json_decode((string) $this->pdo->query("SELECT params FROM connect_commands WHERE id = '$p'")->fetchColumn(), true)['rules']['items']);
        } finally {
            $this->pdo->prepare('DELETE FROM connect_connections WHERE id = ?')->execute([$conn]);
        }
    }

    /** @return array<string,mixed> */
    private function lookupSource(array $over = []): array
    {
        return array_replace_recursive(['id' => 'nvd-detail', 'name' => 'NVD', 'type' => 'json', 'url' => 'https://nvd.example.org/api?cveId={key}', 'trust' => 'official',
            'lookup' => ['keyType' => 'cve', 'batch' => 1, 'maxPerRun' => 10, 'minIntervalMs' => 7000, 'cacheDays' => 14],
            'rules' => ['items' => 'vulnerabilities', 'map' => ['external_id' => 'cve.id', 'title' => 'cve.id', 'references' => 'cve.references[].url', 'attr:cvss' => 'cve.metrics.cvssMetricV31[0].cvssData.baseScore']]], $over);
    }

    public function testDisplayRulesComeFromCatalogJsonAndKeyTypesFromLookupSources(): void
    {
        $kev = ['id' => 'kev', 'name' => 'K', 'type' => 'json', 'url' => 'https://example.org/k.json', 'trust' => 'official', 'enabled' => true, 'rules' => ['items' => 'x', 'map' => ['external_id' => 'id', 'title' => 'id']],
            'display' => ['badge' => 'Aktiv ausgenutzt', 'summary' => 'Wert {summary:percent} / {attr:cvss}', 'hideClassification' => true]];
        $ghsa = $this->lookupSource(['id' => 'ghsa-detail', 'enabled' => true, 'lookup' => ['keyType' => 'ghsa'], 'url' => 'https://example.org/api?id={key}']);
        $def = CatalogSchema::validate($this->def('tst-dp', ['sources' => [$kev, $ghsa]]));
        $this->assertSame(['badge' => 'Aktiv ausgenutzt', 'summary' => 'Wert {summary:percent} / {attr:cvss}', 'hideClassification' => true], $def['sources'][0]['display']);
        foreach ([['display' => ['summary' => '{unbekannt}']], ['display' => ['badge' => '<b>x</b>']], ['display' => []], ['display' => ['summary' => '{summary:html}']], ['display' => ['badge' => str_repeat('a', 61)]]] as $bad) {
            try {
                CatalogSchema::validate($this->def('tst-dp', ['sources' => [array_merge($kev, $bad)]]));
                $this->fail('muss abgelehnt werden');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->repo->save($def, 'x');
        $this->repo->setEnabled('tst-dp', true);
        $this->repo->ingest('tst-dp', 'kev', 'rt', [$this->rec('A1', ['title' => 'Fund CVE-2026-5000 und GHSA-jfh8-c2jp-5v3q', 'published_at' => gmdate('c', time() - 3600)])], false, 'ok', null);
        $this->repo->ingest('tst-dp', 'ghsa-detail', 'rt', [$this->rec('GHSA-jfh8-c2jp-5v3q', ['summary' => 'Advisory-Text', 'classification' => 'lookup', 'attributes' => ['severity' => 'high']])], false, 'ok', null);
        $this->repo->ingest('tst-dp', 'ghsa-detail', 'rt', [$this->rec('CVE-2026-5000', ['summary' => 'sollte nicht dienen', 'classification' => 'lookup'])], false, 'ok', null);
        $rows = (new \BlogSite\Knowledge\KnowledgeQuery($this->pdo, fn() => $this->t))->select(['tst-dp'], gmdate('Y-m-d H:i:s', time() - 86400), 20);
        $this->assertCount(1, $rows);
        $this->assertSame('Aktiv ausgenutzt', $rows[0]['display']['badge'], 'Darstellung aus der Catalog-Definition');
        $ids = array_column($rows[0]['enrich'] ?? [], 'id');
        $this->assertContains('GHSA-jfh8-c2jp-5v3q', $ids, 'Kennungstyp ghsa stammt aus der Lookup-Quelle des Catalogs');
        $this->assertNotContains('CVE-2026-5000', $ids, 'cve wird nicht angereichert, weil der Catalog keine cve-Lookup-Quelle hat');
    }

    public function testSourceAuthAcceptsOnlyAVariableName(): void
    {
        $src = static fn(array $x) => ['sources' => [['id' => 'feed-k', 'name' => 'K', 'type' => 'json', 'url' => 'https://example.org/a.json', 'trust' => 'official', 'enabled' => true, 'rules' => ['items' => 'x', 'map' => ['external_id' => 'id', 'title' => 'id']]] + $x]];
        $ok = CatalogSchema::validate($this->def('tst-au', $src(['auth' => ['envVar' => 'NVD_API_KEY', 'header' => 'apiKey']])));
        $this->assertSame(['envVar' => 'NVD_API_KEY', 'header' => 'apiKey'], $ok['sources'][0]['auth']);
        foreach ([['envVar' => 'HOME', 'header' => 'apiKey'], ['envVar' => 'nvd_api_key', 'header' => 'apiKey'], ['envVar' => 'X_API_KEY', 'header' => 'Authorization'], ['envVar' => 'abcdefghij0123456789_API_KEY']] as $bad) {
            try {
                CatalogSchema::validate($this->def('tst-au', $src(['auth' => $bad])));
                $this->fail('muss abgelehnt werden');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSourceMaxRecordsIsValidatedAndKept(): void
    {
        $src = static fn(array $x) => ['sources' => [array_merge(['id' => 'feed-j', 'name' => 'J', 'type' => 'json', 'url' => 'https://example.org/a.json', 'trust' => 'official', 'enabled' => true, 'rules' => ['items' => 'x', 'map' => ['external_id' => 'id', 'title' => 'n']]], $x)]];
        self::assertSame(500, CatalogSchema::validate($this->def('tst-mr', $src(['maxRecords' => 500])))['sources'][0]['maxRecords']);
        self::assertArrayNotHasKey('maxRecords', CatalogSchema::validate($this->def('tst-mr', $src([])))['sources'][0], 'ohne Angabe bleibt der Standard des Agents');
        foreach ([0, 501, -1, '200', 1.5, true] as $bad) {
            try {
                CatalogSchema::validate($this->def('tst-mr', $src(['maxRecords' => $bad])));
                $this->fail('muss abgelehnt werden: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSourceAttributionIsValidatedAndServedFromEnabledSourcesOnly(): void
    {
        $src = static fn(array $x) => ['sources' => [array_merge(['id' => 'feed-j', 'name' => 'J', 'type' => 'json', 'url' => 'https://example.org/a.json', 'trust' => 'official', 'enabled' => true, 'rules' => ['items' => 'x', 'map' => ['external_id' => 'id', 'title' => 'id']]], $x)]];
        $ok = CatalogSchema::validate($this->def('tst-at', $src(['attribution' => 'Dieses Produkt nutzt die Beispiel-API.', 'terms_url' => 'https://example.org/terms'])));
        $this->assertSame('Dieses Produkt nutzt die Beispiel-API.', $ok['sources'][0]['attribution']);
        foreach ([['attribution' => '<b>x</b>'], ['attribution' => str_repeat('a', 301)], ['terms_url' => 'http://example.org/t'], ['terms_url' => 'javascript:alert(1)']] as $bad) {
            try {
                CatalogSchema::validate($this->def('tst-at', $src($bad)));
                $this->fail('muss abgelehnt werden');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->repo->save($ok, 'x');
        $push = new \BlogSite\Connect\AgentPush($this->pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $r = $push->catalogs(0, ['op' => 'attributions', 'catalogs' => ['tst-at', 'unbekannt-x']]);
        $this->assertSame([['text' => 'Dieses Produkt nutzt die Beispiel-API.', 'terms' => 'https://example.org/terms']], $r['attributions']);
        $off = $ok;
        $off['sources'][0]['enabled'] = false;
        $this->repo->save($off, 'x');
        $this->assertSame([], $push->catalogs(0, ['op' => 'attributions', 'catalogs' => ['tst-at']])['attributions'], 'deaktivierte Quellen liefern keinen Hinweis');
    }

    public function testLookupPriorityAndStopIfFoundAreValidated(): void
    {
        $ok = CatalogSchema::validate($this->def('tst-pr', ['sources' => [$this->lookupSource(['lookup' => ['priority' => 10, 'stopIfFound' => true]])]]));
        $this->assertSame(10, $ok['sources'][0]['lookup']['priority']);
        $this->assertTrue($ok['sources'][0]['lookup']['stopIfFound']);
        $dflt = CatalogSchema::validate($this->def('tst-pr', ['sources' => [$this->lookupSource()]]));
        $this->assertSame(50, $dflt['sources'][0]['lookup']['priority'], 'Standardpriorität');
        $this->assertArrayNotHasKey('stopIfFound', $dflt['sources'][0]['lookup']);
        foreach ([0, 101, 'x'] as $bad) {
            try {
                CatalogSchema::validate($this->def('tst-pr', ['sources' => [$this->lookupSource(['lookup' => ['priority' => $bad]])]]));
                $this->fail('Priorität muss abgelehnt werden: ' . $bad);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMapPathAlternativesAreValidatedStrictly(): void
    {
        $mk = static fn(string $path) => ['sources' => [['id' => 'feed-j', 'name' => 'J', 'type' => 'json', 'url' => 'https://example.org/a.json', 'trust' => 'official', 'enabled' => false, 'rules' => ['items' => 'x', 'map' => ['external_id' => 'id', 'title' => 'id', 'attr:cvss' => $path]]]]];
        $ok = CatalogSchema::validate($this->def('tst-alt', $mk('a.b|c.d[0].e|f')));
        $this->assertSame('a.b|c.d[0].e|f', $ok['sources'][0]['rules']['map']['attr:cvss']);
        foreach (['a|b|c|d|e', 'a| b', 'a||', 'a;b', '|'] as $bad) {
            try {
                CatalogSchema::validate($this->def('tst-alt', $mk($bad)));
                $this->fail('muss abgelehnt werden: ' . $bad);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLookupSourceSchemaIsStrict(): void
    {
        $ok = CatalogSchema::validate($this->def('tst-lk', ['sources' => [$this->lookupSource()]]));
        $this->assertSame('cve', $ok['sources'][0]['lookup']['keyType']);
        $this->assertSame(10, $ok['sources'][0]['lookup']['maxPerRun']);
        $this->assertSame('cve.references[].url', $ok['sources'][0]['rules']['map']['references']);
        $this->assertSame('cve.metrics.cvssMetricV31[0].cvssData.baseScore', $ok['sources'][0]['rules']['map']['attr:cvss']);
        $with = CatalogSchema::validate($this->def('tst-lk', ['sources' => [['id' => 'aa', 'type' => 'rss', 'url' => 'https://example.org/f.xml', 'rules' => ['detectLinks' => true]]]]));
        $this->assertTrue($with['sources'][0]['rules']['detectLinks']);
        $bad = [
            ['url' => 'https://example.org/api'],                                   // kein Platzhalter
            ['url' => 'https://{key}.example.org/api'],                              // Platzhalter im Hostnamen
            ['url' => 'https://example.org/{key}/{key}'],                            // zweimal
            ['url' => 'https://example.org/a?x={key}&y={other}'],                    // fremder Platzhalter
            ['url' => 'http://example.org/{key}'],                                   // kein https
            ['lookup' => ['keyType' => '.*']],                                       // freier Ausdruck statt Kennungstyp
            ['lookup' => ['maxPerRun' => 5000]],
            ['lookup' => ['minIntervalMs' => -1]],
            ['type' => 'rss'],
            ['rules' => ['map' => ['attr:Bad Name' => 'a']]],
            ['rules' => ['map' => ['attr:x' => 'a;b()']]],
        ];
        foreach ($bad as $i => $o) {
            try {
                CatalogSchema::validate($this->def('tst-lk', ['sources' => [$this->lookupSource($o)]]));
                $this->fail('akzeptiert: ' . $i);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        try { // Platzhalter in normalen Quellen ist verboten
            CatalogSchema::validate($this->def('tst-lk', ['sources' => [['id' => 'aa', 'type' => 'json', 'url' => 'https://example.org/{key}']]]));
            $this->fail('akzeptiert');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testLookupRecordsEnrichSelectionAndPreviewKeyIsPassedToProbe(): void
    {
        $def = $this->def('tst-lk2', ['sources' => [['id' => 'kev', 'type' => 'json', 'url' => 'https://example.org/k.json', 'trust' => 'official', 'enabled' => true], $this->lookupSource(['enabled' => true])]]);
        $this->repo->save($def, 'x');
        $this->repo->setEnabled('tst-lk2', true);
        $this->repo->ingest('tst-lk2', 'kev', 'rt', [$this->rec('CVE-2026-4242', ['title' => 'Apple AirDrop', 'published_at' => gmdate('c', time() - 3600)])], false, 'ok', null);
        $this->repo->ingest('tst-lk2', 'nvd-detail', 'rt', [$this->rec('CVE-2026-4242', ['summary' => 'Beschreibung vom NVD', 'classification' => 'lookup', 'attributes' => ['cvss' => '9.8', 'severity' => 'CRITICAL'], 'evidence' => ['https://vendor.example/a']])], false, 'ok', null);
        $rows = (new \BlogSite\Knowledge\KnowledgeQuery($this->pdo, fn() => $this->t))->select(['tst-lk2'], gmdate('Y-m-d H:i:s', time() - 86400), 20);
        $this->assertCount(1, $rows, 'Lookup-Datensätze sind keine eigenen Einträge der Auswahl');
        $this->assertSame('CVE-2026-4242', $rows[0]['external_id']);
        $this->assertSame('nvd-detail', $rows[0]['enrich'][0]['source']);
        $this->assertSame('9.8', $rows[0]['enrich'][0]['attributes']['cvss']);

        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['tst-rt-' . bin2hex(random_bytes(3))]);
        $conn = (int) $this->pdo->lastInsertId();
        try {
            $pr = new \BlogSite\Connect\Probes($this->pdo, fn() => $this->t);
            $id = $pr->request($conn, 'catalog', ['catalog' => 'tst-lk2', 'source' => 'nvd-detail', 'mode' => 'preview', 'key' => 'CVE-2027-20601', 'rules' => ['map' => ['title' => 'a']]], 'oid');
            $this->assertSame('CVE-2027-20601', json_decode((string) $this->pdo->query("SELECT params FROM connect_commands WHERE id = '$id'")->fetchColumn(), true)['key']);
            $this->expectException(\InvalidArgumentException::class);
            $pr->request($conn, 'catalog', ['catalog' => 'tst-lk2', 'source' => 'nvd-detail', 'mode' => 'fields', 'key' => 'x; DROP'], 'oid');
        } finally {
            $this->pdo->prepare('DELETE FROM connect_connections WHERE id = ?')->execute([$conn]);
        }
    }

    public function testQueuedFetchIsVisibleUntilAgentAcknowledges(): void
    {
        $rt = (new \BlogSite\Connect\ConfigService($this->pdo, $this->clock ?? static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))))->runtimes();
        if (!$rt) {
            $this->markTestSkipped('Keine Runtime in der Datenbank.');
        }
        $this->repo->save($this->def('tst-q', ['sources' => [['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'trust' => 'official', 'enabled' => true]]]), 'x');
        $this->repo->setEnabled('tst-q', true);
        $push = new \BlogSite\Connect\AgentPush($this->pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->assertNull($this->repo->statusAll()['tst-q']['queued']);
        $push->enqueueCommand((int) $rt[0]['id'], null, 'catalog.fetch', 'tst-oid', ['catalog' => 'tst-q']);
        try {
            $q = $this->repo->statusAll()['tst-q']['queued'];
            $this->assertSame(1, $q['n']);
            $this->assertSame('pending', $q['state']);
            $this->pdo->exec("UPDATE connect_commands SET status = 'acknowledged' WHERE created_by = 'tst-oid'");
            $this->assertSame('delivered', $this->repo->statusAll()['tst-q']['queued']['state'], 'bestätigt: übernommen, Abruf startet');
            $this->pdo->exec("UPDATE connect_commands SET created_at = '2026-12-27 09:50:00' WHERE created_by = 'tst-oid'");
            $this->assertNull($this->repo->statusAll()['tst-q']['queued'], 'nach Ablauf der Wartezeit nicht mehr angezeigt');
        } finally {
            $this->pdo->exec("DELETE FROM connect_commands WHERE created_by = 'tst-oid'");
        }
    }

    public function testRunningStatusFromStartAndEndReports(): void
    {
        $this->repo->save($this->def('tst-run', ['sources' => [['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'trust' => 'official', 'enabled' => true]]]), 'x');
        $this->repo->setEnabled('tst-run', true);
        $this->assertSame([], $this->repo->statusAll()['tst-run']['running']);
        $this->repo->activity('tst-run', 'feed-a', 'rt', true);
        $this->repo->activity('nicht-da', 'feed-a', 'rt', true); // unbekannter Catalog: ignoriert
        $this->assertSame('feed-a', $this->repo->statusAll()['tst-run']['running'][0]['source']);
        $st = $this->repo->status('tst-run');
        $this->assertNotNull($st['sources'][0]['running']);
        $this->assertNotNull($st['queue'][0]['running']);
        $this->repo->activity('tst-run', 'feed-a', 'rt', false);
        $this->assertSame([], $this->repo->statusAll()['tst-run']['running'], 'Ende meldet ab');
        $this->repo->activity('tst-run', 'feed-a', 'rt', true);
        $this->pdo->exec("UPDATE catalog_activity SET started_at = '2020-01-01 00:00:00' WHERE catalog_id = " . (int) $this->repo->get('tst-run')['id']);
        $this->assertSame([], $this->repo->running()['tst-run'] ?? [], 'abgestürzter Agent: Meldung verfällt');
        $this->repo->activity('tst-run', 'feed-a', 'rt', false);
    }

    public function testDisabledSourcesDoNotMakeCatalogOverdueOrFailing(): void
    {
        $this->repo->save($this->def('tst-off', ['sources' => [
            ['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'trust' => 'official', 'enabled' => true],
            ['id' => 'feed-b', 'name' => 'B', 'type' => 'rss', 'url' => 'https://example.org/b.xml', 'trust' => 'official', 'enabled' => false],
        ]]), 'x');
        $this->repo->setEnabled('tst-off', true);
        $this->repo->ingest('tst-off', 'feed-a', 'rt', [$this->rec('a1')], false, 'ok', '2026-12-27 12:00:00');
        $this->repo->ingest('tst-off', 'feed-b', 'rt', [$this->rec('b1')], false, 'http_500', '2020-01-01 00:00:00');
        $a = $this->repo->statusAll()['tst-off'];
        $this->assertSame('2026-12-27 12:00:00', $a['next_at'], 'alter Termin der deaktivierten Quelle zählt nicht');
        $this->assertSame(0, $a['failing'], 'Fehler einer deaktivierten Quelle zählt nicht');
        $this->repo->ingest('tst-off', 'feed-b', 'rt', [$this->rec('b2')], false, 'ok', null, ['k' => 9, 't' => 1, 'ok' => 1, 'f' => 0, 'p' => 8]);
        $this->assertSame(0, $this->repo->statusAll()['tst-off']['open_keys'], 'offene Kennungen einer deaktivierten Quelle zählen nicht');
    }

    public function testProcessingStatusAndQueuePerSource(): void
    {
        $def = $this->def('tst-st', ['sources' => [['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'trust' => 'official', 'enabled' => true], $this->lookupSource(['enabled' => true])]]);
        $this->repo->save($def, 'x');
        $this->repo->setEnabled('tst-st', true);
        $this->assertSame(0, $this->repo->statusAll()['tst-st']['runs']);
        $this->assertSame([], array_filter($this->repo->status('tst-st')['sources'], static fn($r) => $r['last_at'] !== null), 'vor dem ersten Lauf nichts gemeldet');
        $this->repo->ingest('tst-st', 'feed-a', 'rt', [$this->rec('a1'), $this->rec('a2')], false, 'ok', '2026-12-27 11:00:00');
        $this->repo->ingest('tst-st', 'feed-a', 'rt', [$this->rec('a1'), $this->rec('a3')], false, 'ok', '2026-12-27 12:00:00');
        $this->repo->ingest('tst-st', 'nvd-detail', 'rt', [$this->rec('CVE-2026-1', ['classification' => 'lookup'])], false, 'ok', '2026-12-27 10:30:00', ['k' => 12, 't' => 10, 'ok' => 9, 'f' => 1, 'p' => 2, 'x' => 99, 'c' => ['http_429' => 1, 'ok' => '9', 'Bad Code!' => 5, 'a<b' => 1]]);
        $all = $this->repo->statusAll()['tst-st'];
        $this->assertSame(3, $all['runs']);
        $this->assertSame(3, $all['runs24']);
        $this->assertSame('2026-12-27 10:30:00', $all['next_at'], 'frühester nächster Abruf');
        $st = $this->repo->status('tst-st');
        $by = array_column($st['sources'], null, 'id');
        $this->assertSame(2, $by['feed-a']['runs']);
        $this->assertSame(1, $by['feed-a']['new'], 'letzter Lauf: a3 neu, a1 gleich');
        $this->assertSame(1, $by['feed-a']['same']);
        $this->assertTrue($by['nvd-detail']['lookup']);
        $this->assertSame(['k' => 12, 't' => 10, 'ok' => 9, 'f' => 1, 'p' => 2, 'c' => ['http_429' => 1, 'ok' => 9]], $by['nvd-detail']['info'], 'nur bekannte Zähler als Zahlen; Fehlercodes nur [a-z0-9_]');
        $this->assertSame(2, $all['open_keys'], 'offene Lookup-Kennungen im Catalog');
        $this->assertSame(1, $all['lookup_sources']);
        $this->assertSame(10, $by['nvd-detail']['maxPerRun']);
        $this->assertSame('nvd-detail', $st['queue'][0]['id'], 'Warteschlange nach Fälligkeit');
        $this->assertSame(2, $st['queue'][0]['pending']);
        $this->assertCount(3, $st['recent']);
        $this->assertSame('A', $st['recent'][1]['name']);
        $html = \BlogSite\View::render('catalog', ['identity' => null, 'csrf' => 'x', 'message' => null, 'ok' => true, 'canManage' => false, 'offline' => [], 'key' => 'tst-st', 'c' => $this->repo->get('tst-st') + ['version_no' => 1], 'tab' => 'status', 'status' => $st,
            'filters' => ['source' => '', 'q' => '', 'class' => '', 'from' => '', 'to' => ''], 'records' => [], 'history' => [], 'recJson' => null, 'versions' => [], 'runs' => [], 'checks' => [], 'src' => '', 'rbForm' => null, 'rb' => null, 'runtimes' => [], 'purgeable' => ['records' => 0, 'revisions' => 0], 'agentStatus' => [], 'gaps' => []]);
        $this->assertStringContainsString('2 von 12 Kennungen noch offen', $html);
        $this->assertStringContainsString('offen 2', $html);
    }

    public function testAgentStatusAndNextFetchPerRuntime(): void
    {
        $this->repo->save($this->def('tst-one'), 'oid');
        $this->assertSame([], $this->repo->agentStatus('tst-one'), 'noch kein Abruf');
        $this->repo->setEnabled('tst-one', true);
        $this->repo->ingest('tst-one', 'feed-a', 'rt-1', [$this->rec('1')]);
        $this->repo->ingest('tst-one', 'feed-a', 'rt-2', [], false, 'http_404');
        $s = array_column($this->repo->agentStatus('tst-one'), null, 'runtime');
        $this->assertSame(0, $s['rt-1']['failing']);
        $this->assertSame(1, $s['rt-2']['failing']);
        $this->assertSame('2026-12-27 11:00:00', $s['rt-1']['next_at'], 'ohne Meldung: letzter Abruf + 1 Stunde');
        $this->assertFalse($s['rt-1']['reported']);
        $this->repo->ingest('tst-one', 'feed-a', 'rt-3', [$this->rec('1')], false, 'ok', '2026-12-27 10:45:00');
        $this->repo->ingest('tst-one', 'feed-a', 'rt-4', [$this->rec('1')], false, 'ok', '2030-01-01 00:00:00');
        $s = array_column($this->repo->agentStatus('tst-one'), null, 'runtime');
        $this->assertSame('2026-12-27 10:45:00', $s['rt-3']['next_at']);
        $this->assertTrue($s['rt-3']['reported']);
        $this->assertFalse($s['rt-4']['reported'], 'unplausible Meldung wird verworfen');
        $v = $this->repo->forAgent(['tst-one', 'tst-nope'], 'rt-2');
        $this->assertSame(1, $v[0]['failing']);
        $this->assertTrue($v[1]['missing']);
        $this->repo->setEnabled('tst-one', false);
        $this->assertNull($this->repo->agentStatus('tst-one')[0]['next_at'], 'deaktiviert: kein nächster Abruf');
        $this->assertNull($this->repo->forAgent(['tst-one'], 'rt-none')[0]['last_at']);
    }

    public function testSourceRegistrySharesOneSourceAcrossCatalogs(): void
    {
        $a = $this->def('tst-reg-a');
        $b = $this->def('tst-reg-b');
        $this->repo->save($a, 'oid');
        $this->repo->save($b, 'oid');
        $shared = array_values(array_filter($this->repo->registry(), static fn($r) => in_array('tst-reg-a', $r['catalogs'], true)));
        $this->assertNotEmpty($shared);
        $this->assertContains('tst-reg-b', $shared[0]['catalogs'], 'gleiche Quelle (Typ+URL) steht einmal im Register und gehört beiden Catalogs');
        $this->assertContains($shared[0]['check_status'], ['unverified', 'verified', 'failed']);
        $b2 = $b;
        $b2['sources'][0]['url'] = 'https://other.example.org/feed';
        $this->repo->save($b2, 'oid');
        $r = array_values(array_filter($this->repo->registry(), static fn($x) => in_array('tst-reg-a', $x['catalogs'], true)));
        $this->assertNotContains('tst-reg-b', $r[0]['catalogs'], 'nach der Änderung referenziert B die alte Quelle nicht mehr');
    }

    public function testFactsAreStoredWithEvidenceAndContradictionsSurvive(): void
    {
        $svc = 'Dienst X ' . bin2hex(random_bytes(4));
        $this->repo->save($this->def('tst-one'), 'oid');
        $this->repo->setEnabled('tst-one', true);
        $a = $this->rec('1', ['title' => 'Dienst X wird eingestellt']) + ['facts' => [
            ['e' => ['t' => 'item', 'n' => $svc], 'p' => 'retirement_date', 'v' => '2026-09-30'],
            ['e' => ['t' => 'cve', 'n' => 'CVE-2026-1111'], 'p' => 'referenced_by', 'v' => 'https://example.org/a'],
            ['e' => ['t' => 'bogus', 'n' => 'x'], 'p' => 'retirement_date', 'v' => '2026-01-01'],
            ['e' => ['t' => 'item', 'n' => $svc], 'p' => 'Bad Predicate', 'v' => 'x'],
        ]];
        $this->repo->ingest('tst-one', 'feed-a', 'rt', [$a]);
        $kn = new \BlogSite\Knowledge\KnowledgeRepository($this->pdo, fn() => $this->t);
        $f = $kn->facts('retirement_date', $svc);
        $this->assertCount(1, $f);
        $this->assertSame('extracted', $f[0]['origin']);
        $this->assertNotEmpty($f[0]['source_url'] ?? $f[0]['observed_at']);
        $this->assertSame([], array_filter($kn->contradictions(), fn($c) => $c['entity'] === $svc));
        $b = $this->rec('2', ['title' => 'Dienst X: neuer Termin']) + ['facts' => [['e' => ['t' => 'item', 'n' => $svc], 'p' => 'retirement_date', 'v' => '2026-12-31']]];
        $this->repo->ingest('tst-one', 'feed-a', 'rt', [$b]);
        $c = array_values(array_filter($kn->contradictions(), fn($x) => $x['entity'] === $svc));
        $this->assertSame(['2026-09-30', '2026-12-31'], $c[0]['values'], 'Widerspruch bleibt erhalten, nichts wird überschrieben');
        $e = $kn->entity('item', $svc);
        foreach ([['ai', null, true], ['extracted', null, false], ['confirmed', 1, false], ['bogus', 1, false]] as [$origin, $ev, $okExpected]) {
            try {
                $kn->addFact($e, 'note', 'v-' . $origin, $origin, $ev);
                $this->assertTrue($okExpected, $origin);
            } catch (\InvalidArgumentException) {
                $this->assertFalse($okExpected, $origin);
            }
        }
        $aiFact = $kn->facts('note', $svc)[0];
        $this->assertSame('unvalidated', $aiFact['status'], 'KI-Fakt ist nie bestätigt');
        $this->assertSame('verified', array_values(array_filter($this->repo->registry(), static fn($r) => in_array('tst-one', $r['catalogs'], true)))[0]['check_status'], 'Registry-Prüfstatus aus echtem Abruf');
        $this->assertGreaterThan(0, $kn->counts()['facts']);
    }

    public function testLinkPolicyValidationAndDocumentStoreEnforcesHosts(): void
    {
        foreach ([['hosts' => ['localhost']], ['hosts' => ['10.0.0.1']], ['hosts' => ['a.example.org'], 'paths' => ['docs']], ['hosts' => ['a.example.org'], 'types' => ['exe']], ['hosts' => ['a.example.org'], 'maxLinks' => 9]] as $bad) {
            try {
                \BlogSite\Catalog\CatalogSchema::linkPolicy($bad);
                $this->fail('akzeptiert');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertFalse(\BlogSite\Catalog\CatalogSchema::linkPolicy(['enabled' => true, 'hosts' => []])['enabled'], 'ohne Hosts nie aktiv');
        $def = $this->def('tst-dl') + ['linkPolicy' => ['enabled' => true, 'hosts' => ['learn.example.org'], 'paths' => ['/docs'], 'types' => ['html'], 'maxLinks' => 2]];
        $this->repo->save($def, 'oid');
        $this->repo->setEnabled('tst-dl', true);
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['tst-rt-' . bin2hex(random_bytes(3))]);
        $conn = (int) $this->pdo->lastInsertId();
        try {
            $push = new \BlogSite\Connect\AgentPush($this->pdo, fn() => $this->t);
            $url = 'https://learn.example.org/docs/' . bin2hex(random_bytes(3));
            $doc = ['op' => 'document', 'catalog' => 'tst-dl', 'source' => 'feed-a', 'url' => $url, 'title' => 'Retirement', 'type' => 'html', 'hash' => str_repeat('a', 64), 'status' => 'ok',
                'sections' => [['h' => 'Dienst', 't' => 'Dienst wird im September eingestellt'], ['h' => '', 't' => '']], 'facts' => [['e' => ['t' => 'item', 'n' => 'Dienst'], 'p' => 'retirement_date', 'v' => '2026-09-30']]];
            $r = $push->catalogs($conn, $doc)['result'];
            $this->assertSame(1, $r['sections']);
            $this->assertSame(1, $r['facts']);
            $got = $push->catalogs($conn, ['op' => 'get_document', 'url' => $url])['document'];
            $this->assertSame('Retirement', $got['title']);
            $this->assertSame('Dienst', $got['sections'][0]['heading']);
            foreach ([['url' => 'https://evil.example.net/docs/x'], ['url' => 'https://learn.example.org/other/x'], ['catalog' => 'tst-one-none'], ['url' => 'http://learn.example.org/docs/x']] as $bad) {
                try {
                    $push->catalogs($conn, $bad + $doc);
                    $this->fail('akzeptiert');
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
            $gapUrl = 'https://learn.example.org/docs/gap-' . bin2hex(random_bytes(3));
            $push->catalogs($conn, ['op' => 'document', 'catalog' => 'tst-dl', 'source' => 'feed-a', 'url' => $gapUrl, 'status' => 'http_404']);
            $gaps = array_column($push->catalogs($conn, ['op' => 'gaps', 'catalog' => 'tst-dl'])['gaps'], 'status', 'url');
            $this->assertSame('http_404', $gaps[$gapUrl], 'nicht abrufbare Referenz ist eine sichtbare Wissenslücke');
            $this->assertSame([], $push->catalogs($conn, ['op' => 'get_document', 'url' => $gapUrl])['document']['sections']);
        } finally {
            $this->pdo->prepare('DELETE FROM connect_connections WHERE id = ?')->execute([$conn]);
        }
    }

    public function testSearchEvidenceChangesAndRelatedItems(): void
    {
        $this->repo->save($this->def('tst-one'), 'oid');
        $this->repo->setEnabled('tst-one', true);
        $tag = 'zyxwv' . bin2hex(random_bytes(3));
        $cve = 'CVE-2026-' . random_int(1000, 9999);
        $f = [['e' => ['t' => 'cve', 'n' => $cve], 'p' => 'referenced_by', 'v' => 'x']];
        $this->repo->ingest('tst-one', 'feed-a', 'rt', [$this->rec('1', ['title' => "Sicherheitsupdate $tag eins"]) + ['facts' => $f], $this->rec('2', ['title' => 'Anderes Thema', 'canonical_url' => 'https://example.org/z2']) + ['facts' => $f]]);
        $this->repo->ingest('tst-one', 'feed-a', 'rt', [$this->rec('1', ['title' => "Sicherheitsupdate $tag eins", 'summary' => 'geändert'])]);
        $push = new \BlogSite\Connect\AgentPush($this->pdo, fn() => $this->t);
        $res = $push->catalogs(1, ['op' => 'search', 'q' => $tag, 'catalog' => 'tst-one'])['results'];
        $this->assertCount(1, $res);
        $id = (int) $res[0]['id'];
        $this->assertSame('tst-one', $push->catalogs(1, ['op' => 'get_item', 'id' => $id])['item']['catalog']);
        $ev = $push->catalogs(1, ['op' => 'get_evidence', 'id' => $id])['evidence'];
        $this->assertSame($cve, $ev[0]['facts'][0]['entity']);
        $rel = $push->catalogs(1, ['op' => 'get_related', 'id' => $id])['related'];
        $this->assertSame('Anderes Thema', $rel[0]['title'], 'gemeinsame CVE verbindet Einträge');
        $ch = $push->catalogs(1, ['op' => 'get_changes', 'catalog' => 'tst-one', 'since' => '2020-01-01'])['changes'];
        $this->assertSame(2, (int) $ch[0]['revision_no']);
        $this->assertSame([], $push->catalogs(1, ['op' => 'search', 'q' => 'nichtvorhandenxyz', 'catalog' => 'tst-one'])['results']);
    }

    public function testCsvDelimiterRuleIsValidatedAndOnlyAllowedForCsv(): void
    {
        foreach ([';', 'tab', 'auto', ','] as $d) {
            $def = $this->def('tst-csv', ['sources' => [['id' => 'tab-a', 'name' => 'A', 'type' => 'csv', 'url' => 'https://example.org/data.csv', 'trust' => 'official', 'rules' => ['delimiter' => $d]]]]);
            $out = \BlogSite\Catalog\CatalogSchema::validate($def);
            $this->assertSame($d, $out['sources'][0]['rules']['delimiter'], 'Trennzeichen ' . $d . ' bleibt erhalten');
        }
        foreach (['|', "\t", 'x', ';;'] as $bad) {
            try {
                \BlogSite\Catalog\CatalogSchema::validate($this->def('tst-csv', ['sources' => [['id' => 'tab-a', 'name' => 'A', 'type' => 'csv', 'url' => 'https://example.org/data.csv', 'trust' => 'official', 'rules' => ['delimiter' => $bad]]]]));
                $this->fail('Trennzeichen müsste abgelehnt werden: ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Trennzeichen', $e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('nur bei Quellentyp csv');
        \BlogSite\Catalog\CatalogSchema::validate($this->def('tst-csv', ['sources' => [['id' => 'feed-a', 'name' => 'A', 'type' => 'json', 'url' => 'https://example.org/f.json', 'trust' => 'official', 'rules' => ['delimiter' => ';']]]]));
    }
}
