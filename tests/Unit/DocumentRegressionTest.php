<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, CatalogSchema, LinkPolicy};
use BlogSite\Knowledge\KnowledgeQuery;
use BlogSite\Mcp\KnowledgeReadTools;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** GMM-Regressionskorrektur: verlustfreie Abschnitte, Kürzungsindikatoren, Klassifikation, Elternverknüpfung, Link-Richtlinie, öffentlicher Abruf. Synthetische Catalogs `tst-*`. */
final class DocumentRegressionTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private KnowledgeQuery $kq;
    private int $pub = 0;
    private int $priv = 0;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT truncated, doc_type, season, doc_class FROM technical_documents LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 080.');
        }
        $this->t = new \DateTimeImmutable('2027-01-01 10:00:00', new \DateTimeZone('UTC'));
        $this->kq = new KnowledgeQuery($this->pdo, fn() => $this->t);
        $this->clean();
        $this->pub = $this->mk('tst-doc-pub', 'public');
        $this->priv = $this->mk('tst-doc-priv', 'private');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-doc-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-doc-%'");
    }

    private function mk(string $key, string $vis): int
    {
        $repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
        $d['id'] = $key;
        $d['visibility'] = $vis;
        $d['sources'] = [$d['sources'][0]];
        $repo->save($d, 'oid');
        $repo->setEnabled($key, true);
        return (int) $this->pdo->query("SELECT id FROM catalogs WHERE catalog_key = '$key'")->fetchColumn();
    }

    public function testLongSectionIsStoredLosslesslyAndEndsOnSentenceBoundary(): void
    {
        $text = trim(str_repeat('Der Lauf wurde in der letzten Runde entschieden. ', 200)); // ≈ 9.800 Zeichen in einem Abschnitt
        $r = $this->kq->storeDocument($this->pub, 's', ['url' => 'https://docs.example.org/bericht', 'title' => 'Bericht', 'hash' => str_repeat('a', 64), 'sections' => [['h' => 'Rennbericht', 't' => $text]], 'extraction' => 'ok']);
        self::assertGreaterThanOrEqual(3, $r['sections']);
        $d = $this->kq->getPublicDocument('', $r['doc'], 0, 10, 20000);
        self::assertFalse($d['documentTruncated']);
        self::assertSame(mb_strlen($text), $d['originalChars']);
        $joined = '';
        foreach ($d['sections'] as $s) {
            self::assertLessThanOrEqual(4000, mb_strlen($s['text']));
            self::assertStringEndsWith('entschieden.', $s['text'], 'nie mitten im Satz');
            self::assertFalse($s['truncated']);
            $joined .= ($joined === '' ? '' : ' ') . $s['text'];
        }
        self::assertSame($text, $joined, 'verlustfrei');
        self::assertMatchesRegularExpression('/\(Teil 2\/\d\)$/', $d['sections'][1]['heading']);
        self::assertFalse($d['truncated'] && $d['nextSection'] === null, 'Ende erreicht ⇒ nicht gekürzt');
    }

    public function testExplicitTruncationIsReportedWhenMoreThanTwoHundredSectionsOrAgentClaims(): void
    {
        $secs = array_map(static fn($i) => ['h' => "K$i", 't' => 'Text ' . $i . '.'], range(1, 230));
        $r = $this->kq->storeDocument($this->pub, 's', ['url' => 'https://docs.example.org/gross', 'title' => 'G', 'hash' => str_repeat('b', 64), 'sections' => $secs]);
        self::assertSame(200, $r['sections']);
        $d = $this->kq->getPublicDocument('', $r['doc'], 0, 1, 2000);
        self::assertTrue($d['documentTruncated']);
        self::assertGreaterThan($d['storedChars'], $d['originalChars']);
        $c = $this->kq->storeDocument($this->pub, 's', ['url' => 'https://docs.example.org/claim', 'title' => 'C', 'hash' => str_repeat('c', 64), 'sections' => [['h' => 'a', 't' => 'kurz.']], 'truncation' => ['truncated' => true, 'originalChars' => 50000]]);
        $d2 = $this->kq->getPublicDocument('', $c['doc'], 0, 1, 2000);
        self::assertTrue($d2['documentTruncated']);
        self::assertSame(50000, $d2['originalChars']);
    }

    public function testMetadataParentRecordAndPublicListingWithFilters(): void
    {
        $this->pdo->prepare("INSERT INTO catalog_records (catalog_id, source_id, external_id, catalog_version, title, canonical_url, retrieved_at, first_seen_at, content_hash) VALUES (?, 's', 'x1', 1, 'Rennberichte', 'https://docs.example.org/rennberichte', NOW(), NOW(), ?)")->execute([$this->pub, str_repeat('d', 64)]);
        $rid = (int) $this->pdo->lastInsertId();
        foreach ([['600', 2026, 'report', 'lauf-1'], ['125', 2026, 'report', 'lauf-2'], ['600', 2025, 'results', 'lauf-3']] as [$cl, $se, $ty, $n]) {
            $this->kq->storeDocument($this->pub, 's', ['url' => 'https://docs.example.org/' . $n, 'title' => 'T ' . $n, 'hash' => hash('sha256', $n), 'sections' => [['h' => 'h', 't' => 'Inhalt ' . $n]], 'docClass' => $cl, 'season' => $se, 'docType' => $ty,
                'parentUrl' => 'https://docs.example.org/rennberichte', 'extraction' => 'ok', 'adapterVersion' => '1', 'bytes' => 1234]);
        }
        $this->kq->storeDocument($this->pub, 's', ['url' => 'https://docs.example.org/evil', 'title' => 'E', 'hash' => hash('sha256', 'e'), 'sections' => [['h' => 'h', 't' => 'x']], 'docClass' => '<script>', 'season' => 1500, 'docType' => 'Bad Type', 'parentUrl' => 'http://nope']);
        $tools = new KnowledgeReadTools($this->pdo, fn() => $this->t);
        $all = $tools->run('catalog_list_documents', ['catalog' => 'tst-doc-pub']);
        self::assertSame(4, $all['total']);
        $c600 = $tools->run('catalog_list_documents', ['catalog' => 'tst-doc-pub', 'class' => '600', 'season' => 2026]);
        self::assertSame(1, $c600['total']);
        $it = $c600['items'][0];
        self::assertSame([$rid, 'report', 2026, '600', 'ok', 'indexed', false], [$it['parentRecordId'], $it['docType'], $it['season'], $it['class'], $it['extractionStatus'], $it['indexStatus'], $it['truncated']]);
        $evil = $this->pdo->query("SELECT doc_class, season, doc_type, parent_record_id FROM technical_documents WHERE url = 'https://docs.example.org/evil'")->fetch();
        self::assertSame([null, null, null, null], array_values($evil), 'ungültige Klassifikation und Eltern-URL werden verworfen');
        $p1 = $tools->run('catalog_list_documents', ['catalog' => 'tst-doc-pub', 'limit' => 3]);
        $p2 = $tools->run('catalog_list_documents', ['catalog' => 'tst-doc-pub', 'limit' => 3, 'offset' => 3]);
        self::assertSame([3, true, 3], [$p1['returned'], $p1['truncated'], $p1['nextOffset']]);
        self::assertSame([1, false, null], [$p2['returned'], $p2['truncated'], $p2['nextOffset']]);
    }

    public function testPrivateCatalogDocumentsNeverReachPublicTools(): void
    {
        $r = $this->kq->storeDocument($this->priv, 's', ['url' => 'https://docs.example.org/geheim', 'title' => 'Geheim', 'hash' => str_repeat('e', 64), 'sections' => [['h' => 'h', 't' => 'Geheimnisvolles Superpole-Ergebnis']]]);
        $tools = new KnowledgeReadTools($this->pdo, fn() => $this->t);
        foreach ([['catalog_get_document', ['documentId' => $r['doc']]], ['catalog_get_document', ['url' => 'https://docs.example.org/geheim']]] as [$tool, $args]) {
            try {
                $tools->run($tool, $args);
                self::fail('privates Dokument darf nicht lesbar sein');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame(0, $tools->run('catalog_search_documents', ['query' => 'Geheimnisvolles', 'catalog' => ''])['result']['total']);
        $this->expectException(\InvalidArgumentException::class);
        $tools->run('catalog_list_documents', ['catalog' => 'tst-doc-priv']);
    }

    public function testLinkPolicyPatternsAreValidatedHashedAndEnforcedOnTheServer(): void
    {
        $p = CatalogSchema::linkPolicy(['enabled' => true, 'hosts' => ['www.gmm.example'], 'paths' => ['/'], 'excludePatterns' => ['125ccm', '300CCM'], 'prefer' => [['match' => '600', 'weight' => 5]], 'classify' => ['docType' => ['rennbericht' => 'report'], 'class' => ['600ccm' => '600'], 'season' => true]]);
        self::assertSame(['125ccm', '300ccm'], $p['excludePatterns']);
        self::assertSame('excluded_pattern', LinkPolicy::check($p, 'https://www.gmm.example/rennbericht-125ccm-1/'));
        self::assertNull(LinkPolicy::check($p, 'https://www.gmm.example/rennbericht-600ccm-1/'));
        $plain = CatalogSchema::linkPolicy(['enabled' => true, 'hosts' => ['www.gmm.example']]);
        self::assertArrayNotHasKey('excludePatterns', $plain);
        self::assertArrayNotHasKey('classify', $plain);
        foreach ([['excludePatterns' => ['(a+)+$']], ['prefer' => [['match' => 'x', 'weight' => 99]]], ['prefer' => ['x']], ['classify' => ['class' => ['x' => 'bad value!']]]] as $bad) {
            try {
                CatalogSchema::linkPolicy(['enabled' => true, 'hosts' => ['www.gmm.example']] + $bad);
                self::fail('muss abgelehnt werden: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRealHostGmmTemplateValidatesAndActivatesNothing(): void
    {
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/german-moto-masters-600.v2.catalog.json'), true);
        $v = CatalogSchema::validate($d);
        self::assertSame('blogsite.german-moto-masters-600-v2', $v['id']);
        self::assertSame(['championship_standing', 'rookie_standing', 'race_result'], array_column($v['factSchemas'], 'type'));
        self::assertContains('pdf', $v['linkPolicy']['types']);
        foreach ($v['sources'] as $s) {
            self::assertFalse($s['enabled']);
        }
        self::assertFalse($v['enrichment']['enabled']);
        self::assertFalse($v['policy']['autoPublish'] ?? false);
    }
}
