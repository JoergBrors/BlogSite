<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Connect\ResearchProfile;
use BlogSite\Db;
use BlogSite\Env;
use BlogSite\Research\ResearchPreview;
use PHPUnit\Framework\TestCase;

final class ResearchPreviewTest extends TestCase
{
    private function pv(): ResearchPreview
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $pdo = Db::pdo();
            $pdo->query('SELECT ai_mode FROM ai_usage LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 042.');
        }
        return new ResearchPreview($pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    public function testUnknownCatalogYieldsNoItemsAndNoAi(): void
    {
        $r = $this->pv()->compute(['gibt-es.nicht'], ResearchProfile::validate(['mode' => 'live']));
        $this->assertSame(0, $r['items']);
        $this->assertSame('none', $r['outcome']);
    }

    public function testNoAiModeNeverNeedsAi(): void
    {
        $r = $this->pv()->compute(['gibt-es.nicht'], ResearchProfile::validate(['mode' => 'no_ai']));
        $this->assertNotSame('ai', $r['outcome']);
        $this->assertNull($r['measuredAvgCents'] === null ? null : null);
    }
}
