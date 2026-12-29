<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, CatalogSchema, ProfileRepository};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Globale Anreicherungsprofile (ADR-CATALOG-025): Versionen, Schreibschutz, Export/Import mit Kopie bei Abweichung. */
final class ProfileRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private ProfileRepository $pr;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM enrichment_profiles LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 056.');
        }
        $this->t = new \DateTimeImmutable('2026-12-29 10:00:00', new \DateTimeZone('UTC'));
        $this->pr = new ProfileRepository($this->pdo, fn() => $this->t);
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
        $this->pdo->exec("DELETE FROM enrichment_profiles WHERE profile_key LIKE 'tst-%'");
    }

    /** @return array<string,mixed> */
    private function rule(string $host = 'example.org'): array
    {
        return ['id' => 'tst-art', 'name' => 'Artikel', 'type' => 'article_url', 'input' => ['field' => 'canonical_url'],
            'http' => ['method' => 'GET', 'allowedHosts' => [$host], 'allowedContentTypes' => ['text/html'], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2],
            'limits' => ['maxPerRun' => 10, 'cacheDays' => 7, 'minIntervalMs' => 2000], 'extract' => ['title' => true, 'identifiers' => ['cve']],
            'output' => ['target' => 'enrichment.art', 'includeProvenance' => true, 'persistRawBody' => false]];
    }

    /** @return array<string,mixed> */
    private function prof(string $host = 'example.org'): array
    {
        return ['id' => 'tst-profil', 'title' => 'Test', 'rule' => $this->rule($host)];
    }

    /** @return array<string,mixed> V2-Catalog mit einer Regel, die auf das Profil verweist */
    private function def(int $ver): array
    {
        $r = $this->rule() + ['profile' => ['id' => 'tst-profil', 'version' => $ver]];
        return ['schemaVersion' => 2, 'id' => 'tst-prof-cat', 'name' => 'T', 'category' => 'other', 'visibility' => 'public',
            'sources' => [['id' => 'feed', 'name' => 'F', 'type' => 'rss', 'url' => 'https://example.org/feed', 'enabled' => false]],
            'processing' => [['type' => 'normalize']], 'enrichment' => ['enabled' => false, 'rules' => [$r]]];
    }

    public function testSaveCreatesVersions(): void
    {
        $this->assertSame(1, $this->pr->save($this->prof(), 'oid')['version']);
        $this->assertSame(2, $this->pr->save($this->prof('example.com'), 'oid')['version']);
        $this->assertSame(2, $this->pr->get('tst-profil')['version']);
        $this->assertSame(['example.org'], $this->pr->get('tst-profil', 1)['rule']['http']['allowedHosts']);
    }

    public function testBuiltinIsReadOnlyAndSecretsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->pr->save(['id' => 'article-reader'] + $this->prof(), 'oid');
    }

    public function testCredentialsInProfileRejected(): void
    {
        $p = $this->prof();
        $p['rule']['http']['headers'] = ['Authorization' => 'Bearer x'];
        $this->expectException(\InvalidArgumentException::class);
        $this->pr->save($p, 'oid');
    }

    public function testDeleteHidesProfile(): void
    {
        $this->pr->save($this->prof(), 'oid');
        $this->pr->delete('tst-profil');
        $this->assertNull($this->pr->get('tst-profil'));
    }

    public function testProfileReferenceSurvivesSchemaAndExportCarriesProfile(): void
    {
        $this->pr->save($this->prof(), 'oid');
        $d = CatalogSchema::validate($this->def(1));
        $this->assertSame(['id' => 'tst-profil', 'version' => 1], $d['enrichment']['rules'][0]['profile']);
        $p = $this->pr->forExport($d);
        $this->assertCount(1, $p);
        $this->assertSame('tst-profil', $p[0]['id']);
    }

    public function testImportCreatesMissingReusesIdenticalAndCopiesDifferent(): void
    {
        $exp = [['id' => 'tst-profil', 'version' => 1, 'title' => 'Test', 'rule' => $this->rule()]];
        $d = CatalogSchema::validate($this->def(1));
        $r1 = $this->pr->importFor($d, $exp, 'oid');
        $this->assertSame(['id' => 'tst-profil', 'version' => 1], $r1['definition']['enrichment']['rules'][0]['profile']);
        $r2 = $this->pr->importFor($d, $exp, 'oid');
        $this->assertSame(1, $this->pr->get('tst-profil')['version'], 'identisch: keine neue Version');
        $this->assertStringContainsString('identisch', implode(' ', $r2['notes']));
        $diff = [['id' => 'tst-profil', 'version' => 1, 'title' => 'Test', 'rule' => $this->rule('other.example')]];
        $r3 = $this->pr->importFor($d, $diff, 'oid');
        $ref = $r3['definition']['enrichment']['rules'][0]['profile'];
        $this->assertNotSame('tst-profil', $ref['id']);
        $this->assertSame(['other.example'], $this->pr->get($ref['id'])['rule']['http']['allowedHosts']);
        $this->assertSame(['example.org'], $this->pr->get('tst-profil')['rule']['http']['allowedHosts'], 'Original unverändert');
        $this->pdo->exec("DELETE FROM enrichment_profiles WHERE profile_key LIKE 'tst-%'");
    }

    public function testMissingProfileInFileUnlinksRule(): void
    {
        $r = $this->pr->importFor(CatalogSchema::validate($this->def(1)), [], 'oid');
        $this->assertArrayNotHasKey('profile', $r['definition']['enrichment']['rules'][0]);
    }
}
