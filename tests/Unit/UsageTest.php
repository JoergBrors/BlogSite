<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\{Db, Env, Usage};
use PDO;
use PHPUnit\Framework\TestCase;

/** ADR-PUBLIC-004: nur aggregierte Tageszähler, standardmäßig aus, keine personenbezogenen Spalten. */
final class UsageTest extends TestCase
{
    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM usage_daily LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 048.');
        }
        $this->pdo->exec("DELETE FROM usage_daily WHERE metric IN ('article','feed','api','mcp')");
    }

    protected function tearDown(): void
    {
        putenv('USAGE_STATS');
        $this->pdo?->exec("DELETE FROM usage_daily WHERE metric IN ('article','feed','api','mcp')");
    }

    public function testNothingIsCountedWhenSwitchedOff(): void
    {
        putenv('USAGE_STATS=');
        Usage::record('article', 'blog');
        self::assertSame([], Usage::totals($this->pdo));
    }

    public function testCountsAggregatePerDayAndIgnoreUnknownInput(): void
    {
        putenv('USAGE_STATS=1');
        Usage::record('article', 'blog');
        Usage::record('article', 'blog');
        Usage::record('feed');
        Usage::record('unbekannt');
        Usage::record('article', 'gibtsnicht');
        self::assertSame([['metric' => 'article', 'area' => 'blog', 'n' => 2], ['metric' => 'feed', 'area' => '', 'n' => 1]], Usage::totals($this->pdo));
        self::assertSame(2, Usage::daily($this->pdo)[0]['n']);
    }

    public function testTableHasNoPersonalColumns(): void
    {
        $cols = $this->pdo->query('SHOW COLUMNS FROM usage_daily')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['day', 'metric', 'area', 'n'], $cols);
    }
}
