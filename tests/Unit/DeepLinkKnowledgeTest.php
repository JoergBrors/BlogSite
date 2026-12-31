<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\CatalogRepository;
use BlogSite\Connect\AgentPush;
use BlogSite\Mcp\McpServer;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/**
 * Deep-Link-Dokumente serverseitig (ADR-CATALOG-015): Ablage nur für freigegebene Hosts/Pfade öffentlicher Catalogs, Inhalts-Hash,
 * Volltextsuche, Abruf über die Agent-Schnittstelle, Wissenslücken. Synthetische `tst-`-Daten. Dokumentiert außerdem die Integrationslücke (F-25):
 * Dokumentabschnitte sind weder über MCP noch im LLM-Kontext erreichbar.
 */
final class DeepLinkKnowledgeTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private CatalogRepository $repo;
    private AgentPush $push;
    private const CAT = 'tst-deeplink';
    private const URL = 'https://docs.example.org/guide/a';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM technical_document_sections LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Wissensspeicher.');
        }
        $this->t = new \DateTimeImmutable('2026-12-28 10:00:00', new \DateTimeZone('UTC'));
        $this->repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $this->push = new AgentPush($this->pdo, fn() => $this->t);
        $this->clean();
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
        $d['id'] = self::CAT;
        $d['visibility'] = 'public';
        $d['linkPolicy'] = ['enabled' => true, 'hosts' => ['docs.example.org'], 'paths' => ['/guide'], 'types' => ['html', 'markdown'], 'maxLinks' => 2, 'maxBytes' => 100000];
        $this->repo->save($d, 'oid');
        $this->repo->setEnabled(self::CAT, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE d FROM technical_documents d JOIN catalogs c ON c.id = d.catalog_id WHERE c.catalog_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-%'");
    }

    /** @param array<string,mixed> $o @return array<string,mixed> */
    private function doc(array $o = []): array
    {
        return $o + ['op' => 'document', 'catalog' => self::CAT, 'source' => 'heise-security', 'url' => self::URL, 'title' => 'Leitfaden', 'type' => 'html', 'status' => 'ok',
            'hash' => hash('sha256', 'v1'), 'sections' => [['h' => 'Einleitung', 't' => 'Dieser Zebrafink-Leitfaden beschreibt die Stilllegung.'], ['h' => 'Details', 't' => 'Weitere Hinweise.']], 'facts' => []];
    }

    public function testStoredDocumentIsFoundByFullTextSearchAndReadableByUrl(): void
    {
        $this->assertSame(2, $this->push->catalogs(1, $this->doc())['result']['sections']);
        $hits = $this->push->catalogs(1, ['op' => 'search', 'catalog' => self::CAT, 'q' => 'Zebrafink'])['results'];
        $this->assertContains('section', array_column($hits, 'kind'), 'Abschnitt per Volltext auffindbar');
        $d = $this->push->catalogs(1, ['op' => 'get_document', 'url' => self::URL])['document'];
        $this->assertSame('Leitfaden', $d['title']);
        $this->assertSame(hash('sha256', 'v1'), $d['content_hash']);
        $this->assertSame(['Einleitung', 'Details'], array_column($d['sections'], 'heading'));
    }

    public function testChangedContentReplacesSectionsAndHash(): void
    {
        $this->push->catalogs(1, $this->doc());
        $this->push->catalogs(1, $this->doc(['hash' => hash('sha256', 'v2'), 'sections' => [['h' => 'Neu', 't' => 'Nur noch ein Abschnitt.']]]));
        $d = $this->push->catalogs(1, ['op' => 'get_document', 'url' => self::URL])['document'];
        $this->assertSame(hash('sha256', 'v2'), $d['content_hash']);
        $this->assertSame(['Neu'], array_column($d['sections'], 'heading'), 'alte Abschnitte werden ersetzt, nicht angehäuft');
        $this->assertSame([], $this->push->catalogs(1, ['op' => 'search', 'catalog' => self::CAT, 'q' => 'Zebrafink'])['results']);
    }

    public function testPolicyIsEnforcedAgainByTheServer(): void
    {
        foreach ([['url' => 'https://evil.example.net/guide/a'], ['url' => 'https://docs.example.org/privat/a'], ['url' => 'https://docs.example.org.evil.net/guide/a']] as $o) {
            try {
                $this->push->catalogs(1, $this->doc($o));
                $this->fail('abgelehnt erwartet: ' . $o['url']);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('host_not_allowed', $e->getMessage());
            }
        }
        foreach (['http://docs.example.org/guide/a', 'https://docs.example.org/guide/a b'] as $bad) {
            $this->expectException(\InvalidArgumentException::class);
            $this->push->catalogs(1, $this->doc(['url' => $bad]));
        }
    }

    public function testPrivateOrDisabledCatalogNeverStoresDocuments(): void
    {
        $this->repo->setEnabled(self::CAT, false);
        $this->expectExceptionMessage('host_not_allowed');
        $this->push->catalogs(1, $this->doc());
    }

    public function testFailedFetchIsAGapAndStoresNoSections(): void
    {
        $this->push->catalogs(1, ['op' => 'document', 'catalog' => self::CAT, 'source' => 'heise-security', 'url' => self::URL, 'status' => 'js_required']);
        $gaps = $this->push->catalogs(1, ['op' => 'gaps', 'catalog' => self::CAT])['gaps'];
        $this->assertSame(['js_required'], array_column($gaps, 'status'));
        $this->assertSame([], $this->pdo->query("SELECT 1 FROM technical_document_sections s JOIN technical_documents d ON d.id = s.doc_id WHERE d.url = '" . self::URL . "'")->fetchAll());
        $this->push->catalogs(1, $this->doc()); // späterer Erfolg löst die Lücke ab
        $this->assertSame([], $this->push->catalogs(1, ['op' => 'gaps', 'catalog' => self::CAT])['gaps']);
    }

    public function testKnownIntegrationGapDocumentsAreNotExposedViaMcpTools(): void
    {
        // F-25 (dokumentiert, offen): Dokumente/Abschnitte sind nur über die Agent-Schnittstelle (search/get_document) lesbar. Fällt dieser Test, wurde die Lücke geschlossen → Test und Doku anpassen.
        $tools = array_keys((new \ReflectionClassConstant(McpServer::class, 'TOOLS'))->getValue());
        $this->assertSame([], array_values(array_filter($tools, static fn($n) => str_contains($n, 'document') || str_contains($n, 'knowledge_search'))));
    }

    public function testPrivateCatalogNeverStoresDocumentsAndSearchStaysScopedToTheCatalog(): void
    {
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
        $d['id'] = 'tst-deeplink-priv';
        $d['visibility'] = 'private';
        $d['linkPolicy'] = ['enabled' => true, 'hosts' => ['docs.example.org'], 'paths' => [], 'types' => ['html'], 'maxLinks' => 2, 'maxBytes' => 100000];
        $this->repo->save($d, 'oid');
        $this->repo->setEnabled('tst-deeplink-priv', true);
        try {
            $this->push->catalogs(1, $this->doc(['catalog' => 'tst-deeplink-priv']));
            $this->fail('privater Catalog darf zentral keine Dokumente speichern');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('host_not_allowed', $e->getMessage());
        }
        $this->push->catalogs(1, $this->doc());
        $hits = $this->push->catalogs(1, ['op' => 'search', 'catalog' => 'tst-deeplink-priv', 'q' => 'Zebrafink'])['results'];
        $this->assertSame([], array_values(array_filter($hits, static fn($h) => ($h['kind'] ?? '') === 'section')), 'Suche im anderen Catalog findet fremde Abschnitte nicht');
    }
}
