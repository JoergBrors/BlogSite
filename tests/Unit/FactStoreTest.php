<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, CatalogSchema, FactSchemas};
use BlogSite\Connect\AgentPush;
use BlogSite\Knowledge\{FactStore, KnowledgeQuery};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Faktenspeicher und Dokumenterweiterung (ADR-CATALOG-031, M7/M8). Synthetische Catalogs `tst-*`, keine echten Quellen. */
final class FactStoreTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private CatalogRepository $repo;
    private AgentPush $push;
    private int $cid = 0;

    private const SCHEMA = ['type' => 'standing', 'schemaVersion' => 1, 'dataClass' => 'fact', 'naturalKey' => ['season', 'rank'],
        'fields' => [['name' => 'season', 'type' => 'integer', 'required' => true], ['name' => 'rank', 'type' => 'integer', 'required' => true], ['name' => 'rider', 'type' => 'string', 'required' => true], ['name' => 'points', 'type' => 'decimal'], ['name' => 'cls', 'type' => 'enum', 'values' => ['600', 'rookie']], ['name' => 'valid_until', 'type' => 'date']],
        'validity' => ['untilField' => 'valid_until'],
        'extract' => ['kind' => 'html.table', 'urlMatch' => '/meisterschaft', 'select' => ['id' => 'championship'], 'columns' => [['name' => 'rank', 'from' => ['Platz']], ['name' => 'rider', 'from' => ['Fahrer']]], 'constants' => ['season' => 2026]]];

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
        $this->repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $this->push = new AgentPush($this->pdo, fn() => $this->t);
        $this->clean();
        $this->cid = $this->mk('tst-facts', 'public');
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

    private function mk(string $key, string $vis, bool $schemas = true): int
    {
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
        $d['id'] = $key;
        $d['visibility'] = $vis;
        $d['sources'] = [$d['sources'][0]];
        $d['sources'][0]['enabled'] = true;
        $d['linkPolicy'] = ['enabled' => true, 'hosts' => ['www.gmm.example'], 'paths' => ['/'], 'types' => ['html', 'pdf']];
        if ($schemas) {
            $d['factSchemas'] = [self::SCHEMA];
        }
        $this->repo->save($d, 'oid');
        $this->repo->setEnabled($key, true);
        return (int) $this->pdo->query("SELECT id FROM catalogs WHERE catalog_key = '$key'")->fetchColumn();
    }

    /** @return array<string,mixed> */
    private function def(): array
    {
        return ['factSchemas' => FactSchemas::validate([self::SCHEMA])];
    }

    /** @param array<string,mixed> $n @return array<string,mixed> */
    private function fact(array $n): array
    {
        return ['type' => 'standing', 'schemaVersion' => 1, 'normalized' => $n, 'provenance' => ['row' => 1]];
    }

    public function testSchemaValidationIsStrictAndStoredWithTheCatalog(): void
    {
        $stored = $this->repo->get('tst-facts')['definition']['factSchemas'][0];
        $this->assertSame(['season', 'rank'], $stored['naturalKey']);
        $this->assertSame('/meisterschaft', $stored['extract']['urlMatch']);
        foreach ([
            [array_merge(self::SCHEMA, ['naturalKey' => ['nope']])],
            [array_merge(self::SCHEMA, ['naturalKey' => ['rider', 'points']])], // Schlüsselfeld nicht Pflicht
            [array_merge(self::SCHEMA, ['dataClass' => 'misc'])],
            [array_merge(self::SCHEMA, ['extract' => ['kind' => 'shell', 'columns' => [['name' => 'rank']]]])],
            [array_merge(self::SCHEMA, ['extract' => ['kind' => 'html.table', 'urlMatch' => '(', 'columns' => [['name' => 'rank']]]])],
            [array_merge(self::SCHEMA, ['extract' => ['kind' => 'html.table', 'columns' => [['name' => 'unbekannt']]]])],
            [array_merge(self::SCHEMA, ['validity' => ['untilField' => 'rider']])],
            [self::SCHEMA, self::SCHEMA], // doppelter Typ
        ] as $bad) {
            try {
                FactSchemas::validate($bad);
                $this->fail('muss abgelehnt werden: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testInsertUnchangedUpdateWithRevisionAndRejections(): void
    {
        $fs = new FactStore($this->pdo, fn() => $this->t);
        $a = $this->fact(['season' => 2026, 'rank' => 1, 'rider' => 'Alex Adler', 'points' => 250.5, 'cls' => '600', 'valid_until' => '2026-12-31', 'evil' => 'verworfen']);
        $r = $fs->ingest($this->cid, $this->def(), [$a, $this->fact(['season' => 2026, 'rank' => 'x', 'rider' => 'Defekt']), $this->fact(['season' => 2026, 'rank' => 3]), ['type' => 'nope', 'schemaVersion' => 1, 'normalized' => []], ['type' => 'standing', 'schemaVersion' => 9, 'normalized' => []]], ['source' => 'gmm', 'url' => 'https://www.gmm.example/meisterschaft']);
        $this->assertSame(['inserted' => 1, 'updated' => 0, 'unchanged' => 0, 'conflicts' => 0], array_diff_key($r, ['rejected' => 1]));
        $this->assertSame(['type:rank', 'missing:rider', 'schema_unknown', 'schema_version_mismatch'], array_column($r['rejected'], 'reason'));
        $row = $this->pdo->query("SELECT * FROM catalog_facts WHERE catalog_id = {$this->cid}")->fetch();
        $this->assertSame('2026|1', $row['natural_key'], 'Schlüssel wird serverseitig gebildet');
        $this->assertSame('2026-12-31', $row['valid_until']);
        $this->assertStringNotContainsString('evil', $row['normalized']);
        $this->assertSame(26, strlen($row['fact_id']));
        $again = $fs->ingest($this->cid, $this->def(), [$a], ['source' => 'gmm']);
        $this->assertSame(1, $again['unchanged']);
        $b = $this->fact(['season' => 2026, 'rank' => 1, 'rider' => 'Alex Adler', 'points' => 260.5]);
        $this->assertSame(1, $fs->ingest($this->cid, $this->def(), [$b], ['source' => 'gmm'])['updated']);
        $row = $this->pdo->query("SELECT revision, conflict FROM catalog_facts WHERE catalog_id = {$this->cid}")->fetch();
        $this->assertSame([2, 0], [(int) $row['revision'], (int) $row['conflict']]);
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM catalog_fact_revisions')->fetchColumn());
    }

    public function testDifferentSourceWithDifferentValueIsAConflictAndNeverOverwrites(): void
    {
        $fs = new FactStore($this->pdo, fn() => $this->t);
        $fs->ingest($this->cid, $this->def(), [$this->fact(['season' => 2026, 'rank' => 2, 'rider' => 'Ben Baum', 'points' => 245])], ['source' => 'gmm']);
        $r = $fs->ingest($this->cid, $this->def(), [$this->fact(['season' => 2026, 'rank' => 2, 'rider' => 'Ben Baum', 'points' => 199])], ['source' => 'fremd']);
        $this->assertSame(1, $r['conflicts']);
        $row = $this->pdo->query("SELECT conflict, normalized FROM catalog_facts WHERE catalog_id = {$this->cid}")->fetch();
        $this->assertSame(1, (int) $row['conflict']);
        $this->assertStringContainsString('245', $row['normalized'], 'bestehender Wert bleibt');
        $this->assertSame(['conflict'], $this->pdo->query("SELECT kind FROM catalog_fact_revisions WHERE kind = 'conflict'")->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame(1, $fs->ingest($this->cid, $this->def(), [$this->fact(['season' => 2026, 'rank' => 2, 'rider' => 'Ben Baum', 'points' => 246])], ['source' => 'gmm'])['updated'], 'Eigentümer-Quelle darf aktualisieren und löst den Konflikt');
        $this->assertSame(0, (int) $this->pdo->query("SELECT conflict FROM catalog_facts WHERE catalog_id = {$this->cid}")->fetchColumn());
    }

    public function testAgentOpFactsRequiresPublicActiveCatalogWithSchemaAndAllowedDocumentUrl(): void
    {
        $ok = $this->push->catalogs(1, ['op' => 'facts', 'catalog' => 'tst-facts', 'source' => 'gmm', 'url' => 'https://www.gmm.example/meisterschaft', 'facts' => [$this->fact(['season' => 2026, 'rank' => 1, 'rider' => 'A'])]])['result'];
        $this->assertSame(1, $ok['inserted']);
        $this->mk('tst-priv', 'private');
        $this->mk('tst-noschema', 'public', false);
        foreach ([['catalog' => 'tst-priv'], ['catalog' => 'tst-noschema'], ['catalog' => 'tst-none'], ['catalog' => 'tst-facts', 'url' => 'https://evil.example/x']] as $bad) {
            try {
                $this->push->catalogs(1, ['op' => 'facts', 'facts' => [$this->fact(['season' => 2026, 'rank' => 1, 'rider' => 'A'])]] + $bad);
                $this->fail('muss abgelehnt werden: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDocumentRevisionTablesAndExtendedMetadata(): void
    {
        $kq = new KnowledgeQuery($this->pdo, fn() => $this->t);
        $url = 'https://www.gmm.example/ergebnisse/lauf-01.pdf';
        $in = ['url' => $url, 'title' => 'Lauf 1', 'type' => 'pdf', 'hash' => str_repeat('a', 64), 'sections' => [['h' => 'Seite 1', 't' => 'Text']], 'status' => 'ok', 'extraction' => 'partial', 'adapterVersion' => '1', 'bytes' => 853, 'dataClass' => 'document', 'validUntil' => '2026-12-31',
            'tables' => [['heading' => 'Ergebnis', 'header' => ['Platz', 'Fahrer'], 'rowCount' => 2, 'rows' => [['1', 'Alex'], ['2', 'Ben']]]]];
        $r = $kq->storeDocument($this->cid, 'gmm', $in);
        $this->assertSame(1, $r['tables']);
        $d = $this->pdo->query("SELECT * FROM technical_documents WHERE id = {$r['doc']}")->fetch();
        $this->assertSame(['pdf', 1, 'partial', 'indexed', '1', 853, 'document', '2026-12-31'], [$d['content_type'], (int) $d['revision'], $d['extraction_status'], $d['index_status'], $d['adapter_version'], (int) $d['bytes'], $d['data_class'], $d['valid_until']]);
        $kq->storeDocument($this->cid, 'gmm', $in); // gleicher Inhalt: keine neue Revision
        $this->assertSame(1, (int) $this->pdo->query("SELECT revision FROM technical_documents WHERE id = {$r['doc']}")->fetchColumn());
        $kq->storeDocument($this->cid, 'gmm', ['hash' => str_repeat('b', 64)] + $in);
        $this->assertSame(2, (int) $this->pdo->query("SELECT revision FROM technical_documents WHERE id = {$r['doc']}")->fetchColumn());
        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM technical_document_revisions WHERE doc_id = {$r['doc']}")->fetchColumn());
        $this->assertSame('["Platz","Fahrer"]', $this->pdo->query("SELECT header FROM technical_document_tables WHERE doc_id = {$r['doc']}")->fetchColumn());
        $f = $kq->storeDocument($this->cid, 'gmm', ['url' => $url, 'status' => 'not_extractable']);
        $this->assertSame(0, $f['tables']);
        $this->assertSame(['failed', 'none'], array_values($this->pdo->query("SELECT extraction_status, index_status FROM technical_documents WHERE id = {$r['doc']}")->fetch(\PDO::FETCH_NUM)));
    }

    public function testOldPoliciesAndCatalogsWithoutFactSchemasStayValid(): void
    {
        $d = CatalogSchema::validate(['id' => 'tst-old', 'name' => 'Alt', 'sources' => [['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/f.xml', 'trust' => 'official']], 'processing' => [['type' => 'normalize']]]);
        $this->assertArrayNotHasKey('factSchemas', $d);
    }
}
