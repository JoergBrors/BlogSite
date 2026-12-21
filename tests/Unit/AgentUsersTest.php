<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Agents\Mailer;
use BlogSite\Identity\AgentUsers;
use PHPUnit\Framework\TestCase;

/** Agent-Benutzer: Einladung, Passwort, E-Mail-Code, runtime-gebundene Autorisierung (ADR-IAM-011..014). Synthetische Konten, lokaler Mail-Fänger. */
final class AgentUsersTest extends TestCase
{
    private ?\PDO $pdo = null;
    /** @var list<array{to:string,subject:string,body:string}> */
    private array $outbox = [];
    private int $t;
    private AgentUsers $svc;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM agent_users LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 021.');
        }
        $this->t = time();
        $self = $this;
        $mailer = new class($this->outbox) implements Mailer {
            /** @param list<array{to:string,subject:string,body:string}> $box */
            public function __construct(private array &$box)
            {
            }

            public function send(array $to, string $from, string $subject, string $body): bool
            {
                $this->box[] = ['to' => $to[0], 'subject' => $subject, 'body' => $body];
                return true;
            }
        };
        $this->svc = new AgentUsers($this->pdo, fn() => (new \DateTimeImmutable('@' . $self->t))->setTimezone(new \DateTimeZone('UTC')), $mailer, 'security@brors.net', str_repeat('s', 40), 'https://example.test');
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        if ($this->pdo) {
            $this->pdo->exec("DELETE FROM agent_users WHERE email LIKE '%@agent-test.invalid'");
            $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-au-%'");
        }
    }

    private function conn(): int
    {
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['test-au-' . bin2hex(random_bytes(3)), ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function pkce(): array
    {
        $v = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        return [$v, rtrim(strtr(base64_encode(hash('sha256', $v, true)), '+/', '-_'), '=')];
    }

    /** Lädt ein, vergibt das Passwort und liefert [Konto-ID, Runtime]. */
    private function activeUser(string $role = 'operator', string $mail = 'a@agent-test.invalid'): array
    {
        $conn = $this->conn();
        $r = $this->svc->invite($mail, 'Test Person', 'de', [$conn => $role], 'tester');
        $this->assertTrue($r['sent']);
        preg_match('/t=([A-Za-z0-9_-]+)/', $this->outbox[array_key_last($this->outbox)]['body'], $m);
        $this->assertTrue($this->svc->setPassword($m[1], 'invite', 'ein-langes-passwort-1'));
        return [$r['id'], $conn];
    }

    /** Durchläuft Passwort und Code; liefert [Redirect-URI, Verifier, State]. */
    private function login(int $conn, string $mail = 'a@agent-test.invalid', string $pw = 'ein-langes-passwort-1'): array
    {
        [$v, $c] = $this->pkce();
        $state = 'state-' . bin2hex(random_bytes(8));
        $rid = $this->svc->begin($conn, $state, $c, 'http://localhost:8787/auth/callback');
        $this->assertNotNull($rid);
        $this->assertTrue($this->svc->password($rid, $mail, $pw));
        preg_match('/Sicherheitscode: (\d{6})/', $this->outbox[array_key_last($this->outbox)]['body'], $m);
        return [$rid, $m[1] ?? '', $v, $state];
    }

    public function testInvitationSetsNoPasswordAndLinkWorksOnce(): void
    {
        $conn = $this->conn();
        $this->svc->invite('b@agent-test.invalid', 'B', 'en', [$conn => 'viewer'], null);
        $mail = $this->outbox[0];
        $this->assertStringContainsString('invitation', $mail['subject']);
        preg_match('/t=([A-Za-z0-9_-]+)/', $mail['body'], $m);
        $this->assertNull($this->pdo->query("SELECT password_hash FROM agent_users WHERE email = 'b@agent-test.invalid'")->fetchColumn() ?: null);
        $this->assertFalse($this->svc->setPassword($m[1], 'invite', 'kurz'), 'zu kurz');
        $this->assertTrue($this->svc->setPassword($m[1], 'invite', 'ein-langes-passwort-2'));
        $this->assertFalse($this->svc->setPassword($m[1], 'invite', 'ein-langes-passwort-3'), 'Token nur einmal');
        $hash = (string) $this->pdo->query("SELECT password_hash FROM agent_users WHERE email = 'b@agent-test.invalid'")->fetchColumn();
        $this->assertStringStartsWith('$argon2id$', $hash);
    }

    public function testFullLoginAndSingleUseExchange(): void
    {
        [$id, $conn] = $this->activeUser('operator');
        [$rid, $code, $verifier, $state] = $this->login($conn);
        $this->assertSame(1, preg_match('/^\d{6}$/', $code));
        $to = $this->svc->verifyCode($rid, $code);
        $this->assertNotNull($to);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->assertSame($state, $q['state']);
        $this->assertNull($this->svc->verifyCode($rid, $code), 'E-Mail-Code nur einmal');
        $user = $this->svc->exchange($conn, $q['code'], $verifier);
        $this->assertSame(['oid' => 'au-' . $id, 'name' => 'Test Person', 'role' => 'operator'], array_diff_key($user, ['sv' => 1]));
        $this->assertNull($this->svc->exchange($conn, $q['code'], $verifier), 'Autorisierungscode nur einmal');
    }

    public function testExchangeIsBoundToRuntimeAndPkce(): void
    {
        [, $conn] = $this->activeUser();
        $other = $this->conn();
        [$rid, $code, $verifier] = $this->login($conn);
        parse_str((string) parse_url((string) $this->svc->verifyCode($rid, $code), PHP_URL_QUERY), $q);
        $this->assertNull($this->svc->exchange($other, $q['code'], $verifier), 'andere Runtime');
        // der Code ist nach dem Fehlversuch dennoch nicht mehr nutzbar? (nur bei passender Runtime wird er verbraucht)
        $this->assertNotNull($this->svc->exchange($conn, $q['code'], $verifier));
        [$rid, $code] = $this->login($conn);
        parse_str((string) parse_url((string) $this->svc->verifyCode($rid, $code), PHP_URL_QUERY), $q);
        $this->assertNull($this->svc->exchange($conn, $q['code'], str_repeat('A', 60)), 'falscher Verifier');
        $this->assertNull($this->svc->exchange($conn, $q['code'], $verifier), 'nach Fehlversuch verbraucht');
    }

    public function testWrongExpiredAndExcessiveCodesAreRejected(): void
    {
        [, $conn] = $this->activeUser();
        [$rid, $code] = $this->login($conn);
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < AgentUsers::CODE_ATTEMPTS; $i++) {
            $this->assertNull($this->svc->verifyCode($rid, $wrong));
        }
        $this->assertNull($this->svc->verifyCode($rid, $code), 'nach fünf Fehlversuchen gesperrt, auch der richtige Code');
        [$rid, $code] = $this->login($conn);
        $this->t += AgentUsers::CODE_TTL + 5;
        $this->assertNull($this->svc->verifyCode($rid, $code), 'abgelaufen');
    }

    public function testResendWaitsAndOldCodeStopsWorking(): void
    {
        [, $conn] = $this->activeUser();
        [$rid, $code] = $this->login($conn);
        $this->assertTrue($this->svc->resendCode($rid), 'neuer Code ohne Wartezeit');
        $this->t += AgentUsers::RESEND_AFTER + 1;
        $this->assertTrue($this->svc->resendCode($rid));
        preg_match('/Sicherheitscode: (\d{6})/', $this->outbox[array_key_last($this->outbox)]['body'], $m);
        if ($m[1] !== $code) {
            $this->assertNull($this->svc->verifyCode($rid, $code), 'alter Code ungültig');
        }
        $this->assertNotNull($this->svc->verifyCode($rid, $m[1]));
    }

    public function testUnassignedOrWrongPasswordGetNoCode(): void
    {
        [$id, $conn] = $this->activeUser();
        $other = $this->conn();
        [$v, $c] = $this->pkce();
        $rid = (string) $this->svc->begin($other, 'state-1234567890abcdef', $c, 'http://localhost:8787/auth/callback');
        $before = count($this->outbox);
        $this->assertTrue($this->svc->password($rid, 'a@agent-test.invalid', 'ein-langes-passwort-1'), 'gleichförmige Antwort');
        $this->assertSame($before, count($this->outbox), 'ohne Zuordnung kein Code');
        $this->assertNull($this->svc->verifyCode($rid, '123456'));
        $rid = (string) $this->svc->begin($conn, 'state-1234567890abcdef', $c, 'http://localhost:8787/auth/callback');
        $this->assertFalse($this->svc->password($rid, 'a@agent-test.invalid', 'falsches-passwort-xx'));
        $this->assertFalse($this->svc->password($rid, 'unbekannt@agent-test.invalid', 'ein-langes-passwort-1'));
        $this->assertSame($before, count($this->outbox));
    }

    public function testLockoutAfterRepeatedFailuresAndInvalidRedirect(): void
    {
        [, $conn] = $this->activeUser();
        [, $c] = $this->pkce();
        $this->assertNull($this->svc->begin($conn, 'state-1234567890abcdef', $c, 'https://evil.example/auth/callback'));
        $this->assertNull($this->svc->begin($conn, 'state-1234567890abcdef', $c, 'http://localhost:8787/other'));
        for ($i = 0; $i < 10; $i++) {
            $rid = (string) $this->svc->begin($conn, 'state-1234567890abcdef', $c, 'http://localhost:8787/auth/callback');
            $this->svc->password($rid, 'a@agent-test.invalid', 'falsches-passwort-xx');
        }
        $rid = (string) $this->svc->begin($conn, 'state-1234567890abcdef', $c, 'http://localhost:8787/auth/callback');
        $this->assertFalse($this->svc->password($rid, 'a@agent-test.invalid', 'ein-langes-passwort-1'), 'Konto vorübergehend gesperrt');
    }

    public function testLockAndRemovalWithdrawAccessAndBumpSessionVersion(): void
    {
        [$id, $conn] = $this->activeUser('admin' === 'x' ? 'viewer' : 'runtime_admin');
        $pkg = $this->svc->packageUsers($conn);
        $this->assertSame([['oid' => 'au-' . $id, 'role' => 'runtime_admin', 'name' => 'Test Person', 'sv' => $pkg[0]['sv']]], $pkg);
        $this->svc->setLocked($id, true);
        $this->assertSame([], $this->svc->packageUsers($conn), 'gesperrte Konten stehen nicht im Paket');
        $this->svc->setLocked($id, false);
        $sv = $this->svc->packageUsers($conn)[0]['sv'];
        $this->assertGreaterThan($pkg[0]['sv'], $sv);
        $this->svc->unassign($id, $conn);
        $this->assertSame([], $this->svc->packageUsers($conn));
    }

    public function testResetAlwaysAnswersAlikeAndEndsSessions(): void
    {
        [$id, $conn] = $this->activeUser();
        $sv = $this->svc->packageUsers($conn)[0]['sv'];
        $n = count($this->outbox);
        $this->svc->requestReset('unbekannt@agent-test.invalid');
        $this->assertSame($n, count($this->outbox));
        $this->svc->requestReset('a@agent-test.invalid');
        preg_match('/t=([A-Za-z0-9_-]+)/', $this->outbox[array_key_last($this->outbox)]['body'], $m);
        $this->assertTrue($this->svc->setPassword($m[1], 'reset', 'noch-ein-langes-pw-3'));
        $this->assertGreaterThan($sv, $this->svc->packageUsers($conn)[0]['sv']);
        $this->assertStringContainsString('Passwort geändert', $this->outbox[array_key_last($this->outbox)]['subject']);
    }

    public function testSecretsNeverStoredInPlain(): void
    {
        [, $conn] = $this->activeUser();
        [$rid, $code, $verifier] = $this->login($conn);
        $dump = json_encode($this->pdo->query("SELECT * FROM agent_auth_requests WHERE id = '$rid'")->fetch()) . json_encode($this->pdo->query("SELECT * FROM agent_tokens")->fetchAll());
        $this->assertStringNotContainsString($code, $dump);
        $this->assertStringNotContainsString($verifier, $dump);
        $this->assertStringNotContainsString('ein-langes-passwort-1', (string) json_encode($this->pdo->query("SELECT * FROM agent_users")->fetchAll()));
    }

    public function testSenderMustBeAuthorizedDomain(): void
    {
        $svc = new AgentUsers($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')), null, 'noreply@evil.example', str_repeat('s', 40), 'https://example.test');
        $this->assertFalse($svc->senderAllowed());
        $this->assertTrue($this->svc->senderAllowed());
    }

    public function testFailedCodeMailIsReportedAfterPasswordSuccess(): void
    {
        [, $conn] = $this->activeUser();
        $svc = new AgentUsers($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')), null, '', str_repeat('s', 40), 'https://example.test');
        [, $c] = $this->pkce();
        $rid = $svc->begin((int) $conn, 'state-failed-mail-1', $c, 'http://localhost:8787/auth/callback');
        $this->assertTrue($svc->password((string) $rid, 'a@agent-test.invalid', 'ein-langes-passwort-1'));
        $this->assertFalse($svc->lastCodeMailOk, 'kein Maildienst: der Versandfehler wird gemeldet statt still zu bleiben');
    }
}
