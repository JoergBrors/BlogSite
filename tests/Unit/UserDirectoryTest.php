<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Auth\{Authorization as A, Identity, UserDirectory};
use PHPUnit\Framework\TestCase;

final class UserDirectoryTest extends TestCase
{
    private ?\PDO $pdo = null;
    private \DateTimeImmutable $t;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM known_users LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema (Migration 009) verfügbar.');
        }
        $this->pdo->exec("DELETE FROM known_users WHERE oid LIKE 'test-ud-%'");
        $this->t = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    protected function tearDown(): void
    {
        $this->pdo?->exec("DELETE FROM known_users WHERE oid LIKE 'test-ud-%'");
    }

    private function find(UserDirectory $d, string $oid): ?array
    {
        foreach ($d->list(null, 1000) as $u) {
            if ($u['oid'] === $oid) {
                return $u;
            }
        }
        return null;
    }

    public function testTouchStoresOnlyOidAndKnownRolesAndUpdatesSnapshot(): void
    {
        $d = new UserDirectory($this->pdo, fn() => $this->t);
        $d->touch(new Identity('t', 'test-ud-1', 'Max Mustermann', [A::EDITOR, 'Evil.Role']));
        $u = $this->find($d, 'test-ud-1');
        $this->assertSame([A::EDITOR], $u['roles']);
        $this->assertSame(1, $u['logins']);
        $cols = $this->pdo->query("SHOW COLUMNS FROM known_users")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['oid', 'roles', 'first_seen', 'last_login', 'logins'], $cols, 'keine Namens- oder Adressspalte');
        $this->assertStringNotContainsString('Mustermann', (string) json_encode($this->pdo->query("SELECT * FROM known_users WHERE oid = 'test-ud-1'")->fetch()));
        $d->touch(new Identity('t', 'test-ud-1', 'Max', [A::AUTHOR]));
        $u = $this->find($d, 'test-ud-1');
        $this->assertSame([A::AUTHOR], $u['roles'], 'Rollenentzug wird bei der nächsten Anmeldung sichtbar');
        $this->assertSame(2, $u['logins']);
    }

    public function testConflictStaleAndRoleFilter(): void
    {
        $d = new UserDirectory($this->pdo, fn() => $this->t);
        $d->touch(new Identity('t', 'test-ud-c', 'x', [A::AUTHOR, A::PUBLISHER]));
        $d->touch(new Identity('t', 'test-ud-ok', 'x', [A::EDITOR]));
        $d->touch(new Identity('t', 'test-ud-adm', 'x', [A::ADMIN]));
        $this->pdo->exec("UPDATE known_users SET last_login = '2000-01-01 00:00:00' WHERE oid = 'test-ud-ok'");
        $this->assertTrue($this->find($d, 'test-ud-c')['conflict']);
        $this->assertFalse($this->find($d, 'test-ud-ok')['conflict']);
        $this->assertFalse($this->find($d, 'test-ud-adm')['conflict'], 'Admin allein ist kein Konflikt');
        $this->assertTrue($this->find($d, 'test-ud-ok')['stale']);
        $this->assertFalse($this->find($d, 'test-ud-c')['stale']);
        $only = array_column($d->list(A::PUBLISHER, 1000), 'oid');
        $this->assertContains('test-ud-c', $only);
        $this->assertNotContains('test-ud-ok', $only);
    }
}
