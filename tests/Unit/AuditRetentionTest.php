<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Security\AuditRetention;
use PHPUnit\Framework\TestCase;

final class AuditRetentionTest extends TestCase
{
    private ?\PDO $pdo = null;
    private string $file = "";

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM audit_events LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema verfügbar.');
        }
        $this->file = sys_get_temp_dir() . '/audit-' . bin2hex(random_bytes(4)) . '.jsonl';
        $this->pdo->exec("DELETE FROM audit_events WHERE type LIKE 'test.%'");
    }

    protected function tearDown(): void
    {
        $this->pdo?->exec("DELETE FROM audit_events WHERE type LIKE 'test.%'");
        if ($this->file !== "") {
            @unlink($this->file);
        }
    }

    public function testDaysValidation(): void
    {
        foreach ([null, '', '0', '89', 'abc', '-5', '1e3', '999999', 90.0] as $bad) {
            $this->assertNull(AuditRetention::days($bad), (string) json_encode($bad));
        }
        $this->assertSame(90, AuditRetention::days('90'));
        $this->assertSame(365, AuditRetention::days('365'));
    }

    public function testArchiveThenPruneKeepsRecentEventsAndNeverOverwrites(): void
    {
        $ins = $this->pdo->prepare('INSERT INTO audit_events (at_utc, type, outcome, actor_oid) VALUES (?,?,?,?)');
        $ins->execute(['2000-01-01 00:00:00', 'test.old', 'success', 'test-ret']);
        $ins->execute(['2000-01-02 00:00:00', 'test.old', 'denied', 'test-ret']);
        $ins->execute([gmdate('Y-m-d H:i:s'), 'test.new', 'success', 'test-ret']);
        $r = new AuditRetention($this->pdo);
        $this->assertSame(gmdate('Y-m-d H:i:s', time() - 90 * 86400), $r->cutoff(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), 90));
        $cut = '2000-01-03 00:00:00'; // enger Stichtag: berührt keine echten Dev-Ereignisse
        $e = $r->expired($cut);
        $this->assertSame(2, $e['count']);
        $a = $r->archive($e['max_id'], $cut, $this->file);
        $this->assertSame($e['count'], $a['rows']);
        $this->assertSame($a['sha256'], hash_file('sha256', $this->file));
        $this->assertStringContainsString('"type":"test.old"', (string) file_get_contents($this->file));
        $this->assertStringNotContainsString('test.new', (string) file_get_contents($this->file));
        try {
            $r->archive($e['max_id'], $cut, $this->file);
            $this->fail('Archiv überschrieben');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame($e['count'], $r->prune($e['max_id'], $cut));
        $left = $this->pdo->query("SELECT type FROM audit_events WHERE type LIKE 'test.%'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['test.new'], $left);
        $this->assertSame(0, $r->prune(PHP_INT_MAX, '2000-01-01 00:00:00'), 'nichts jünger als der Stichtag wird gelöscht');
    }
}
