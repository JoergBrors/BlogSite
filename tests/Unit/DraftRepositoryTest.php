<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Editorial\{DraftRejected, DraftRepository};
use PDO;
use PHPUnit\Framework\TestCase;

/** Integrationstest gegen die Dev-Datenbank; wird übersprungen, wenn keine Verbindung möglich ist. Räumt eigene Zeilen auf. */
final class DraftRepositoryTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $oid;
    private string $other;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM drafts LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema verfügbar.');
        }
        $this->oid = 'test-' . bin2hex(random_bytes(6));
        $this->other = 'test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->pdo?->prepare('DELETE FROM drafts WHERE author_oid IN (?, ?)')->execute([$this->oid, $this->other]);
    }

    private function age(string $tail = 'x'): string
    {
        return "age-encryption.org/v1\n" . str_repeat('A', 40) . $tail;
    }

    public function testRejectsPlaintextArmorAndOversize(): void
    {
        $r = new DraftRepository($this->pdo);
        foreach (['# Klartext Markdown, lang genug um die Mindestlänge zu überschreiten ....', "-----BEGIN AGE ENCRYPTED FILE-----\n" . str_repeat('A', 60), ''] as $bad) {
            try {
                $r->save($this->oid, null, $bad);
                $this->fail('muss abgelehnt werden');
            } catch (DraftRejected) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(DraftRejected::class);
        $r->save($this->oid, null, $this->age(str_repeat('B', DraftRepository::MAX_BYTES)));
    }

    public function testCreateUpdateVersioningAndOwnership(): void
    {
        $r = new DraftRepository($this->pdo);
        $a = $r->save($this->oid, null, $this->age('1'));
        $this->assertTrue($a['created']);
        $this->assertSame(1, $a['version']);
        $this->assertTrue(DraftRepository::validId($a['id']));
        $b = $r->save($this->oid, $a['id'], $this->age('2'));
        $this->assertFalse($b['created']);
        $this->assertSame(2, $b['version']);
        $this->assertSame($this->age('2'), $r->find($a['id'], $this->oid)['ciphertext']);
        // Fremder Autor: keine Sicht, kein Überschreiben, kein Löschen
        $this->assertNull($r->find($a['id'], $this->other));
        $this->assertFalse($r->delete($a['id'], $this->other));
        try {
            $r->save($this->other, $a['id'], $this->age('3'));
            $this->fail('fremde ID darf nicht überschrieben werden');
        } catch (DraftRejected) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame($this->age('2'), $r->find($a['id'], $this->oid)['ciphertext']);
        $this->assertCount(0, $r->listFor($this->other));
    }

    public function testNonDraftStatusCannotBeOverwrittenOrDeleted(): void
    {
        $r = new DraftRepository($this->pdo);
        $a = $r->save($this->oid, null, $this->age());
        $this->pdo->prepare("UPDATE drafts SET status='IN_REVIEW' WHERE id=?")->execute([$a['id']]);
        $this->assertFalse($r->delete($a['id'], $this->oid));
        $this->expectException(DraftRejected::class);
        $r->save($this->oid, $a['id'], $this->age('neu'));
    }

    public function testInvalidIdsAreIgnored(): void
    {
        $r = new DraftRepository($this->pdo);
        $this->assertNull($r->find("x' OR '1'='1", $this->oid));
        $this->assertFalse($r->delete('../etc', $this->oid));
        $this->assertFalse(DraftRepository::validId('abc'));
    }
}
