<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, EngineeringStore};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ADR-CATALOG-030, AP10: Kompatibilität bestehender Catalog-Vorlagen mit dem Entwurfsweg; Entwürfe berühren nie aktive Konfigurationen. */
final class EngineeringCompatTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;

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
        foreach ($this->pdo->query("SELECT id FROM eng_runs WHERE owner = 'tst-eng-compat'")->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $this->pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
        }
        $this->pdo->exec("DELETE FROM eng_runs WHERE owner = 'tst-eng-compat'");
    }

    public function testEveryBundledTemplateCanBeSavedAsDraftWithoutChangingTheActiveCatalogs(): void
    {
        $s = new EngineeringStore($this->pdo, fn() => $this->t);
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM catalog_versions')->fetchColumn();
        $n = 0;
        foreach (CatalogRepository::templates() as $tpl) {
            $run = $s->startRun('tst-eng-compat', 'Kompatibilität ' . $tpl['id'], [], 'compat-' . $tpl['id']);
            $d = $s->saveDraft($run['id'], 'tst-eng-compat', 'catalog', (string) $tpl['id'], $tpl);
            $again = $s->saveDraft($run['id'], 'tst-eng-compat', 'catalog', (string) $tpl['id'], $tpl);
            self::assertSame($d['config_hash'], $again['config_hash'], $tpl['id'] . ': Hash stabil');
            self::assertSame(1, (int) $again['version']);
            $n++;
        }
        self::assertGreaterThanOrEqual(10, $n);
        self::assertSame($before, (int) $this->pdo->query('SELECT COUNT(*) FROM catalog_versions')->fetchColumn(), 'Entwürfe erzeugen keine Catalog-Versionen');
    }
}
