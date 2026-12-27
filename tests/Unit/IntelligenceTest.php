<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Db;
use BlogSite\Env;
use BlogSite\Knowledge\KnowledgeRepository;
use PHPUnit\Framework\TestCase;

final class IntelligenceTest extends TestCase
{
    public function testEmptyWindowReportsZeroUsageAndNoUnknownCost(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $pdo = Db::pdo();
            $pdo->query('SELECT ai_mode FROM ai_usage LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 042.');
        }
        $k = new KnowledgeRepository($pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $r = $k->intelligence('2999-01-01 00:00:00');
        $this->assertSame(['live' => 0, 'rules' => 0, 'reuse' => 0], $r['usage']);
        $this->assertSame(0, $r['costUnknown']);
        $this->assertArrayHasKey('facts', $r['counts']);
        $this->assertGreaterThanOrEqual(0, $r['gaps']);
    }
}
