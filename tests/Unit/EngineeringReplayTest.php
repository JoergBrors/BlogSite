<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{EngineeringJobs, EngineeringReplay, EngineeringStore};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ADR-CATALOG-030, AP12: isolierter Replay durch echten Server-Code (Ingest, Anreicherung, Knowledge, MCP) mit Rollback. Nur synthetische Daten. */
final class EngineeringReplayTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT lease_until FROM eng_runs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 065.');
        }
        $this->t = new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC'));
    }

    /** @return array<string,mixed> */
    private function def(bool $v2, string $vis = 'public'): array
    {
        $d = ['schemaVersion' => $v2 ? 2 : 1, 'id' => 'tst-eng-replay', 'name' => 'Replay', 'visibility' => $vis, 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'enabled' => false, 'trust' => 'official']]];
        if ($v2) {
            $d['enrichment'] = ['enabled' => true, 'execution' => ['mode' => 'deterministic', 'maxRequestsPerRun' => 60, 'maxDepth' => 2, 'maxConcurrency' => 2, 'maxRunSeconds' => 120], 'cache' => ['enabled' => true, 'scope' => 'public-global', 'negativeCacheHours' => 6, 'respectHttpCacheHeaders' => true],
                'rules' => [['id' => 'art', 'name' => 'Artikel', 'type' => 'article_url', 'enabled' => true, 'sourceIds' => [], 'dependsOn' => [], 'input' => ['field' => 'canonical_url'],
                    'http' => ['method' => 'GET', 'allowedHosts' => ['example.org'], 'allowedContentTypes' => ['text/html'], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2], 'limits' => ['maxPerRun' => 30, 'cacheDays' => 7, 'minIntervalMs' => 0],
                    'extract' => ['title' => true, 'articleBody' => true, 'references' => true, 'identifiers' => ['cve']], 'output' => ['target' => 'enrichment.article', 'includeProvenance' => true, 'persistRawBody' => false]]]];
        }
        return $d;
    }

    /** @return list<array<string,mixed>> */
    private function records(): array
    {
        return [['_src' => 's1', 'external_id' => 'r1', 'title' => 'Release 1 CVE-2099-1001', 'summary' => 'Fix', 'canonical_url' => 'https://example.org/r1', 'published_at' => '2026-12-29T10:00:00Z', 'trust_level' => 'official'],
            ['_src' => 's1', 'external_id' => 'r2', 'title' => 'Release 2', 'summary' => 'Other', 'canonical_url' => 'https://example.org/r2', 'published_at' => '2026-12-28T10:00:00Z', 'trust_level' => 'official']];
    }

    private function cnt(string $sql): int
    {
        return (int) $this->pdo->query($sql)->fetchColumn();
    }

    public function testFullChainRunsThroughRealServerCodeAndLeavesNothingBehind(): void
    {
        $before = [$this->cnt('SELECT COUNT(*) FROM catalogs'), $this->cnt('SELECT COUNT(*) FROM catalog_records'), $this->cnt('SELECT COUNT(*) FROM catalog_versions')];
        $enrich = [['source' => 's1', 'external_id' => 'r1', 'rule' => 'art', 'status' => 'ok', 'code' => 'ok', 'schema' => 2, 'key' => str_repeat('a', 32), 'data' => ['url' => 'https://example.org/r1', 'title' => 'Release 1'],
            'identifiers' => ['cve' => ['CVE-2099-1001']], 'references' => [], 'provenance' => [['url' => 'https://example.org/r1', 'at' => '2026-12-31T10:00:00Z']]]];
        $r = (new EngineeringReplay($this->pdo, fn() => $this->t))->run($this->def(true), $this->records(), $enrich);
        self::assertSame('ok', $r['status'], json_encode($r));
        self::assertTrue($r['isolated']);
        self::assertFalse($r['committed']);
        self::assertSame(2, $r['stages']['persistence']['records']['new'], json_encode($r['stages']));
        self::assertSame('ok', $r['stages']['persistence']['status'], json_encode($r['stages']['persistence']));
        self::assertSame(2, $r['stages']['knowledge']['items']);
        self::assertSame('ok', $r['stages']['mcp']['status'], json_encode($r['stages']['mcp']));
        self::assertSame('knowledge_get_item', $r['stages']['mcp']['tool']);
        self::assertCount(2, $r['items']);
        self::assertSame(0, $r['leftover'], 'Wegwerf-Catalog nach Rollback entfernt');
        self::assertSame($before, [$this->cnt('SELECT COUNT(*) FROM catalogs'), $this->cnt('SELECT COUNT(*) FROM catalog_records'), $this->cnt('SELECT COUNT(*) FROM catalog_versions')], 'keine produktiven Schreibzugriffe');
    }

    public function testFull200RecordAnd400EnrichmentReplayNeverSilentlyTruncates(): void
    {
        $def = $this->def(true);
        $second = $def['enrichment']['rules'][0];
        $second['id'] = 'art2';
        $second['output']['target'] = 'enrichment.article_second';
        $def['enrichment']['rules'][] = $second;
        $records = $enrich = [];
        for ($i = 1; $i <= 200; $i++) {
            $id = 'r' . $i;
            $url = 'https://example.org/' . $id;
            $cve = 'CVE-2099-' . (1000 + $i);
            $records[] = ['_src' => 's1', 'external_id' => $id, 'title' => 'Release ' . $cve, 'summary' => 'Fix', 'canonical_url' => $url, 'published_at' => '2026-12-01T10:00:00Z', 'trust_level' => 'official'];
            foreach (['art', 'art2'] as $rule) {
                $enrich[] = ['source' => 's1', 'external_id' => $id, 'rule' => $rule, 'status' => 'ok', 'code' => 'ok', 'schema' => 2, 'key' => hash('sha256', $id . $rule), 'data' => ['url' => $url, 'title' => $id], 'identifiers' => ['cve' => [$cve]], 'references' => [], 'provenance' => [['url' => $url, 'at' => '2026-12-31T10:00:00Z']]];
            }
        }
        $r = (new EngineeringReplay($this->pdo, fn() => $this->t))->run($def, $records, $enrich);
        self::assertSame('ok', $r['status'], json_encode($r['stages']));
        self::assertSame(200, $r['stages']['persistence']['records']['new']);
        self::assertSame(400, $r['stages']['persistence']['enrichment']['stored']);
        self::assertSame(0, $r['stages']['persistence']['enrichment']['rejected']);
        self::assertSame('ok', $r['stages']['persistence']['status']);
        self::assertSame(200, $r['stages']['knowledge']['items']);
        self::assertCount(200, $r['items']);
        self::assertSame(0, $r['leftover']);
        $over = (new EngineeringReplay($this->pdo, fn() => $this->t))->run($def, array_merge($records, [$records[0]]), []);
        self::assertSame(['error', 'replay_limit_exceeded'], [$over['status'], $over['code']]);
    }

    public function testDeepLinkDocumentsAreStoredIndexedAndReadableViaMcpThenRolledBack(): void
    {
        $def = $this->def(true);
        $def['linkPolicy'] = ['enabled' => true, 'hosts' => ['docs.example.org'], 'paths' => ['/docs'], 'types' => ['html'], 'maxLinks' => 2, 'maxBytes' => 500000];
        $docs = [
            ['url' => 'https://docs.example.org/docs/notes-1', 'title' => 'Backupdienst Release Notes', 'type' => 'html', 'hash' => str_repeat('a', 64), 'source' => 's1', 'sections' => [['h' => 'Backupdienst Änderungen', 't' => 'Der Backupdienst verbessert die Wiederherstellung deutlich und behebt mehrere Fehler.'], ['h' => 'Bekannte Probleme', 't' => 'Keine bekannten Einschränkungen.']], 'facts' => []],
            ['url' => 'https://docs.example.org/blog/off', 'title' => 'Außerhalb', 'type' => 'html', 'hash' => str_repeat('b', 64), 'source' => 's1', 'sections' => [['h' => 'x', 't' => 'Text außerhalb des Pfadpräfixes.']]],
            ['url' => 'https://evil.example.net/docs/x', 'title' => 'Fremd', 'type' => 'html', 'hash' => str_repeat('c', 64), 'source' => 's1', 'sections' => [['h' => 'x', 't' => 'Fremder Host.']]],
        ];
        $beforeDocs = $this->cnt('SELECT COUNT(*) FROM technical_documents');
        $r = (new EngineeringReplay($this->pdo, fn() => $this->t))->run($def, $this->records(), [], $docs, [['url' => 'https://docs.example.org/docs/missing', 'status' => 'http_404', 'source' => 's1']]);
        $d = $r['stages']['documents'];
        self::assertSame(1, $d['stored'], json_encode($d));
        self::assertSame(['path_not_allowed' => 1, 'host_not_allowed' => 1], $d['rejected'], 'dieselbe Richtlinienprüfung wie bei der produktiven Annahme');
        self::assertSame(1, $d['gaps'], 'fehlgeschlagener Abruf wird als Wissenslücke abgelegt');
        self::assertSame('knowledge_get_document', $d['mcp']['tool']);
        self::assertSame(1, $d['mcp']['ok'], json_encode($d['mcp']));
        self::assertSame(2, $d['sections'], 'Abschnitte (Indexzeilen) gespeichert');
        self::assertSame('not_verifiable_in_rollback', $d['mcp']['search'], 'Volltextsuche im Rollback nicht belegbar: ehrlich ausgewiesen, nicht als PASS');
        self::assertSame('failed', $d['status'], 'abgelehnte Dokumente machen die Stufe nicht grün');
        self::assertSame(0, $r['leftover']);
        self::assertSame($beforeDocs, $this->cnt('SELECT COUNT(*) FROM technical_documents'), 'Rollback: keine Dokumente bleiben zurück');
    }

    /** ADR-CATALOG-031 (M7): Fakten laufen durch den echten FactStore, Schema/Schlüssel werden serverseitig geprüft, Rücklesen belegt, Rollback hinterlässt nichts. */
    public function testFactsStageStoresValidatesAndRollsBack(): void
    {
        $def = $this->def(true);
        $def['linkPolicy'] = ['enabled' => true, 'hosts' => ['docs.example.org'], 'paths' => ['/docs'], 'types' => ['html'], 'maxLinks' => 2, 'maxBytes' => 500000];
        $def['factSchemas'] = [['type' => 'row', 'schemaVersion' => 1, 'naturalKey' => ['n'], 'fields' => [['name' => 'n', 'type' => 'integer', 'required' => true], ['name' => 'v', 'type' => 'string']]]];
        $f = static fn(array $n, string $u = 'https://docs.example.org/docs/t') => ['source' => 's1', 'url' => $u, 'type' => 'row', 'schemaVersion' => 1, 'normalized' => $n, 'provenance' => ['row' => 1]];
        $before = $this->cnt('SELECT COUNT(*) FROM catalog_facts');
        $r = (new EngineeringReplay($this->pdo, fn() => $this->t))->run($def, $this->records(), [], [], [], [$f(['n' => 1, 'v' => 'a']), $f(['n' => 2, 'v' => 'b']), $f(['n' => 'x']), $f(['n' => 3], 'https://evil.example.net/docs/t')]);
        $s = $r['stages']['facts'];
        self::assertSame(2, $s['inserted'], json_encode($s));
        self::assertSame(2, $s['stored'], 'Rücklesen aus der Datenbank');
        self::assertSame(['type:n' => 1, 'host_not_allowed' => 1], $s['rejected']);
        self::assertSame(['ok', 'catalog_get_facts', 2], [$s['mcp']['status'], $s['mcp']['tool'], $s['mcp']['total']], 'Abruf über das öffentliche MCP-Werkzeug: ' . json_encode($s['mcp']));
        self::assertSame('failed', $s['status'], 'abgelehnte Fakten machen die Stufe nicht grün');
        self::assertSame(0, $r['leftover']);
        self::assertSame($before, $this->cnt('SELECT COUNT(*) FROM catalog_facts'), 'Rollback: keine Fakten bleiben zurück');
        $none = (new EngineeringReplay($this->pdo, fn() => $this->t))->run($this->def(true), $this->records(), [], [], [], [$f(['n' => 1])]);
        self::assertSame('skipped', $none['stages']['facts']['status'], 'ohne Faktenschemas nicht anwendbar');
    }

    public function testDocumentsStageIsSkippedWithoutLinkPolicy(): void
    {
        $r = (new EngineeringReplay($this->pdo, fn() => $this->t))->run($this->def(true), $this->records(), [], [['url' => 'https://docs.example.org/docs/a', 'sections' => [['h' => 'a', 't' => 'b']]]]);
        self::assertSame('skipped', $r['stages']['documents']['status']);
    }

    public function testEnrichmentOfUnknownRecordIsRejectedAndReportedAsFailedPersistence(): void
    {
        $bad = [['source' => 's1', 'external_id' => 'gibt-es-nicht', 'rule' => 'art', 'status' => 'ok', 'code' => 'ok', 'schema' => 2, 'key' => str_repeat('b', 32), 'data' => ['url' => 'https://example.org/x'], 'identifiers' => [], 'references' => [], 'provenance' => []]];
        $r = (new EngineeringReplay($this->pdo, fn() => $this->t))->run($this->def(true), $this->records(), $bad);
        self::assertSame('failed', $r['stages']['persistence']['status']);
        self::assertGreaterThan(0, $r['stages']['persistence']['enrichment']['rejected']);
        self::assertSame(0, $r['leftover']);
    }

    public function testPrivateCatalogIsNeverReplayedCentrally(): void
    {
        $n = $this->cnt('SELECT COUNT(*) FROM catalog_records');
        $r = (new EngineeringReplay($this->pdo, fn() => $this->t))->run($this->def(false, 'private'), $this->records(), []);
        self::assertSame(['blocked', 'private_not_replayed'], [$r['status'], $r['code']]);
        self::assertSame($n, $this->cnt('SELECT COUNT(*) FROM catalog_records'));
    }

    public function testReplayWorksInsideAnOuterTransactionViaSavepoint(): void
    {
        $this->pdo->beginTransaction();
        try {
            $r = (new EngineeringReplay($this->pdo, fn() => $this->t))->run($this->def(false), $this->records(), []);
            self::assertSame('ok', $r['status']);
            self::assertTrue($this->pdo->inTransaction(), 'äußere Transaktion bleibt bestehen');
            self::assertSame(0, $r['leftover']);
        } finally {
            $this->pdo->rollBack();
        }
    }

    public function testProtocolReplayNeedsLeaseAndUsesTheStoredDraft(): void
    {
        $this->pdo->exec("DELETE FROM eng_runs WHERE owner = 'tst-eng-replay'");
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['test-engreplay-' . bin2hex(random_bytes(2))]);
        $conn = (int) $this->pdo->lastInsertId();
        $now = fn() => $this->t;
        try {
            $run = (new EngineeringStore($this->pdo, $now))->startRun('tst-eng-replay', 'Replay-Ziel', [], 'k-' . bin2hex(random_bytes(3)));
            $j = new EngineeringJobs($this->pdo, $now);
            $j->dispatch($run['id'], 'tst-eng-replay', $conn, ['catalogId' => 'tst-eng-replay']);
            $c = $j->claim($conn, $run['id'], 'x');
            $d = $j->draft($conn, $run['id'], $c['token'], 'tst-eng-replay', $this->def(false));
            $r = $j->replay($conn, $run['id'], $c['token'], $d['version'], $this->records(), []);
            self::assertSame('ok', $r['status']);
            self::assertSame(0, $r['leftover']);
            try {
                $j->replay($conn, $run['id'], 'ffffffffffffffff', $d['version'], $this->records(), []);
                self::fail('ohne Lease kein Replay');
            } catch (\InvalidArgumentException) {
            }
        } finally {
            foreach ($this->pdo->query("SELECT id FROM eng_runs WHERE owner = 'tst-eng-replay'")->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $this->pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
            }
            $this->pdo->exec("DELETE FROM eng_runs WHERE owner = 'tst-eng-replay'");
            $this->pdo->exec("DELETE FROM connect_commands WHERE created_by = 'tst-eng-replay'");
            $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-engreplay-%'");
        }
    }
}
