<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\CatalogRepository;
use BlogSite\Connect\AgentPush;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/**
 * Enrichment Ende-zu-Ende, Server-Teil (ADR-CATALOG-029): eindeutige Datensatz-Identität, Erhalt des letzten Erfolgs, Provenance mehrerer Regeln,
 * kanonischer Enrichment-Hash, Upload-Quittungen. Nur synthetische `tst-`-Daten (Aufräumen wie CatalogEnrichmentStoreTest).
 */
final class EnrichmentE2ETest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private CatalogRepository $repo;
    private AgentPush $push;
    private const CAT = 'tst-e2e';
    private const URL = 'https://www.heise.de/news/a-5225479.html';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT enrichment_hash, last_ok_at FROM catalog_records r JOIN catalog_enrichment_results e ON e.record_id = r.id LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 063.');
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

    private function clean(): void
    {
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-%'");
    }

    /** Catalog mit zwei Quellen (gleiche Kennung in beiden) und zwei Regeln. */
    private function setup2(array $extraRules = []): void
    {
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
        $d['id'] = self::CAT;
        $d['visibility'] = 'public';
        $d['enrichment']['enabled'] = true;
        $r1 = $d['enrichment']['rules'][0];
        $r1['enabled'] = true;
        $r1['sourceIds'] = [];
        $r2 = $r1;
        $r2['id'] = 'heise-article-2';
        $r2['name'] = 'Zweite Regel';
        $d['enrichment']['rules'] = array_merge([$r1, $r2], $extraRules);
        $s1 = $d['sources'][0];
        $s1['enabled'] = true;
        $s2 = $s1;
        $s2['id'] = 'heise-two';
        $d['sources'] = [$s1, $s2];
        $this->repo->save($d, 'oid');
        $this->repo->setEnabled(self::CAT, true);
        foreach (['heise-security' => 'Von Quelle 1', 'heise-two' => 'Von Quelle 2'] as $src => $title) {
            $this->push->catalogs(1, ['op' => 'ingest', 'catalog' => self::CAT, 'source' => $src, 'records' => [['external_id' => 'CVE-2099-12345', 'title' => $title, 'summary' => 'x', 'canonical_url' => self::URL, 'published_at' => '2026-12-28T08:00:00Z']]]);
        }
    }

    /** @param array<string,mixed> $o @return array<string,mixed> */
    private function res(array $o = []): array
    {
        return $o + ['source' => 'heise-security', 'external_id' => 'CVE-2099-12345', 'rule' => 'heise-article', 'status' => 'ok', 'code' => 'ok', 'configHash' => 'abcdef0123456789',
            'data' => ['url' => self::URL, 'title' => 'Titel'], 'identifiers' => ['cve' => ['CVE-2099-12345']], 'references' => ['https://vendor.example/a'], 'provenance' => [['field' => 'title', 'at' => $this->t->format('c')]]];
    }

    /** @param list<array<string,mixed>> $items @return array<string,mixed> */
    private function send(array $items): array
    {
        return $this->push->catalogs(1, ['op' => 'enrich', 'catalog' => self::CAT, 'results' => $items])['result'];
    }

    private function row(string $source, string $rule = 'heise-article'): array
    {
        $st = $this->pdo->prepare('SELECT e.*, r.enrichment_hash, r.enriched_at FROM catalog_enrichment_results e JOIN catalog_records r ON r.id = e.record_id JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = ? AND r.source_id = ? AND e.rule_id = ?');
        $st->execute([self::CAT, $source, $rule]);
        return (array) $st->fetch();
    }

    public function testRecordIdentityIsCatalogSourceExternalId(): void
    {
        $this->setup2();
        $r = $this->send([$this->res(), $this->res(['source' => 'heise-two', 'data' => ['url' => self::URL, 'title' => 'Aus Quelle 2']])]);
        $this->assertSame([2, 0], [$r['stored'], $r['rejected']]);
        $this->assertSame('Titel', json_decode((string) $this->row('heise-security')['data'], true)['title']);
        $this->assertSame('Aus Quelle 2', json_decode((string) $this->row('heise-two')['data'], true)['title'], 'kein Überschreiben zwischen Quellen');
        $this->assertSame('stored', $r['acks'][0]['s']);
    }

    public function testLegacyAgentWithoutSourceIsAmbiguousWhenTwoRecordsShareTheId(): void
    {
        $this->setup2();
        $old = $this->res();
        unset($old['source']);
        $r = $this->send([$old]);
        $this->assertSame([0, 1], [$r['stored'], $r['rejected']]);
        $this->assertSame(['ambiguous' => 1], $r['reasons']);
        $this->assertSame('rejected', $r['acks'][0]['s']);
        $this->assertSame('ambiguous', $r['acks'][0]['r']);
        $this->assertStringContainsString('CVE-2099-12345', $r['acks'][0]['k']);
    }

    public function testRejectionReasonsAreCountedPerCode(): void
    {
        $this->setup2();
        $r = $this->send([$this->res(['external_id' => 'nope']), $this->res(['status' => 'weird']), $this->res(['data' => ['url' => 'https://evil.example/x']]), $this->res(['rule' => 'unknown-rule'])]);
        $this->assertSame(0, $r['stored']);
        $this->assertSame(['record_not_found' => 1, 'status_invalid' => 1, 'host_not_allowed' => 1, 'rule_unknown' => 1], $r['reasons']);
    }

    public function testLastSuccessIsKeptWhenLaterAttemptsFail(): void
    {
        $this->setup2();
        $this->send([$this->res()]);
        $ok = $this->row('heise-security');
        $this->assertSame('ok', $ok['status']);
        $this->t = $this->t->modify('+1 hour');
        $this->push = new AgentPush($this->pdo, fn() => $this->t);
        foreach (['rate_limited', 'http_500', 'timeout'] as $code) {
            $this->send([$this->res(['status' => 'failed', 'code' => $code, 'data' => null, 'identifiers' => [], 'references' => []])]);
        }
        $row = $this->row('heise-security');
        $this->assertSame('ok', $row['status'], 'Erfolg bleibt der Status des Ergebnisses');
        $this->assertSame($ok['data'], $row['data']);
        $this->assertSame($ok['content_hash'], $row['content_hash']);
        $this->assertSame($ok['last_ok_at'], $row['last_ok_at']);
        $this->assertSame(['failed', 'timeout', 3], [$row['attempt_status'], $row['attempt_code'], (int) $row['attempts']]);
        $this->assertSame(['CVE-2099-12345'], $this->pdo->query("SELECT id_value FROM catalog_item_identifiers i JOIN catalog_records r ON r.id = i.record_id WHERE r.source_id = 'heise-security'")->fetchAll(\PDO::FETCH_COLUMN), 'Kennungen bleiben');
        $this->send([$this->res(['data' => ['url' => self::URL, 'title' => 'Neu']])]);
        $this->assertSame(0, (int) $this->row('heise-security')['attempts'], 'neuer Erfolg setzt den Zähler zurück');
    }

    public function testNeverSuccessfulRowShowsTheAttempt(): void
    {
        $this->setup2();
        $this->send([$this->res(['status' => 'failed', 'code' => 'http_404', 'data' => null])]);
        $row = $this->row('heise-security');
        $this->assertSame(['failed', 'http_404', null], [$row['status'], $row['code'], $row['data']]);
        $this->assertNull($row['last_ok_at']);
    }

    public function testUrlListsAreValidatedPerAddress(): void
    {
        $this->setup2();
        $mixed = ['items' => [['url' => self::URL, 'title' => 'a'], ['url' => 'https://evil.example/x'], ['url' => 'http://www.heise.de/y'], ['url' => 'https://www.heise.de/news/b-1.html']]];
        $r = $this->send([$this->res(['data' => $mixed])]);
        $this->assertSame(1, $r['stored']);
        $d = json_decode((string) $this->row('heise-security')['data'], true);
        $this->assertSame([self::URL, 'https://www.heise.de/news/b-1.html'], array_column($d['items'], 'url'), 'ungültige Adressen fallen einzeln weg');
        $list = [['url' => self::URL, 'title' => 'a']];
        $this->assertSame(1, $this->send([$this->res(['source' => 'heise-two', 'data' => $list])])['stored'], 'alte Listenform bleibt gültig');
        $this->assertSame(['host_not_allowed' => 1], $this->send([$this->res(['data' => ['items' => [['url' => 'https://evil.example/a']]]])])['reasons']);
    }

    public function testReferenceUrlAcceptsSingleObjectAndListAndRejectsInvalidShapes(): void
    {
        $this->setup2();
        $one = ['url' => self::URL, 'title' => 'a'];
        $this->assertSame(1, $this->send([$this->res(['data' => $one])])['stored'], 'Einzelobjekt (alte Agents)');
        $d = json_decode((string) $this->row('heise-security')['data'], true);
        $this->assertSame(self::URL, $d['url']);
        $this->assertSame(1, $this->send([$this->res(['data' => [$one, ['url' => 'https://www.heise.de/news/c-2.html']]])])['stored'], 'Liste je Wert (aktueller Agent)');
        $d = json_decode((string) $this->row('heise-security')['data'], true);
        $this->assertCount(2, $d);
        $this->assertSame(['host_not_allowed' => 1], $this->send([$this->res(['data' => []])])['reasons'], 'leere Liste wird nicht als Erfolg gespeichert');
        $this->assertSame(['host_not_allowed' => 1], $this->send([$this->res(['data' => [['title' => 'ohne Adresse']]])])['reasons'], 'Eintrag ohne url');
        $this->assertSame(['host_not_allowed' => 1], $this->send([$this->res(['data' => ['url' => 'javascript:alert(1)']])])['reasons'], 'kein https');
        $this->assertSame(['host_not_allowed' => 1], $this->send([$this->res(['data' => ['url' => 'https://user:pw@www.heise.de/x']])])['reasons'], 'Zugangsdaten in der Adresse');
    }

    public function testIdentifiersKeepEveryProvenanceRule(): void
    {
        $this->setup2();
        $this->send([$this->res(), $this->res(['rule' => 'heise-article-2', 'identifiers' => ['cve' => ['CVE-2099-12345']], 'references' => ['https://vendor.example/a']])]);
        $n = fn() => (int) $this->pdo->query("SELECT COUNT(*) FROM catalog_item_identifiers i JOIN catalog_records r ON r.id = i.record_id WHERE r.source_id = 'heise-security' AND i.id_value = 'CVE-2099-12345'")->fetchColumn();
        $this->assertSame(2, $n(), 'zwei Belege für dieselbe Kennung');
        $this->send([$this->res(['identifiers' => [], 'references' => []])]); // Regel 1 liefert nichts mehr
        $this->assertSame(1, $n(), 'Beleg der anderen Regel bleibt bestehen');
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM catalog_item_references x JOIN catalog_records r ON r.id = x.record_id WHERE r.source_id = 'heise-security'")->fetchColumn());
    }

    public function testEnrichmentHashChangesOnlyWithContent(): void
    {
        $this->setup2();
        $this->send([$this->res()]);
        $a = $this->row('heise-security');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $a['enrichment_hash']);
        $this->assertNotNull($a['enriched_at']);
        $this->t = $this->t->modify('+2 hours');
        $this->push = new AgentPush($this->pdo, fn() => $this->t);
        $same = $this->res(['provenance' => [['field' => 'title', 'at' => $this->t->format('c')]]]); // nur Zeitpunkte anders
        $this->send([$same]);
        $b = $this->row('heise-security');
        $this->assertSame($a['enrichment_hash'], $b['enrichment_hash']);
        $this->assertSame($a['enriched_at'], $b['enriched_at'], 'identischer Inhalt: kein neuer Änderungszeitpunkt');
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM catalog_enrichment_history WHERE record_id = (SELECT id FROM catalog_records WHERE source_id = 'heise-security' AND external_id = 'CVE-2099-12345' AND catalog_id = (SELECT id FROM catalogs WHERE catalog_key = 'tst-e2e'))")->fetchColumn());
        $this->send([$this->res(['identifiers' => ['cve' => ['CVE-2099-12345', 'CVE-2099-99999']]])]); // fachliche Änderung
        $c = $this->row('heise-security');
        $this->assertNotSame($a['enrichment_hash'], $c['enrichment_hash']);
        $this->assertSame($this->t->format('Y-m-d H:i:s'), $c['enriched_at']);
        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM catalog_enrichment_history h JOIN catalogs k ON k.id = h.catalog_id WHERE k.catalog_key = 'tst-e2e'")->fetchColumn());
        $this->assertSame($a['content_hash'] !== $c['content_hash'], true);
    }

    public function testWithdrawnResultIsMarkedAndLeavesTheHash(): void
    {
        $this->setup2();
        $this->send([$this->res()]);
        $this->send([$this->res(['withdrawn' => true])]);
        $row = $this->row('heise-security');
        $this->assertSame('withdrawn', $row['validity']);
        $this->assertNull($row['enrichment_hash'], 'zurückgezogene Ergebnisse zählen nicht');
        $this->assertNotNull($row['data'], 'Daten bleiben nachvollziehbar');
    }

    public function testKnowledgeItemAggregatesBatchwiseWithLevels(): void
    {
        $this->setup2();
        $this->send([$this->res(), $this->res(['source' => 'heise-two', 'rule' => 'heise-article-2', 'identifiers' => ['cve' => ['CVE-2099-12345'], 'ghsa' => ['GHSA-aaaa-bbbb-cccc']]])]);
        $ids = array_map('intval', $this->pdo->query("SELECT r.id FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = 'tst-e2e' ORDER BY r.id")->fetchAll(\PDO::FETCH_COLUMN));
        $ki = new \BlogSite\Knowledge\KnowledgeItem($this->pdo);
        $full = $ki->forRecords($ids, 'full');
        $this->assertCount(2, $full);
        foreach ($full as $k) {
            $this->assertSame('complete', $k['enrichmentStatus']);
            $this->assertNotNull($k['enrichmentHash']);
            $this->assertSame('ok', $k['results'][0]['status']);
            $this->assertNotNull($k['results'][0]['lastOkAt']);
            $this->assertIsArray($k['results'][0]['data']);
        }
        $std = $ki->forRecords($ids, 'standard');
        $this->assertArrayNotHasKey('data', $std[$ids[0]]['results'][0], 'Standard liefert keine Rohdaten');
        $this->assertContains('title', $std[$ids[0]]['results'][0]['fields']);
        $sum = $ki->forRecords($ids, 'summary');
        $this->assertSame([], $sum[$ids[0]]['results']);
        $this->assertNotNull($sum[$ids[0]]['enrichmentHash']);
        $this->assertSame([], $ki->forRecords([], 'full'));
    }

    public function testFailedAttemptShowsPartialStatusAndKeepsLastOk(): void
    {
        $this->setup2();
        $this->send([$this->res(), $this->res(['rule' => 'heise-article-2'])]);
        $this->t = $this->t->modify('+1 hour');
        $this->push = new AgentPush($this->pdo, fn() => $this->t);
        $this->send([$this->res(['rule' => 'heise-article-2', 'status' => 'failed', 'code' => 'timeout', 'data' => null, 'identifiers' => [], 'references' => []])]);
        $id = (int) $this->pdo->query("SELECT r.id FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = 'tst-e2e' AND r.source_id = 'heise-security'")->fetchColumn();
        $k = (new \BlogSite\Knowledge\KnowledgeItem($this->pdo))->forRecords([$id], 'full')[$id];
        $this->assertSame('complete', $k['enrichmentStatus'], 'letzter Erfolg bleibt vorhanden');
        $by = array_column($k['results'], null, 'rule');
        $this->assertSame('timeout', $by['heise-article-2']['lastAttempt']['code']);
        $this->assertNotNull($by['heise-article-2']['lastOkAt']);
    }

    public function testSelectReselectsOldRecordWhenOnlyEnrichmentIsNew(): void
    {
        $this->setup2();
        $this->pdo->exec("UPDATE catalog_records r JOIN catalogs c ON c.id = r.catalog_id SET r.published_at = '2020-01-01 00:00:00', r.updated_at = '2020-01-01 00:00:00', r.retrieved_at = '2020-01-01 00:00:00' WHERE c.catalog_key = 'tst-e2e'");
        $kq = new \BlogSite\Knowledge\KnowledgeQuery($this->pdo, fn() => $this->t);
        $since = $this->t->modify('-1 day')->format('Y-m-d H:i:s');
        $this->assertSame([], $kq->select(['tst-e2e'], $since, 10), 'ohne Anreicherung alt');
        $this->send([$this->res()]);
        $this->pdo->exec("UPDATE catalog_records r JOIN catalogs c ON c.id = r.catalog_id SET r.enriched_at = '" . $this->t->format('Y-m-d H:i:s') . "' WHERE c.catalog_key = 'tst-e2e'");
        $items = $kq->select(['tst-e2e'], $since, 10);
        $this->assertNotEmpty($items, 'neue Anreicherung macht den Eintrag erneut auswählbar');
        $this->assertNotNull($items[0]['enrichmentHash']);
        $this->assertSame('complete', $items[0]['knowledge']['enrichmentStatus']);
    }

    public function testMcpKnowledgeToolsExposeEnrichmentWithPaginationFields(): void
    {
        $tools = \BlogSite\Mcp\McpServer::catalog();
        $this->assertArrayHasKey('knowledge_get_item', $tools);
        $this->assertTrue($tools['knowledge_get_item'][3], 'nur lesend');
        $this->assertSame(['summary', 'standard', 'full'], $tools['research_get_knowledge'][1]['properties']['detail']['enum']);
        $rt = new \BlogSite\Mcp\ResearchTools($this->pdo, fn() => $this->t);
        $this->setup2();
        $this->send([$this->res()]);
        $id = (int) $this->pdo->query("SELECT r.id FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = 'tst-e2e' AND r.source_id = 'heise-security'")->fetchColumn();
        $it = $rt->item($id);
        $this->assertSame(2, $it['schemaVersion']);
        $this->assertSame('ok', $it['item']['knowledge']['results'][0]['status']);
        $this->expectException(\InvalidArgumentException::class);
        $rt->item(99999999);
    }

    public function testCoverageCountsMissingAndPerRuleWithoutContent(): void
    {
        $this->setup2();
        $this->send([$this->res()]);
        $this->t = $this->t->modify('+1 hour');
        $this->push = new AgentPush($this->pdo, fn() => $this->t);
        $this->send([$this->res(['source' => 'heise-two', 'status' => 'failed', 'code' => 'timeout', 'data' => null, 'identifiers' => [], 'references' => []])]);
        $cov = (new \BlogSite\Catalog\EnrichmentMonitor($this->pdo, fn() => $this->t))->coverage()[self::CAT];
        $this->assertSame(2, $cov['records']);
        $this->assertSame(1, $cov['missing'], 'ein Datensatz ohne Erfolg = Backfill-Kandidat');
        $r = array_column($cov['rules'], null, 'rule')['heise-article'];
        $this->assertSame([1, 1, 1], [$r['ok'], $r['never'], $r['lastfail']]);
        $this->assertArrayNotHasKey('data', $r);
    }

    public function testBackfillCommandKindIsKnownAndResearchProfileValidatesNewFields(): void
    {
        $this->assertContains('catalog.backfill', AgentPush::KINDS);
        $d = \BlogSite\Connect\ResearchProfile::defaults();
        $this->assertSame([0, ''], [$d['enrichWaitSeconds'] ?? 0, $d['rankProfile'] ?? '']);
        $ok = \BlogSite\Connect\ResearchProfile::validate(array_merge($d, ['enrichWaitSeconds' => 30, 'rankProfile' => 'security']));
        $this->assertSame([30, 'security'], [$ok['enrichWaitSeconds'], $ok['rankProfile']]);
        foreach ([['enrichWaitSeconds' => 500], ['enrichWaitSeconds' => 'x'], ['rankProfile' => 'ki']] as $bad) {
            try {
                \BlogSite\Connect\ResearchProfile::validate(array_merge($d, $bad));
                $this->fail('muss abgelehnt werden');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStandardLevelCarriesCoreValuesOfLookupResultsForMcpAndLlm(): void
    {
        $this->setup2();
        $this->send([$this->res(['data' => [
            ['url' => self::URL, 'key' => 'CVE-2099-12345', 'source' => 'tst-e2e/nvd-detail', 'status' => 'ok', 'attributes' => ['cvss' => '6.5', 'cwe' => 'CWE-639'], 'references' => [self::URL, self::URL . '?b=1']],
            ['url' => self::URL, 'key' => 'CVE-2099-12345', 'source' => 'tst-e2e/epss-lookup', 'status' => 'ok', 'publishedAt' => '2026-12-30', 'attributes' => ['epss' => '0.00566']],
        ]])]);
        $id = (int) $this->pdo->query("SELECT r.id FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = 'tst-e2e' AND r.source_id = 'heise-security'")->fetchColumn();
        $k = (new \BlogSite\Knowledge\KnowledgeItem($this->pdo))->forRecords([$id], 'standard')[$id];
        $v = $k['results'][0]['values'];
        $this->assertSame(['nvd-detail', 'ok', '6.5', 2], [$v[0]['source'], $v[0]['status'], $v[0]['attributes']['cvss'], $v[0]['references']]);
        $this->assertSame('0.00566', $v[1]['attributes']['epss']);
        $this->assertSame('2026-12-30', $v[1]['publishedAt'], 'Stand/Datum des Werts (F-05)');
        $this->assertArrayNotHasKey('publishedAt', $v[0]);
        $this->assertArrayNotHasKey('data', $k['results'][0], 'Rohdaten nur auf Stufe full');
    }

    public function testLookupStyleResultStoresStructuredIdentifiersAndReferencesWithRuleProvenance(): void
    {
        $this->setup2();
        $this->send([$this->res(['identifiers' => ['cve' => ['CVE-2099-12345'], 'cwe' => ['CWE-639']], 'references' => ['https://vendor.example/advisory/1', 'http://insecure.example/x', 'https://vendor.example/advisory/1']])]);
        $id = (int) $this->pdo->query("SELECT r.id FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = 'tst-e2e' AND r.source_id = 'heise-security'")->fetchColumn();
        $k = (new \BlogSite\Knowledge\KnowledgeItem($this->pdo))->forRecords([$id], 'standard')[$id];
        $ids = array_map(fn($x) => $x['type'] . ':' . $x['value'] . '@' . implode('+', $x['rules']), $k['identifiers']);
        $this->assertSame(['cve:CVE-2099-12345@heise-article', 'cwe:CWE-639@heise-article'], $ids);
        $urls = array_column($k['references'], 'url');
        $this->assertContains('https://vendor.example/advisory/1', $urls);
        $this->assertNotContains('http://insecure.example/x', $urls, 'nur https');
        $this->assertCount(1, array_keys($urls, 'https://vendor.example/advisory/1', true), 'keine Duplikate');
    }

    /** F-18: Kürzung der Kennungsliste (Gesamtzahl/übernommen) bleibt im Ergebnis und erreicht die Standardstufe (MCP/LLM). */
    public function testTruncatedIdentifierListIsMarkedIncompleteUpToMcpAndLlmLevel(): void
    {
        $this->setup2();
        $this->send([$this->res(['data' => ['url' => self::URL, 'title' => 'USN', 'identifiersIncomplete' => 'cve 50 von 83', 'identifiersTotal' => ['cve' => 83]]])]);
        $id = (int) $this->pdo->query("SELECT r.id FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = 'tst-e2e' AND r.source_id = 'heise-security'")->fetchColumn();
        $ki = new \BlogSite\Knowledge\KnowledgeItem($this->pdo);
        $this->assertSame('cve 50 von 83', $ki->forRecords([$id], 'standard')[$id]['results'][0]['values'][0]['identifiersIncomplete']);
        $full = $ki->forRecords([$id], 'full')[$id]['results'][0]['data'];
        $this->assertSame(83, $full['identifiersTotal']['cve']);
    }

    /** F-22: ADV ist ein Kennungstyp der Anreicherung (Speicherung, Herkunft, Wissensstufe); ungültige Formen werden verworfen. */
    public function testAdvIdentifierIsStoredWithRuleProvenanceAndInvalidFormsAreDropped(): void
    {
        $this->setup2();
        $this->send([$this->res(['identifiers' => ['adv' => ['ADV260003', 'ADV12', 'adv260004', 'ADV2600031']], 'references' => []])]);
        $id = (int) $this->pdo->query("SELECT r.id FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = 'tst-e2e' AND r.source_id = 'heise-security'")->fetchColumn();
        $k = (new \BlogSite\Knowledge\KnowledgeItem($this->pdo))->forRecords([$id], 'standard')[$id];
        $ids = array_map(fn($x) => $x['type'] . ':' . $x['value'] . '@' . implode('+', $x['rules']), $k['identifiers']);
        $this->assertSame(['adv:ADV260003@heise-article'], $ids, 'nur das gültige Muster ADV + 6 Ziffern');
    }

    /** F-21: Ergebnis einer paginierten json_api-Regel – Persistenz, MCP-Stufen und Vollständigkeitsangabe bis zum LLM-Kontext. */
    public function testPaginatedJsonApiResultIsStoredAndMarkedCompleteOrIncomplete(): void
    {
        $this->setup2([['id' => 'api-refs', 'name' => 'API', 'type' => 'json_api', 'enabled' => true, 'url' => 'https://api.example.org/v1/{key}', 'input' => ['field' => 'identifiers.cve'], 'http' => ['allowedHosts' => ['api.example.org'], 'allowedContentTypes' => ['application/json']],
            'rules' => ['items' => 'data', 'map' => ['external_id' => 'id', 'title' => 'title']], 'pagination' => ['mode' => 'page', 'maxPages' => 4, 'maxResults' => 50]]]);
        $items = array_map(fn($i) => ['id' => 'i' . $i, 'title' => 'Eintrag ' . $i, 'summary' => 'Info ' . $i], range(1, 40));
        $this->send([$this->res(['rule' => 'api-refs', 'data' => [['key' => 'CVE-2099-12345', 'items' => $items, 'pages' => 4, 'total' => 40, 'complete' => 'unvollständig (maxPages)', 'stoppedBy' => 'maxPages']]])]);
        $id = (int) $this->pdo->query("SELECT r.id FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = 'tst-e2e' AND r.source_id = 'heise-security'")->fetchColumn();
        $ki = new \BlogSite\Knowledge\KnowledgeItem($this->pdo);
        $full = $ki->forRecords([$id], 'full')[$id]['results'][0]['data'];
        $this->assertCount(40, $full[0]['items'], 'alle Seiten sind gespeichert (MCP full)');
        $this->assertSame('unvollständig (maxPages)', $full[0]['complete']);
        $std = $ki->forRecords([$id], 'standard')[$id]['results'][0]['values'];
        $this->assertSame([40, 4, 40, 'unvollständig (maxPages)', 'maxPages'], [$std[0]['items'], (int) $std[0]['pages'], (int) $std[0]['total'], $std[0]['complete'], $std[0]['stoppedBy']], 'Anzahl, Seiten und Vollständigkeit erreichen MCP und LLM');
        $this->assertStringContainsString('Eintrag 1', $std[0]['titles']);
        $this->assertArrayNotHasKey('data', $ki->forRecords([$id], 'standard')[$id]['results'][0], 'Standardstufe ohne Rohdaten');
    }
}
