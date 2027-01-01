<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, FactSchemas};
use BlogSite\Knowledge\FactStore;
use BlogSite\Mcp\{KnowledgeReadTools, McpServer};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Öffentliche, lesende Wissenswerkzeuge (ADR-CATALOG-031, M10). Synthetische Catalogs `tst-*`. */
final class KnowledgeReadToolsTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private KnowledgeReadTools $tools;
    private int $pub = 0;
    private int $priv = 0;

    private const SCHEMA = ['type' => 'standing', 'schemaVersion' => 1, 'dataClass' => 'fact', 'naturalKey' => ['season', 'rank'],
        'fields' => [['name' => 'season', 'type' => 'integer', 'required' => true], ['name' => 'rank', 'type' => 'integer', 'required' => true], ['name' => 'rider', 'type' => 'string', 'required' => true]],
        'extract' => ['kind' => 'html.table', 'columns' => [['name' => 'rank', 'from' => ['Platz']]], 'constants' => ['season' => 2026]]];

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM catalog_facts LIMIT 1');
            $this->pdo->query('SELECT 1 FROM technical_document_tables LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 078/079.');
        }
        $this->t = new \DateTimeImmutable('2027-01-01 10:00:00', new \DateTimeZone('UTC'));
        $this->tools = new KnowledgeReadTools($this->pdo, fn() => $this->t);
        $this->clean();
        $this->pub = $this->mk('tst-read-pub', 'public');
        $this->priv = $this->mk('tst-read-priv', 'private');
        $fs = new FactStore($this->pdo, fn() => $this->t);
        $def = ['factSchemas' => FactSchemas::validate([self::SCHEMA])];
        foreach ([$this->pub, $this->priv] as $cid) {
            $rows = [];
            foreach ([1, 2, 3] as $r) {
                $rows[] = ['type' => 'standing', 'schemaVersion' => 1, 'normalized' => ['season' => 2026, 'rank' => $r, 'rider' => 'Fahrer &amp; Co ' . $r], 'provenance' => ['url' => 'https://www.gmm.example/m']];
            }
            $fs->ingest($cid, $def, $rows, ['source' => 'gmm']);
            $this->pdo->prepare("INSERT INTO technical_documents (catalog_id, source_id, url, url_hash, title, content_type, content_hash, fetched_at, status, data_class) VALUES (?, 'gmm', ?, ?, 'Ergebnisse &amp; Wertung', 'html', ?, ?, 'ok', 'event')")
                ->execute([$cid, 'https://www.gmm.example/d' . $cid, hash('sha256', 'u' . $cid), hash('sha256', 'c'), '2027-01-01 09:00:00']);
            $d = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare("INSERT INTO technical_document_sections (doc_id, position, heading, body) VALUES (?, 0, 'Lauf eins', 'Superpole Ergebnisse Wertung Lauf eins')")->execute([$d]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-read-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-read-%'");
    }

    private function mk(string $key, string $vis): int
    {
        $repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
        $d['id'] = $key;
        $d['visibility'] = $vis;
        $d['sources'] = [$d['sources'][0]];
        $d['factSchemas'] = [self::SCHEMA];
        $repo->save($d, 'oid');
        $repo->setEnabled($key, true);
        return (int) $this->pdo->query("SELECT id FROM catalogs WHERE catalog_key = '$key'")->fetchColumn();
    }

    public function testFactsPagedWithBudgetFieldsAndDecodedEntities(): void
    {
        $r = $this->tools->run('catalog_get_facts', ['catalog' => 'tst-read-pub', 'limit' => 2]);
        $this->assertSame([3, 2, true, 2], [$r['total'], $r['returned'], $r['truncated'], $r['nextOffset']]);
        $this->assertSame('Fahrer & Co 1', $r['items'][0]['values']['rider']);
        $p2 = $this->tools->run('catalog_get_facts', ['catalog' => 'tst-read-pub', 'limit' => 2, 'offset' => 2, 'fields' => 'rank']);
        $this->assertSame([false, null], [$p2['truncated'], $p2['nextOffset']]);
        $this->assertSame(['rank' => 3], $p2['items'][0]['values']);
        $this->assertSame(['https://www.gmm.example/m'], $r['items'][0]['provenance']['sources']);
        $tiny = $this->tools->run('catalog_get_facts', ['catalog' => 'tst-read-pub', 'limit' => 50, 'maxChars' => 500]);
        $this->assertTrue($tiny['truncated']);
        $this->assertLessThan(3, $tiny['returned']);
        $this->assertNotNull($tiny['nextOffset']);
    }

    public function testOnlyPublicEnabledCatalogsAreReadable(): void
    {
        foreach (['catalog_get_facts', 'catalog_list_documents', 'catalog_get_statistics', 'catalog_get_enrichments', 'catalog_search_facts'] as $tool) {
            try {
                $this->tools->run($tool, ['catalog' => 'tst-read-priv', 'query' => 'Fahrer']);
                $this->fail($tool . ' muss private Catalogs ablehnen');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $id = (int) $this->pdo->query("SELECT id FROM technical_documents WHERE catalog_id = {$this->priv}")->fetchColumn();
        $this->expectException(\InvalidArgumentException::class);
        $this->tools->run('catalog_get_document', ['documentId' => $id]);
    }

    public function testSearchListDocumentsStatisticsAndDelta(): void
    {
        $s = $this->tools->run('catalog_search_facts', ['catalog' => 'tst-read-pub', 'query' => 'Co 2']);
        $this->assertSame(1, $s['total']);
        $l = $this->tools->run('catalog_list_documents', ['catalog' => 'tst-read-pub', 'dataClass' => 'event']);
        $this->assertSame(1, $l['total']);
        $this->assertSame('Ergebnisse & Wertung', $l['items'][0]['title']);
        $this->assertSame(1, $l['items'][0]['sections']);
        $doc = $this->tools->run('catalog_get_document', ['documentId' => $l['items'][0]['documentId']]);
        $this->assertSame('Lauf eins', $doc['result']['sections'][0]['heading']);
        $hit = $this->tools->run('catalog_search_documents', ['catalog' => 'tst-read-pub', 'query' => 'Superpole']);
        $this->assertSame('Lauf eins', $hit['result']['items'][0]['heading'] ?? null);
        $st = $this->tools->run('catalog_get_statistics', ['catalog' => 'tst-read-pub'])['statistics'];
        $this->assertSame([3, 1, 0], [$st['factsCurrent'], $st['documents'], $st['factConflicts']]);
        $this->assertSame(['standing' => 3], $st['factsByType']);
        $dl = $this->tools->run('catalog_get_delta', ['catalog' => 'tst-read-pub', 'since' => '2026-12-31T00:00:00Z']);
        $this->assertSame([3, 'new'], [$dl['total'], $dl['items'][0]['change']]);
        $this->assertSame(0, $this->tools->run('catalog_get_delta', ['catalog' => 'tst-read-pub', 'since' => '2027-02-01T00:00:00Z'])['total']);
        $this->expectException(\InvalidArgumentException::class);
        $this->tools->run('catalog_get_delta', ['catalog' => 'tst-read-pub', 'since' => 'kaputt']);
    }

    public function testToolsAreRegisteredReadOnlyWithArticlesReadScope(): void
    {
        $tools = (new \ReflectionClassConstant(McpServer::class, 'TOOLS'))->getValue();
        foreach (KnowledgeReadTools::NAMES as $n) {
            $this->assertArrayHasKey($n, $tools, $n);
            $this->assertSame('articles:read', $tools[$n][2], $n);
        }
    }

    public function testEnrichmentsProveRuleHashAndEvaluatedConfigHashAndNeverGuessCurrentForLegacyRows(): void
    {
        $this->pdo->prepare("INSERT INTO catalog_records (catalog_id, source_id, external_id, catalog_version, title, retrieved_at, first_seen_at, content_hash) VALUES (?, 's', 'r1', 1, 'R', NOW(), NOW(), ?)")->execute([$this->pub, str_repeat('a', 64)]);
        $rid = (int) $this->pdo->lastInsertId();
        $ins = $this->pdo->prepare("INSERT INTO catalog_enrichment_results (catalog_id, record_id, rule_id, rule_type, status, code, config_hash, content_hash, data, provenance, fetched_at, rule_hash, link_policy_hash, fact_schema_hash, adapter_version, evaluated_config_hash, evaluated_at, lifecycle_state)
            VALUES (?, ?, ?, 'article_url', 'ok', 'ok', 'cfg1', ?, '{\"a\":1}', '{}', NOW(), ?, ?, ?, ?, ?, ?, ?)");
        $ins->execute([$this->pub, $rid, 'neu', str_repeat('b', 64), 'abcdef0123456789', 'off', 'none', '1', '0123456789abcdef', '2027-01-01 09:00:00', 'complete']);
        $ins->execute([$this->pub, $rid, 'alt', str_repeat('c', 64), null, null, null, null, null, null, null]);
        $r = $this->tools->run('catalog_get_enrichments', ['catalog' => 'tst-read-pub', 'recordId' => $rid]);
        $by = array_column($r['items'], 'lifecycle', 'ruleId');
        $this->assertSame(['abcdef0123456789', '0123456789abcdef', '1', 'complete', true], [$by['neu']['ruleHash'], $by['neu']['evaluatedConfigHash'], $by['neu']['adapterVersion'], $by['neu']['state'], $by['neu']['proven']]);
        $this->assertSame([null, false], [$by['alt']['evaluatedConfigHash'], $by['alt']['proven']], 'Altzeile: unbekannt, nicht als aktuell geraten');
        $st = $this->tools->run('catalog_get_statistics', ['catalog' => 'tst-read-pub'])['statistics'];
        $this->assertSame([1, 1], [$st['enrichmentsWithEvaluatedHash'], $st['enrichmentsWithoutEvaluatedHash']]);
    }
}
