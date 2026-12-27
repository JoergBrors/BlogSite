<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Catalog\CatalogRepository;
use BlogSite\Connect\AgentPush;
use BlogSite\Db;
use BlogSite\Env;
use PHPUnit\Framework\TestCase;

final class CatalogRunNowTest extends TestCase
{
    public function testFetchCommandKindIsKnownAndUnknownRecordHasNoJson(): void
    {
        $this->assertContains('catalog.fetch', AgentPush::KINDS);
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $pdo = Db::pdo();
            $pdo->query('SELECT 1 FROM catalog_records LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        $repo = new CatalogRepository($pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->assertNull($repo->recordJson('gibt-es.nicht', 1));
    }
}
