<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Security\AuditArchive;
use PHPUnit\Framework\TestCase;

final class AuditArchiveTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/audit-arch-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function make(string $name, array $times, bool $sidecar = true): string
    {
        $p = $this->dir . '/' . $name;
        $lines = '';
        foreach ($times as $i => $t) {
            $lines .= json_encode(['id' => $i + 1, 'at_utc' => $t, 'type' => 'x', 'outcome' => 'success', 'actor_oid' => null, 'object_id' => null, 'ip_hash' => null, 'detail' => null]) . "\n";
        }
        file_put_contents($p, $lines);
        if ($sidecar) {
            file_put_contents($p . '.sha256', hash('sha256', $lines) . '  ' . $name . "\n");
        }
        return $p;
    }

    public function testDaysValidation(): void
    {
        foreach ([null, '', '90', '364', 'x', '-1', '1e3'] as $bad) {
            $this->assertNull(AuditArchive::days($bad));
        }
        $this->assertSame(365, AuditArchive::days('365'));
    }

    public function testVerifyDetectsTamperingMissingSidecarAndBadRows(): void
    {
        $p = $this->make('a.jsonl', ['2020-01-01 00:00:00', '2020-02-01 00:00:00']);
        $r = AuditArchive::verify($p);
        $this->assertTrue($r['ok']);
        $this->assertSame([2, '2020-01-01 00:00:00', '2020-02-01 00:00:00'], [$r['rows'], $r['oldest'], $r['newest']]);
        file_put_contents($p, str_replace('2020-02-01', '2021-02-01', (string) file_get_contents($p)));
        $this->assertStringContainsString('Prüfsumme', (string) AuditArchive::verify($p)['error']);
        $this->assertFalse(AuditArchive::verify($this->make('b.jsonl', ['2020-01-01 00:00:00'], false))['ok']);
        $q = $this->dir . '/c.jsonl';
        file_put_contents($q, "kein json\n");
        file_put_contents($q . '.sha256', hash_file('sha256', $q) . "\n");
        $this->assertStringContainsString('ungültig', (string) AuditArchive::verify($q)['error']);
        $this->assertFalse(AuditArchive::verify($this->dir . '/fehlt.jsonl')['ok']);
    }

    public function testPurgeDeletesOnlyExpiredVerifiedArchives(): void
    {
        $now = new \DateTimeImmutable('2026-12-18 00:00:00', new \DateTimeZone('UTC'));
        $old = $this->make('old.jsonl', ['2020-01-01 00:00:00']);
        $this->make('recent.jsonl', ['2026-06-01 00:00:00']);
        $broken = $this->make('broken-old.jsonl', ['2020-01-01 00:00:00']);
        file_put_contents($broken, 'manipuliert');
        file_put_contents($this->dir . '/notiz.txt', 'bleibt');
        $scan = array_column(AuditArchive::scan($this->dir, $now, 365), 'expired', 'file');
        $this->assertSame(['broken-old.jsonl' => false, 'old.jsonl' => true, 'recent.jsonl' => false], $scan);
        $this->assertSame(['old.jsonl'], AuditArchive::purge($this->dir, $now, 365));
        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($old . '.sha256');
        $this->assertFileExists($this->dir . '/recent.jsonl');
        $this->assertFileExists($broken, 'beschädigte Archive werden nie gelöscht');
        $this->assertFileExists($this->dir . '/notiz.txt');
        $this->assertSame([], AuditArchive::purge($this->dir, $now, 3650), 'weiter zurückliegende Frist löscht nichts Jüngeres');
    }
}
