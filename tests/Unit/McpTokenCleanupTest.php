<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Mcp\Tokens;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Sammelwiderruf und Bereinigung je OAuth-Client: nur der gewählte Client, aktive Zugänge bleiben bei der Bereinigung, feste Fristen. Synthetische Daten. */
final class McpTokenCleanupTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private const C1 = 'mcpc_tst_cleanup_a';
    private const C2 = 'mcpc_tst_cleanup_b';
    private const OWNER = 'tst-mcp-cleanup';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM mcp_tokens LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        $this->t = new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC'));
        $this->pdo->exec("DELETE FROM mcp_tokens WHERE owner_oid = '" . self::OWNER . "'");
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec("DELETE FROM mcp_tokens WHERE owner_oid = '" . self::OWNER . "'");
        }
    }

    private function tokens(): Tokens
    {
        return new Tokens($this->pdo, fn() => $this->t);
    }

    /** @return int id */
    private function row(string $client, string $state, int $ageDays): int
    {
        $created = $this->t->modify("-{$ageDays} days")->format('Y-m-d H:i:s');
        $rev = $state === 'revoked' ? $created : null;
        $exp = $state === 'active' ? $this->t->modify('+1 hour')->format('Y-m-d H:i:s') : $created;
        $this->pdo->prepare("INSERT INTO mcp_tokens (token_hash, kind, owner_oid, client_id, scopes, label, expires_at, revoked_at, created_at) VALUES (?, 'access', ?, ?, 'articles:read', 'tst', ?, ?, ?)")
            ->execute([hash('sha256', random_bytes(8)), self::OWNER, $client, $exp, $rev, $created]);
        return (int) $this->pdo->lastInsertId();
    }

    public function testCountsAndBulkRevokeAffectOnlyTheChosenClient(): void
    {
        $this->row(self::C1, 'active', 0);
        $this->row(self::C1, 'active', 0);
        $this->row(self::C1, 'revoked', 2);
        $this->row(self::C1, 'expired', 2);
        $other = $this->row(self::C2, 'active', 0);
        $t = $this->tokens();
        self::assertSame(['active' => 2, 'expired' => 1, 'revoked' => 1, 'total' => 4], $t->clientCounts(self::C1));
        self::assertSame(2, $t->revokeActiveOfClient(self::C1), 'nur aktive Zugänge werden widerrufen');
        self::assertSame(['active' => 0, 'expired' => 1, 'revoked' => 3, 'total' => 4], $t->clientCounts(self::C1), 'Abgelaufenes bleibt abgelaufen');
        self::assertSame(0, $t->revokeActiveOfClient(self::C1), 'wiederholt: nichts zu tun');
        self::assertSame(1, $t->clientCounts(self::C2)['active'], 'anderer Client unberührt');
        self::assertNull($this->pdo->query("SELECT revoked_at FROM mcp_tokens WHERE id = $other")->fetchColumn() ?: null);
    }

    public function testPurgeDeletesOnlyOldInactiveRowsOfTheClientAndNeverActiveOnes(): void
    {
        $this->row(self::C1, 'active', 100);      // aktiv, alt angelegt: bleibt
        $this->row(self::C1, 'revoked', 40);      // löschbar ab 30
        $this->row(self::C1, 'expired', 40);      // löschbar ab 30
        $this->row(self::C1, 'revoked', 10);      // jünger als 30
        $this->row(self::C2, 'revoked', 400);     // anderer Client: bleibt
        $t = $this->tokens();
        self::assertSame(2, $t->purgeableCount(self::C1, 30));
        self::assertSame(3, $t->purgeableCount(self::C1, 7));
        self::assertSame(0, $t->purgeableCount(self::C1, 90));
        self::assertSame(2, $t->purgeClient(self::C1, 30));
        self::assertSame(['active' => 1, 'expired' => 0, 'revoked' => 1, 'total' => 2], $t->clientCounts(self::C1));
        self::assertSame(1, $t->clientCounts(self::C2)['total']);
        self::assertSame(0, $t->purgeClient(self::C1, 30), 'idempotent');
    }

    public function testPurgeAcceptsOnlyTheFixedRetentionPeriods(): void
    {
        foreach ([0, 1, 29, -5, 1000] as $bad) {
            try {
                $this->tokens()->purgeClient(self::C1, $bad);
                self::fail("Frist $bad");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        self::assertSame([7, 30, 90, 365], Tokens::PURGE_DAYS);
    }

    public function testPanelRendersCountsAndConfirmedFormsWithoutTokenValues(): void
    {
        $vars = ['csrf' => 'x', 'message' => null, 'ok' => true, 'newToken' => null, 'manage' => true, 'tokens' => [], 'tokenTotal' => 0, 'tokenPage' => 1, 'tokenPer' => 25, 'tf' => ['kind' => '', 'status' => '', 'q' => '', 'client' => self::C1], 'tab' => 'tokens', 'tools' => [], 'clients' => [], 'groups' => [], 'jobs' => [], 'counts' => [], 'canWrite' => true, 'base' => 'https://b.example', 'effective' => [], 'components' => [], 'profiles' => \BlogSite\Mcp\Profiles::all(), 'personalScopes' => [], 'setupDue' => false, 'canEngineering' => false, 'identity' => null, 'checks' => [], 'runtime' => null,
            'clientPanel' => ['id' => self::C1, 'name' => 'Test-Client', 'counts' => ['active' => 2, 'expired' => 1, 'revoked' => 1, 'total' => 4], 'purgeable' => [7 => 3, 30 => 2, 90 => 0, 365 => 0]]];
        $h = \BlogSite\View::render('mcp-plattform', $vars);
        self::assertStringContainsString('Sammelaktionen für Test-Client', $h);
        self::assertStringContainsString('token-client-widerruf', $h);
        self::assertStringContainsString('token-client-bereinigen', $h);
        self::assertSame(2, preg_match_all('/name="confirm" value="1" required/', $h));
        self::assertStringContainsString('30 Tage (2 Einträge)', $h);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $h);
    }
}
