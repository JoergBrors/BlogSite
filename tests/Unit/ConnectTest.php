<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Agents\{AgentApi, JobQueue, MachineTokenVerifier, Registry, Scheduler};
use BlogSite\Connect\{Certificates, ConnectService, ConnectVerifier, HttpSignature};
use BlogSite\Security\{AuditLog, RateLimiter};
use PHPUnit\Framework\TestCase;

/** BlogSite Connect: Pairing, RFC-9421-Signaturen, Replay, Widerruf, Erneuerung (ADR-CONNECT-002/003/006). Synthetische Schlüssel. */
final class ConnectTest extends TestCase
{
    private ?\PDO $pdo = null;
    private int $t;
    private ConnectService $svc;
    private ConnectVerifier $ver;
    private const URI = 'https://blog.example/api/connect/status';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM connect_connections LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 013.');
        }
        $this->t = time();
        $now = fn() => (new \DateTimeImmutable('@' . $this->t))->setTimezone(new \DateTimeZone('UTC'));
        $this->svc = new ConnectService($this->pdo, $now);
        $this->ver = new ConnectVerifier($this->pdo, $now, new AuditLog($this->pdo), new RateLimiter($this->pdo, 'test-secret'));
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        $this->pdo?->exec("DELETE FROM connect_connections WHERE name LIKE 'test-%'");
    }

    /** @return array{key:string,cert:string,fp:string} */
    private function identity(int $days = 365, string $type = 'ec'): array
    {
        $cnf = getenv('OPENSSL_CONF') ?: null;
        $opt = $cnf ? ['config' => $cnf] : [];
        $key = $type === 'ec'
            ? openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC] + $opt)
            : openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + $opt);
        $csr = openssl_csr_new(['commonName' => 'test-component'], $key, $opt);
        $x = openssl_csr_sign($csr, null, $key, $days, $opt);
        openssl_x509_export($x, $cert);
        openssl_pkey_export($key, $priv, null, $opt);
        $info = Certificates::inspect($cert);
        return ['key' => $priv, 'cert' => $cert, 'fp' => $info['fingerprint'] ?? ''];
    }

    private function proof(string $code, array $id, ?int $created = null): string
    {
        $created ??= $this->t;
        $base = "blogsite-connect-pair-v1\n" . ConnectService::hashCode($code) . "\n" . $id['fp'] . "\n" . $created;
        openssl_sign($base, $der, openssl_pkey_get_private($id['key']), OPENSSL_ALGO_SHA256);
        return base64_encode(HttpSignature::derToRaw($der));
    }

    /** @return array{0:array<string,mixed>,1:int,2:array{key:string,cert:string,fp:string}} Verbindung nach erfolgreicher Kopplung (pending) */
    private function paired(string $scopes = 'agent.claim,agent.result'): array
    {
        $b = $this->svc->begin('test-' . bin2hex(random_bytes(3)), 'docker', explode(',', $scopes), 'admin-oid');
        $id = $this->identity();
        $r = $this->svc->pair($b['code'], $id['cert'], $this->proof($b['code'], $id), $this->t);
        $this->assertNotNull($r);
        return [$r, $b['id'], $id];
    }

    private function signed(array $id, string $method = 'GET', string $uri = self::URI, string $body = '', ?int $created = null, ?string $nonce = null): array
    {
        $h = HttpSignature::sign($method, $uri, $body, 'application/json', $id['key'], $id['fp'], $created ?? $this->t, $nonce ?? bin2hex(random_bytes(12)));
        return ['method' => $method, 'uri' => $uri, 'body' => $body, 'headers' => array_change_key_case($h + ['Content-Type' => 'application/json'])];
    }

    public function testSignatureRoundTripAndTampering(): void
    {
        $id = $this->identity();
        $req = $this->signed($id, 'POST', 'https://x.example/a?b=1', '{"a":1}');
        $sig = HttpSignature::parse($req['headers']['signature-input'], $req['headers']['signature']);
        $this->assertNotNull($sig);
        $info = Certificates::inspect($id['cert']);
        $base = HttpSignature::base($sig['components'], $sig['paramLine'], $req);
        $this->assertTrue(HttpSignature::verifyRaw($base, $sig['signature'], $info['publicPem']));
        $bad = $req;
        $bad['uri'] = 'https://x.example/a?b=2';
        $this->assertFalse(HttpSignature::verifyRaw(HttpSignature::base($sig['components'], $sig['paramLine'], $bad), $sig['signature'], $info['publicPem']), 'Ziel gebunden');
        $bad = $req;
        $bad['method'] = 'GET';
        $this->assertFalse(HttpSignature::verifyRaw(HttpSignature::base($sig['components'], $sig['paramLine'], $bad), $sig['signature'], $info['publicPem']), 'Methode gebunden');
        $this->assertNull(HttpSignature::parse('sig1=("@method" "x-evil");created=1', $req['headers']['signature']), 'unbekannte Komponente');
        $this->assertNull(HttpSignature::parse($req['headers']['signature-input'], 'sig1=:AAAA:'), 'falsche Signaturlänge');
    }

    public function testPairingIsOneTimeAndStoresOnlyPublicData(): void
    {
        [$r, $cid, $id] = $this->paired();
        $this->assertSame('pending', $r['status']);
        $this->assertSame($id['fp'], $r['fingerprint']);
        $b = $this->svc->begin('test-x', 'docker', [], 'a');
        $hash = $this->pdo->query('SELECT code_hash FROM connect_pairing WHERE connection_id = ' . (int) $b['id'])->fetchColumn();
        $this->assertSame(64, strlen($hash));
        $this->assertStringNotContainsString(ConnectService::normalize($b['code']), (string) $hash);
        $other = $this->identity();
        $this->assertNotNull($this->svc->pair($b['code'], $other['cert'], $this->proof($b['code'], $other), $this->t));
        $third = $this->identity();
        $this->assertNull($this->svc->pair($b['code'], $third['cert'], $this->proof($b['code'], $third), $this->t), 'Code nur einmal verwendbar');
        $dump = json_encode($this->pdo->query('SELECT * FROM connect_certs')->fetchAll());
        $this->assertStringNotContainsString('PRIVATE KEY', $dump);
    }

    public function testPairingRejectsWrongProofExpiredCodeBadCertAndForeignKey(): void
    {
        $b = $this->svc->begin('test-p', 'docker', [], 'a');
        $id = $this->identity();
        $this->assertNull($this->svc->pair($b['code'], $id['cert'], $this->proof('AAAA-AAAA-AAAA-AAAA-AAAA-AAAA-AA', $id), $this->t), 'Beweis für anderen Code');
        $foreign = $this->identity();
        $this->assertNull($this->svc->pair($b['code'], $id['cert'], $this->proof($b['code'], $foreign), $this->t), 'Beweis mit fremdem Schlüssel');
        $this->assertNull($this->svc->pair($b['code'], $this->identity(365, 'rsa')['cert'], 'x', $this->t), 'RSA nicht erlaubt');
        $long = $this->identity(900);
        $this->assertNull($this->svc->pair($b['code'], $long['cert'], $this->proof($b['code'], $long), $this->t), 'Gültigkeit über 400 Tage');
        $this->t += ConnectService::CODE_TTL + 5;
        $late = $this->identity();
        $this->assertNull($this->svc->pair($b['code'], $late['cert'], $this->proof($b['code'], $late, $this->t), $this->t), 'Code abgelaufen');
    }

    public function testPendingConnectionNeedsConfirmationBeforeApiUse(): void
    {
        [, $cid, $id] = $this->paired();
        $this->assertNull($this->ver->authenticate($this->signed($id)), 'pending ist nicht aktiv');
        $this->assertNotNull($this->ver->authenticate($this->signed($id), true), 'Status-Abfrage im Zustand pending erlaubt');
        $this->assertTrue($this->svc->confirm($cid));
        $this->assertSame('connect:' . $cid, $this->ver->authenticate($this->signed($id))['oid']);
    }

    public function testReplayTamperingStaleAndUnknownKeyAreRejected(): void
    {
        [, $cid, $id] = $this->paired();
        $this->svc->confirm($cid);
        $req = $this->signed($id, 'POST', 'https://blog.example/api/agent/jobs/claim', '{}');
        $this->assertNotNull($this->ver->authenticate($req));
        $this->assertNull($this->ver->authenticate($req), 'gleiche Nonce wird abgelehnt');
        $t = $this->signed($id, 'POST', 'https://blog.example/api/agent/jobs/claim', '{}');
        $t['body'] = '{"x":1}';
        $this->assertNull($this->ver->authenticate($t), 'manipulierter Inhalt');
        $old = $this->signed($id, 'GET', self::URI, '', $this->t - 400);
        $this->assertNull($this->ver->authenticate($old), 'zu alt');
        $future = $this->signed($id, 'GET', self::URI, '', $this->t + 400);
        $this->assertNull($this->ver->authenticate($future), 'Zeit in der Zukunft');
        $stranger = $this->identity();
        $this->assertNull($this->ver->authenticate($this->signed($stranger)), 'unbekannter Schlüssel');
        $nodigest = $this->signed($id);
        unset($nodigest['headers']['content-digest']);
        $this->assertNull($this->ver->authenticate($nodigest));
        $this->assertNull($this->ver->authenticate(array_replace($this->signed($id), ['headers' => ['signature' => 'junk']])), 'kaputte Signatur-Header');
    }

    public function testRevokeAndDisableTakeEffectImmediately(): void
    {
        [, $cid, $id] = $this->paired();
        $this->svc->confirm($cid);
        $this->assertNotNull($this->ver->authenticate($this->signed($id)));
        $this->svc->setEnabled($cid, false);
        $this->assertNull($this->ver->authenticate($this->signed($id)));
        $this->svc->setEnabled($cid, true);
        $this->assertNotNull($this->ver->authenticate($this->signed($id)));
        $this->svc->revoke($cid);
        $this->assertNull($this->ver->authenticate($this->signed($id)), 'widerrufenes Zertifikat sofort abgelehnt');
    }

    public function testExpiredCertificateIsRejected(): void
    {
        [, $cid, $id] = $this->paired();
        $this->svc->confirm($cid);
        $this->t += 366 * 86400;
        $this->assertNull($this->ver->authenticate($this->signed($id)));
    }

    public function testRenewalSwitchesKeysWithoutDataLossAndOldKeyIsRetired(): void
    {
        [, $cid, $old] = $this->paired();
        $this->svc->confirm($cid);
        $new = $this->identity();
        $this->assertSame($new['fp'], $this->svc->stageRenewal($cid, $new['cert']));
        $this->assertNotNull($this->ver->authenticate($this->signed($old)), 'alter Schlüssel gilt bis zur ersten Nutzung des neuen');
        $this->assertNotNull($this->ver->authenticate($this->signed($new)), 'neuer Schlüssel');
        $this->assertNull($this->ver->authenticate($this->signed($old)), 'alter Schlüssel danach abgelöst');
        $this->assertSame('active', $this->pdo->query("SELECT status FROM connect_connections WHERE id = {$cid}")->fetchColumn());
        $this->assertSame(['current'], $this->pdo->query("SELECT status FROM connect_certs WHERE connection_id = {$cid} AND fingerprint = '{$new['fp']}'")->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertNull($this->svc->stageRenewal($cid, $this->identity(365, 'rsa')['cert']), 'nur P-256');
    }

    public function testRepairingDropsOldCertificates(): void
    {
        [, $cid, $id] = $this->paired();
        $this->svc->confirm($cid);
        $code = $this->svc->repair($cid);
        $this->assertNull($this->ver->authenticate($this->signed($id)), 'alter Schlüssel nach Neukopplung ungültig');
        $new = $this->identity();
        $this->assertNotNull($this->svc->pair($code['code'], $new['cert'], $this->proof($code['code'], $new), $this->t));
    }

    public function testJobApiAcceptsSignedIdentityByScopeAndNeverPublishes(): void
    {
        [, $cid, $id] = $this->paired('agent.claim');
        $this->svc->confirm($cid);
        $now = fn() => (new \DateTimeImmutable('@' . $this->t))->setTimezone(new \DateTimeZone('UTC'));
        $api = new AgentApi(new JobQueue($this->pdo, $now), new Scheduler($this->pdo, $now, new \DateTimeZone('UTC')), new Registry($this->pdo, $now),
            new MachineTokenVerifier('-', '-', new \BlogSite\Auth\CurlHttp()), new AuditLog($this->pdo), new RateLimiter($this->pdo, 'test-secret'));
        $who = $this->ver->authenticate($this->signed($id, 'POST', 'https://blog.example/api/agent/jobs/claim', '{}'));
        $this->assertSame(200, $api->handle('POST', '/api/agent/jobs/claim', null, '{}', $who)[0]);
        $this->assertSame(403, $api->handle('POST', '/api/agent/jobs/tick', null, '{}', $who)[0], 'Scheduler nicht erlaubt');
        $this->assertSame(403, $api->handle('POST', '/api/agent/jobs/1/result', null, '{}', $who)[0], 'Ergebnis-Scope fehlt');
        $this->assertSame(404, $api->handle('POST', '/api/agent/publish', null, '{}', $who)[0], 'es gibt keine Veröffentlichungsroute');
        $this->assertSame(401, $api->handle('POST', '/api/agent/jobs/claim', null, '{}')[0], 'ohne Identität kein Zugriff');
    }

    /** Verbindung mit Zertifikat der Laufzeit $days, bestätigt. */
    private function activeWithDays(int $days): int
    {
        $b = $this->svc->begin('test-' . bin2hex(random_bytes(3)), 'docker', ['agent.claim'], 'admin-oid');
        $id = $this->identity($days);
        $this->assertNotNull($this->svc->pair($b['code'], $id['cert'], $this->proof($b['code'], $id), $this->t));
        $this->svc->confirm($b['id']);
        return $b['id'];
    }

    private function expiryFor(array $items, int $id): ?array
    {
        $name = $this->pdo->query('SELECT name FROM connect_connections WHERE id = ' . $id)->fetchColumn();
        foreach ($items as $i) {
            if ($i['name'] === 'Verbindung: ' . $name) {
                return $i;
            }
        }
        return null;
    }

    public function testExpiryWarningsUseStages60_30_7AndExpiredAndSkipRevoked(): void
    {
        $far = $this->activeWithDays(200);
        $d60 = $this->activeWithDays(50);
        $d30 = $this->activeWithDays(20);
        $d7 = $this->activeWithDays(5);
        $exp = $this->activeWithDays(5);
        $rev = $this->activeWithDays(5);
        $this->pdo->exec("UPDATE connect_certs SET not_after = '" . gmdate('Y-m-d H:i:s', $this->t - 3 * 86400) . "' WHERE connection_id = {$exp}");
        $this->svc->revoke($rev);
        $items = $this->svc->expiryItems();
        $this->assertNull($this->expiryFor($items, $far), 'weit entfernt: keine Warnung');
        $this->assertNull($this->expiryFor($items, $rev), 'widerrufen: keine Warnung');
        $this->assertSame(['d60', 'warn'], [$this->expiryFor($items, $d60)['stage'], $this->expiryFor($items, $d60)['status']]);
        $this->assertSame('d30', $this->expiryFor($items, $d30)['stage']);
        $this->assertSame(['d7', 'critical'], [$this->expiryFor($items, $d7)['stage'], $this->expiryFor($items, $d7)['status']]);
        $this->assertSame(['exp', 'critical'], [$this->expiryFor($items, $exp)['stage'], $this->expiryFor($items, $exp)['status']]);
        $this->assertLessThan(0, $this->expiryFor($items, $exp)['days']);
    }

    public function testExpiryMailsAreSentOncePerStageWithoutSecrets(): void
    {
        $id = $this->activeWithDays(5);
        $item = $this->expiryFor($this->svc->expiryItems(), $id);
        $this->pdo->exec('DELETE FROM notification_log WHERE ref = ' . (int) $item['ref']);
        $mailer = new class implements \BlogSite\Agents\Mailer {
            /** @var list<string> */
            public array $bodies = [];
            public function send(array $to, string $from, string $subject, string $body): bool { $this->bodies[] = $body; return true; }
        };
        $n = new \BlogSite\Agents\Notifier($this->pdo, $mailer, ['team@example.org'], 'noreply@example.org', 'https://blog.example', fn() => new \DateTimeImmutable('@' . $this->t));
        $this->assertSame(1, $n->notifySecrets([$item]));
        $this->assertSame(0, $n->notifySecrets([$item]), 'je Stufe nur einmal');
        $this->assertStringContainsString('läuft in', $mailer->bodies[0]);
        $this->assertStringNotContainsString($item['ref'] . '', $mailer->bodies[0]);
        $this->pdo->exec('DELETE FROM notification_log WHERE ref = ' . (int) $item['ref']);
    }

    public function testPoolMigrationCreatesRePairConnectionsWithoutCarryingSecrets(): void
    {
        try {
            $this->pdo->query('SELECT 1 FROM pool_agents LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Pool-Tabelle (Migration 011).');
        }
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'Pool: test-%'");
        $this->pdo->exec("DELETE FROM pool_agents WHERE name LIKE 'test-%'");
        $this->pdo->exec("INSERT INTO pool_agents (name, kind, url, audience, age_recipient, config_cipher, created_at, updated_at) VALUES ('test-pool-a','research','https://a.example','api://a','age1xxx','GEHEIMES-CHIFFRAT',NOW(),NOW()), ('test-pool-b','mcp','https://b.example','api://b','age1yyy','GEHEIMES-CHIFFRAT',NOW(),NOW())");
        $before = $this->svc->poolPending();
        $this->assertGreaterThanOrEqual(2, $before);
        $r = $this->svc->migratePool('admin-oid');
        $this->assertGreaterThanOrEqual(2, $r['created']);
        $this->assertSame(0, $this->svc->poolPending());
        $again = $this->svc->migratePool('admin-oid');
        $this->assertSame(0, $again['created'], 'wiederholbar, keine Duplikate');
        $row = $this->pdo->query("SELECT * FROM connect_connections WHERE name = 'Pool: test-pool-a'")->fetch();
        $this->assertSame(['pairing', 'research', 'agent.claim,agent.result'], [$row['status'], $row['type'], $row['scopes']]);
        $this->assertSame('0', (string) $this->pdo->query('SELECT COUNT(*) FROM connect_certs WHERE connection_id = ' . (int) $row['id'])->fetchColumn(), 'keine Zertifikate übernommen');
        $this->assertStringNotContainsString('GEHEIMES', json_encode($row));
        $this->assertSame('2', (string) $this->pdo->query("SELECT COUNT(*) FROM pool_agents WHERE name LIKE 'test-pool-%'")->fetchColumn(), 'Pool bleibt unverändert');
        $code = $this->svc->repair((int) $row['id']);
        $this->assertNotEmpty($code['code'], 'Kopplungscode für den Pool-Eintrag möglich');
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'Pool: test-%'");
        $this->pdo->exec("DELETE FROM pool_agents WHERE name LIKE 'test-pool-%'");
    }

    public function testStagedCertificateExpiresAfterSevenDays(): void
    {
        [, $cid, $old] = $this->paired();
        $this->svc->confirm($cid);
        $new = $this->identity();
        $this->assertNotNull($this->svc->stageRenewal($cid, $new['cert']));
        $this->assertNotNull($this->ver->authenticate($this->signed($new), true), 'frisch vorgemerkt: gültig');
        // zweites Zertifikat vormerken und altern lassen
        $new2 = $this->identity();
        $this->svc->stageRenewal($cid, $new2['cert']);
        $this->pdo->exec("UPDATE connect_certs SET created_at = '" . gmdate('Y-m-d H:i:s', $this->t - 8 * 86400) . "' WHERE connection_id = {$cid} AND status = 'next'");
        $this->assertNull($this->ver->authenticate($this->signed($new2), true), 'älter als 7 Tage: abgelehnt');
        $this->assertNotNull($this->ver->authenticate($this->signed($new), true), 'bereits aktiviertes Zertifikat bleibt gültig');
    }

    public function testDiagnoseExplainsStateAndScopesCanBeEditedWithinTypeLimits(): void
    {
        [, $cid] = $this->paired();
        $d = $this->svc->diagnose($cid);
        $this->assertSame('pending', $d['conn']['status']);
        $this->assertStringContainsString('bestätigt', implode(' ', array_column($d['hints'], 'text')));
        $this->assertCount(1, $d['certs']);
        $this->assertNull($this->svc->diagnose(999999999));
        $this->svc->confirm($cid);
        $this->assertStringContainsString('noch nie kontaktiert', implode(' ', array_column($this->svc->diagnose($cid)['hints'], 'text')));
        $this->svc->setScopes($cid, ['agent.claim', 'agent.publish', 'agent.tick', 'quatsch']);
        $this->assertSame('agent.claim', $this->pdo->query('SELECT scopes FROM connect_connections WHERE id = ' . $cid)->fetchColumn(), 'unbekannte Funktionen (auch Veröffentlichen) werden verworfen');
        $this->svc->revoke($cid);
        $this->assertStringContainsString('Widerrufen', implode(' ', array_column($this->svc->diagnose($cid)['hints'], 'text')));
    }

    public function testAuthorAppSubmitsEncryptedDraftsOnlyForItsOwnerAndNeverBeyondDraft(): void
    {
        $oid = 'test-author-' . bin2hex(random_bytes(4));
        $this->pdo->prepare("INSERT INTO known_users (oid, roles, first_seen, last_login) VALUES (?, 'BlogSite.Author', NOW(), NOW())")->execute([$oid]);
        $this->pdo->prepare("INSERT INTO known_users (oid, roles, first_seen, last_login) VALUES (?, 'BlogSite.Reviewer', NOW(), NOW())")->execute([$oid . 'r']);
        try {
            $b = $this->svc->begin('test-author-app', 'author_app', ['author.submit', 'agent.claim'], 'admin-oid');
            $this->assertSame('author.submit', $this->pdo->query('SELECT scopes FROM connect_connections WHERE id = ' . $b['id'])->fetchColumn(), 'Agenten-Scopes werden verworfen');
            $id = $this->identity();
            $this->assertNotNull($this->svc->pair($b['code'], $id['cert'], $this->proof($b['code'], $id), $this->t));
            $this->svc->confirm($b['id']);
            $api = new \BlogSite\Connect\ConnectApi($this->svc, $this->ver, new AuditLog($this->pdo), new RateLimiter($this->pdo, 'test-secret'), 'test-subject', new \BlogSite\Editorial\DraftRepository($this->pdo));
            $uri = 'https://blog.example/api/connect/drafts';
            $age = "age-encryption.org/v1\n" . str_repeat('x', 64);
            $send = fn(string $m, string $u, string $body) => $api->handle(parse_url($u, PHP_URL_PATH), $this->signed($id, $m, $u, $body));
            $this->assertSame(403, $send('POST', $uri, $age)[0], 'ohne Eigentümer kein Zugriff');
            foreach ([[$oid . 'r', ''], ['unbekannt', '']] as [$bad]) {
                try { $this->svc->setOwner($b['id'], $bad, ''); $this->fail('Nicht-Autor darf nicht zugeordnet werden'); } catch (\InvalidArgumentException) { $this->assertTrue(true); }
            }
            $this->svc->setOwner($b['id'], $oid, 'https://autor.example.org/');
            $this->assertSame('https://autor.example.org', $this->pdo->query('SELECT allowed_origin FROM connect_connections WHERE id = ' . $b['id'])->fetchColumn());
            $r = $send('POST', $uri, $age);
            $this->assertSame(201, $r[0]);
            $did = $r[1]['id'];
            $this->assertSame(200, $send('POST', $uri . '/' . $did, $age . 'y')[0], 'Aktualisierung');
            $this->assertSame(422, $send('POST', $uri, 'Klartext statt age')[0], 'Klartext wird abgewiesen');
            $list = $send('GET', $uri, '');
            $this->assertSame([$did], array_column($list[1]['drafts'], 'id'));
            $this->assertSame($oid, $this->pdo->query("SELECT author_oid FROM drafts WHERE id = '$did'")->fetchColumn(), 'Eigentümer ist die menschliche Identität');
            $this->assertTrue($this->svc->originAllowed('https://autor.example.org'));
            $this->assertFalse($this->svc->originAllowed('https://autor.example.org.evil.test'));
            $this->assertFalse($this->svc->originAllowed('*'));
            $this->svc->setOwner($b['id'], '', 'ftp://x');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Origin', $e->getMessage());
        } finally {
            $this->pdo->prepare('DELETE FROM drafts WHERE author_oid = ?')->execute([$oid]);
            $this->pdo->prepare('DELETE FROM known_users WHERE oid IN (?,?)')->execute([$oid, $oid . 'r']);
        }
    }
}
