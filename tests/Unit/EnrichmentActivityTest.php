<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\CatalogRepository;
use PHPUnit\Framework\TestCase;

final class EnrichmentActivityTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testStates(): void
    {
        $base = ['runs' => 5, 'runs24' => 3, 'failing' => 0, 'next_at' => null, 'running' => [], 'queued' => null];
        $run = [['source' => 'feed', 'since' => '2026-12-29 01:00:00', 'runtime' => 'srv']];
        self::assertSame('off', CatalogRepository::stateOf(false, $base, [], self::NOW)[2]);
        self::assertSame('waiting', CatalogRepository::stateOf(true, null, [], self::NOW)[2]);
        self::assertSame('running', CatalogRepository::stateOf(true, ['running' => $run] + $base, [], self::NOW)[2]);
        self::assertSame('queued', CatalogRepository::stateOf(true, ['queued' => ['state' => 'pending', 'since' => '2026-12-29 01:00:00']] + $base, [], self::NOW)[2]);
        self::assertSame('offline', CatalogRepository::stateOf(true, $base, [['name' => 'strato-srv']], self::NOW)[2]);
        self::assertSame('error', CatalogRepository::stateOf(true, ['failing' => 2] + $base, [], self::NOW)[2]);
        self::assertSame('overdue', CatalogRepository::stateOf(true, ['next_at' => gmdate('Y-m-d H:i:s', self::NOW - 1800)] + $base, [], self::NOW)[2]);
        self::assertSame('idle', CatalogRepository::stateOf(true, ['runs24' => 0] + $base, [], self::NOW)[2]);
        self::assertSame('ok', CatalogRepository::stateOf(true, ['next_at' => gmdate('Y-m-d H:i:s', self::NOW + 600)] + $base, [], self::NOW)[2]);
    }

    public function testRunningWinsOverOffline(): void
    {
        $ps = ['runs' => 1, 'runs24' => 1, 'failing' => 0, 'next_at' => null, 'queued' => null, 'running' => [['source' => 'a', 'since' => '2026-12-29 01:00:00', 'runtime' => 'r']]];
        self::assertSame('läuft gerade', CatalogRepository::stateOf(true, $ps, [['name' => 'x']], self::NOW)[0]);
    }
}
