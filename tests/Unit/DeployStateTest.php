<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Connect\ConfigService;
use BlogSite\Db;
use BlogSite\Env;
use PHPUnit\Framework\TestCase;

final class DeployStateTest extends TestCase
{
    public function testUnassignedOrUnknownComponentBlocksRunWithReason(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $pdo = Db::pdo();
            $pdo->query('SELECT 1 FROM workload_assignments LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        $cfg = new ConfigService($pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $r = $cfg->deployState('gibt-es-nicht');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('keiner Runtime', $r['reason']);
    }
}
