<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, EngineeringMonitor};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ADR-CATALOG-030, AP9: Überwachung erzeugt nur Vorschläge; aktive Konfiguration bleibt unverändert. Nur synthetische Daten (tst-eng-*). */
final class EngineeringMonitorTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private EngineeringMonitor $m;
    private CatalogRepository $repo;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM eng_runs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 064.');
        }
        $this->t = new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC'));
        $this->m = new EngineeringMonitor($this->pdo, fn() => $this->t);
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
        $this->pdo->exec("DELETE FROM eng_runs WHERE owner = 'system:monitor' AND goal LIKE '%tst-eng-%'");
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-eng-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-eng-%'");
    }

    private function seed(string $key, bool $sick): int
    {
        $this->repo->save(['schemaVersion' => 1, 'id' => $key, 'name' => 'M', 'visibility' => 'public', 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'enabled' => true, 'trust' => 'official']]], 'tst');
        $this->repo->setEnabled($key, true);
        $id = (int) $this->pdo->query("SELECT id FROM catalogs WHERE catalog_key = '$key'")->fetchColumn();
        $run = $this->pdo->prepare("INSERT INTO catalog_runs (catalog_id, source_id, runtime, code, drift, created_at) VALUES (?,?,?,?,?,?)");
        $run->execute([$id, 's1', 'rt', $sick ? 'http_500' : 'ok', $sick ? 1 : 0, $this->t->modify($sick ? '-100 hours' : '-1 hour')->format('Y-m-d H:i:s')]);
        $en = $this->pdo->prepare("INSERT INTO catalog_enrichment_runs (catalog_id, rule_id, kind, requests, n_ok, n_failed, created_at) VALUES (?,?,?,?,?,?,?)");
        $en->execute([$id, 'art', 'universal', $sick ? 90 : 10, $sick ? 5 : 20, $sick ? 20 : 0, $this->t->modify('-1 day')->format('Y-m-d H:i:s')]);
        $en->execute([$id, 'art', 'universal', 20, 20, 0, $this->t->modify('-10 days')->format('Y-m-d H:i:s')]);
        return $id;
    }

    /** @param list<array{catalog:string,findings:list<array<string,mixed>>}> $scan @return list<string> */
    private function idsFor(array $scan, string $key): array
    {
        foreach ($scan as $x) {
            if ($x['catalog'] === $key) {
                return array_column($x['findings'], 'id');
            }
        }
        return [];
    }

    public function testDetectsSourceErrorDriftStaleFailuresAndCostGrowth(): void
    {
        $this->seed('tst-eng-sick', true);
        $this->seed('tst-eng-fine', false);
        $scan = $this->m->scan();
        $ids = $this->idsFor($scan, 'tst-eng-sick');
        foreach (['source_error', 'schema_drift', 'stale', 'enrichment_failures', 'cost_growth'] as $want) {
            self::assertContains($want, $ids, $want);
        }
        self::assertSame([], $this->idsFor($scan, 'tst-eng-fine'), 'gesunder Catalog: keine Befunde');
    }

    public function testProposalIsIdempotentLimitedAndNeverChangesActiveConfiguration(): void
    {
        $this->seed('tst-eng-sick', true);
        $before = $this->repo->get('tst-eng-sick');
        $scan = array_values(array_filter($this->m->scan(), static fn($x) => $x['catalog'] === 'tst-eng-sick'));
        $a = $this->m->propose($scan);
        $b = $this->m->propose($scan);
        self::assertSame($a[0]['runId'], $b[0]['runId']);
        self::assertTrue($b[0]['reused']);
        $runs = array_filter($this->m->runs(), static fn($r) => str_contains((string) $r['goal'], 'tst-eng-sick'));
        self::assertCount(1, $runs);
        self::assertSame('queued', array_values($runs)[0]['state']);
        $after = $this->repo->get('tst-eng-sick');
        self::assertSame($before['version_no'], $after['version_no'], 'aktive Version unverändert');
        self::assertSame($before['definition'], $after['definition']);
        self::assertTrue((bool) $after['enabled']);
        $many = array_fill(0, 9, ['catalog' => 'tst-eng-x', 'findings' => [['id' => 'stale', 'detail' => 'x']]]);
        for ($i = 0; $i < 9; $i++) {
            $many[$i]['catalog'] = 'tst-eng-x' . $i;
        }
        self::assertCount(5, $this->m->propose($many), 'höchstens 5 Vorschläge je Lauf');
        $this->pdo->exec("DELETE FROM eng_runs WHERE owner = 'system:monitor' AND goal LIKE '%tst-eng-x%'");
    }

    public function testMissingMeasurementsStayUnknownAndTriggerNothing(): void
    {
        $this->repo->save(['schemaVersion' => 1, 'id' => 'tst-eng-new', 'name' => 'N', 'visibility' => 'public', 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/f.xml', 'enabled' => true, 'trust' => 'official']]], 'tst');
        $this->repo->setEnabled('tst-eng-new', true);
        self::assertSame([], $this->idsFor($this->m->scan(), 'tst-eng-new'), 'ohne Messwerte kein Befund');
    }
}
