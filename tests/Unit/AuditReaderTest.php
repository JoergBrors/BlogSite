<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Security\{AuditLog, AuditReader};
use PHPUnit\Framework\TestCase;

final class AuditReaderTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM audit_events LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema verfügbar.');
        }
        $this->pdo->exec("DELETE FROM audit_events WHERE type LIKE 'test.%'");
    }

    protected function tearDown(): void
    {
        $this->pdo?->exec("DELETE FROM audit_events WHERE type LIKE 'test.%'");
    }

    public function testFiltersPagingAndInjectionSafety(): void
    {
        $log = new AuditLog($this->pdo, 'abcd');
        for ($i = 0; $i < 55; $i++) {
            $log->log('test.page', 'success', 'test-aud-1', (string) $i);
        }
        $log->log('test.deny', 'denied', 'test-aud-2', null, 'no_role');
        $r = new AuditReader($this->pdo);
        $p1 = $r->search(['type' => 'test.page']);
        $this->assertCount(AuditReader::PAGE, $p1['rows']);
        $this->assertNotNull($p1['next']);
        $p2 = $r->search(['type' => 'test.page'], $p1['next']);
        $this->assertCount(5, $p2['rows']);
        $this->assertNull($p2['next']);
        $this->assertCount(1, $r->search(['outcome' => 'denied', 'actor' => 'test-aud-2'])['rows']);
        $this->assertCount(0, $r->search(['actor' => 'test-aud-2', 'outcome' => 'success'])['rows']);
        // Jokerzeichen und SQL-Fragmente im Filter wirken nicht als Muster
        $this->assertCount(0, $r->search(['type' => 'test.%'])['rows']);
        $this->assertCount(0, $r->search(['type' => "x' OR '1'='1"])['rows']); // ungültiges Muster wird ignoriert, nicht ausgeführt
        $this->assertCount(AuditReader::PAGE, $r->search(['type' => 'test.page', 'from' => '2000-01-01', 'to' => '2999-12-31'])['rows']);
        $this->assertCount(0, $r->search(['type' => 'test.', 'to' => '2000-01-01'])['rows']);
        $this->assertSame(['test-aud-2', 'denied'], [$r->search(['type' => 'test.deny'])['rows'][0]['actor_oid'], $r->search(['type' => 'test.deny'])['rows'][0]['outcome']]);
        $s = $r->summary(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), 500); // große Grenze: die Dev-Datenbank enthält viele andere Ereignisarten
        $this->assertContains('test.deny', array_column($s, 'type'));
    }

    public function testCsvCellNeutralizesFormulasAndExportFollowsFilter(): void
    {
        foreach (['=1+1', '+SUM(A1)', '-2', '@x', "\tx", "\rx"] as $evil) {
            $this->assertSame("'" . $evil, AuditReader::csvCell($evil));
        }
        $this->assertSame('', AuditReader::csvCell(null));
        $this->assertSame('ok-1', AuditReader::csvCell('ok-1'));
        $log = new AuditLog($this->pdo, 'abcd');
        $log->log('test.csv', 'denied', 'test-aud-3', '=cmd', 'no_role');
        $log->log('test.csv', 'success', 'test-aud-3');
        $rows = iterator_to_array((new AuditReader($this->pdo))->export(['type' => 'test.csv', 'outcome' => 'denied']), false);
        $this->assertCount(1, $rows);
        $this->assertSame('=cmd', $rows[0]['object_id']);
    }
}
