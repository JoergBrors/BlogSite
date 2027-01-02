<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, EnrichmentPlanner};
use BlogSite\Knowledge\KnowledgeQuery;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Textqualität von Dokumenten (P1 PDF Extraction Quality): Persistenz, Indexstatus, Revisionen bei Adapterwechsel, Plan. Synthetische Catalogs `tst-dq-*`. */
final class DocumentQualityTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private KnowledgeQuery $kq;
    private int $cid = 0;
    private const URL = 'https://docs.example.org/reglement.pdf';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT quality_status FROM technical_documents LIMIT 1');
            $this->pdo->query('SELECT adapter_version FROM technical_document_revisions LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 082.');
        }
        $this->t = new \DateTimeImmutable('2027-01-02 10:00:00', new \DateTimeZone('UTC'));
        $this->kq = new KnowledgeQuery($this->pdo, fn() => $this->t);
        $this->clean();
        $repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
        $d['id'] = 'tst-dq-pub';
        $d['enrichment']['enabled'] = true;
        $d['sources'] = [$d['sources'][0]];
        $d['linkPolicy'] = ['enabled' => true, 'hosts' => ['docs.example.org'], 'types' => ['html', 'pdf'], 'maxDepth' => 1, 'maxRequests' => 5];
        $repo->save($d, 'oid');
        $repo->setEnabled('tst-dq-pub', true);
        $this->cid = (int) $this->pdo->query("SELECT id FROM catalogs WHERE catalog_key = 'tst-dq-pub'")->fetchColumn();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-dq-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-dq-%'");
    }

    /** @param array<string,mixed> $extra */
    private function store(array $extra = []): array
    {
        return $this->kq->storeDocument($this->cid, 's', $extra + ['url' => self::URL, 'title' => 'Reglement', 'type' => 'pdf', 'hash' => str_repeat('b', 64), 'extraction' => 'ok', 'adapterVersion' => '2', 'sections' => [['h' => 'Seite 1', 't' => 'Reglement Klasse 600 gültig ab 2027']]]);
    }

    private function row(): array
    {
        return $this->pdo->query("SELECT * FROM technical_documents WHERE catalog_id = {$this->cid}")->fetch();
    }

    public function testUnreliableQualityIsPersistedWithCausesAndPagesAndIndexIsDegradedNotIndexed(): void
    {
        $this->store(['quality' => ['status' => 'degraded', 'metrics' => ['pageCoverage' => 0.5, 'chars' => 120, 'evil' => 9, 'controlRatio' => -1], 'causes' => ['cid_without_tounicode', 'Bad Cause!', 5], 'unreliablePages' => [2, 0, 'x', 3]]]);
        $r = $this->row();
        $this->assertSame('degraded', $r['quality_status']);
        $this->assertSame('partial', $r['extraction_status'], 'Qualität eingeschränkt ⇒ nie „ok“');
        $this->assertSame('degraded', $r['index_status'], 'nie als vollständig indexiert');
        $this->assertSame('cid_without_tounicode', $r['quality_causes']);
        $this->assertSame('2,3', $r['unreliable_pages']);
        $this->assertSame(['pageCoverage' => 0.5, 'chars' => 120], json_decode((string) $r['quality_metrics'], true), 'Unbekanntes und Negatives wird verworfen');
        $q = KnowledgeQuery::qualityOf($r);
        $this->assertFalse($q['reliable']);
        $this->assertSame([2, 3], $q['unreliablePages']);
    }

    public function testGoodQualityIsIndexedAndMissingQualityIsUnknownNeverGood(): void
    {
        $this->store(['quality' => ['status' => 'good', 'metrics' => ['chars' => 30]]]);
        $this->assertSame('indexed', $this->row()['index_status']);
        $this->assertTrue(KnowledgeQuery::qualityOf($this->row())['reliable']);
        $this->pdo->exec("UPDATE technical_documents SET quality_status = NULL WHERE catalog_id = {$this->cid}");
        $q = KnowledgeQuery::qualityOf($this->row());
        $this->assertSame('unknown', $q['status']);
        $this->assertArrayNotHasKey('reliable', $q);
    }

    public function testAllPagesUnreliableStoresNoSectionsButKeepsDocumentAndCause(): void
    {
        $r = $this->kq->storeDocument($this->cid, 's', ['url' => self::URL, 'title' => 'Reglement', 'type' => 'pdf', 'hash' => str_repeat('c', 64), 'extraction' => 'partial', 'adapterVersion' => '2', 'sections' => [],
            'quality' => ['status' => 'unreliable', 'metrics' => ['chars' => 900], 'causes' => ['cid_without_tounicode'], 'unreliablePages' => [1, 2]]]);
        $this->assertSame(0, $r['sections']);
        $row = $this->row();
        $this->assertSame('none', $row['index_status']);
        $this->assertSame('unreliable', $row['quality_status']);
    }

    public function testNewAdapterVersionWithSameBytesCreatesNewRevisionAndKeepsHistory(): void
    {
        $this->store(['adapterVersion' => '1', 'quality' => ['status' => 'unreliable', 'causes' => ['control_characters']]]);
        $this->assertSame(1, (int) $this->row()['revision']);
        $this->store(['adapterVersion' => '2', 'quality' => ['status' => 'good']]);
        $row = $this->row();
        $this->assertSame(2, (int) $row['revision']);
        $this->assertSame('good', $row['quality_status']);
        $revs = $this->pdo->query("SELECT revision, adapter_version, quality_status FROM technical_document_revisions WHERE doc_id = {$row['id']} ORDER BY revision")->fetchAll();
        $this->assertSame([['revision' => 1, 'adapter_version' => '1', 'quality_status' => 'unreliable'], ['revision' => 2, 'adapter_version' => '2', 'quality_status' => 'good']], $revs, 'Historie bleibt');
        $this->store(['adapterVersion' => '2', 'quality' => ['status' => 'good']]);
        $this->assertSame(2, (int) $this->row()['revision'], 'gleiche Bytes, gleicher Adapter: keine neue Revision');
    }

    public function testPlanListsDegradedDocumentsAsStaleReasonAndNotWhenGood(): void
    {
        $pl = new EnrichmentPlanner($this->pdo, fn() => $this->t);
        $this->store(['quality' => ['status' => 'degraded', 'causes' => ['control_characters']]]);
        $p = $pl->plan('tst-dq-pub');
        $this->assertSame(1, $p['staleReasons']['documents_degraded']);
        $this->assertSame(1, $p['documents']['degraded']);
        $this->store(['quality' => ['status' => 'good']]);
        $this->assertArrayNotHasKey('documents_degraded', (array) $pl->plan('tst-dq-pub')['staleReasons']);
    }

    public function testCockpitShowsQualityCausesPagesAndAdapterEscaped(): void
    {
        $item = ['title' => 'R', 'url' => 'https://docs.example.org/r.pdf', 'type' => 'pdf', 'dataClass' => null, 'revision' => 2, 'extractionStatus' => 'partial', 'indexStatus' => 'degraded', 'sections' => 1, 'tables' => 0, 'fetchedAt' => '2027-01-02 10:00:00', 'adapterVersion' => '2', 'quality' => ['status' => 'unreliable', 'causes' => ['cid_without_tounicode', '<b>x</b>'], 'unreliablePages' => [2, 3]]];
        $html = \BlogSite\View::render('wissen', ['cats' => [['key' => 'tst-dq-pub', 'name' => 'T']], 'sel' => 'tst-dq-pub', 'tab' => 'dokumente', 'data' => ['catalog' => 'tst-dq-pub', 'tab' => 'dokumente', 'items' => [$item], 'total' => 1]]);
        $this->assertStringContainsString('unzuverlässig', $html);
        $this->assertStringContainsString('cid_without_tounicode', $html);
        $this->assertStringContainsString('Seiten 2, 3', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }
}
