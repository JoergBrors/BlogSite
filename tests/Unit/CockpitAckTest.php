<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Connect\CockpitAck;
use BlogSite\{Db, Env, ProtectedRoutes};
use PHPUnit\Framework\TestCase;

/** Cockpit zurücksetzen: quittierter Stand zählt nicht mehr, neue Fehler erscheinen wieder. */
final class CockpitAckTest extends TestCase
{
    private \PDO $pdo;
    private CockpitAck $ack;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM cockpit_acks LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 058.');
        }
        $this->ack = new CockpitAck($this->pdo, fn() => new \DateTimeImmutable('2026-12-29 10:00:00', new \DateTimeZone('UTC')));
        $this->pdo->exec("DELETE FROM cockpit_acks WHERE ack_key = 'outbox_failed:999999'");
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec("DELETE FROM cockpit_acks WHERE ack_key = 'outbox_failed:999999'");
        }
    }

    public function testResetHidesCurrentButShowsNewFailures(): void
    {
        $k = 'outbox_failed:999999';
        $this->assertSame(3, $this->ack->effective($k, 3, $this->ack->all()), 'vor dem Zurücksetzen sichtbar');
        $this->ack->reset([$k => 3], 'oid');
        $this->assertSame(0, $this->ack->effective($k, 3, $this->ack->all()));
        $this->assertSame(2, $this->ack->effective($k, 5, $this->ack->all()), 'neue Fehler zählen wieder');
    }

    public function testBaselineFollowsDownSoLaterFailuresAreNotHidden(): void
    {
        $k = 'outbox_failed:999999';
        $this->ack->reset([$k => 5], 'oid');
        $this->assertSame(0, $this->ack->effective($k, 1, $this->ack->all()), 'Agent hat aufgeräumt');
        $this->assertSame(1, $this->ack->all()[$k]['baseline'], 'Basislinie gesenkt');
        $this->assertSame(1, $this->ack->effective($k, 2, $this->ack->all()), 'ein neuer Fehler ist wieder sichtbar');
    }

    public function testResetRejectsForeignKeys(): void
    {
        $this->assertSame(0, $this->ack->reset(['evil; DROP' => 1, 'x:' => 1], 'oid'));
    }

    public function testResetRouteIsAllowedForPostAndRouted(): void
    {
        $this->assertTrue(ProtectedRoutes::allowsPost('/admin/cockpit/zuruecksetzen'));
        $this->assertStringContainsString("'/admin/cockpit/zuruecksetzen' && \$method === 'POST'", (string) file_get_contents(dirname(__DIR__, 2) . '/src/ProtectedRoutes.php'));
    }
}
