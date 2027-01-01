<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Connect\{AgentPush, Certificates, ConnectApi, ConnectService, ConnectVerifier, HttpSignature};
use BlogSite\Editorial\DraftRepository;
use BlogSite\Security\{AuditLog, RateLimiter};
use PHPUnit\Framework\TestCase;

/** Push-Schnittstelle autonomer Agenten (ADR-CONNECT-009): Registrierung, Idempotenz, Konflikt, Objektzugehörigkeit, Befehle. Synthetische Schlüssel und Daten. */
final class AgentPushTest extends TestCase
{
    private ?\PDO $pdo = null;
    private int $t;
    private ConnectService $svc;
    private ConnectApi $api;
    private AgentPush $push;
    private const BASE = 'https://blog.example';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM connect_commands LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 017.');
        }
        $this->t = time();
        $now = fn() => (new \DateTimeImmutable('@' . $this->t))->setTimezone(new \DateTimeZone('UTC'));
        $this->svc = new ConnectService($this->pdo, $now);
        $this->push = new AgentPush($this->pdo, $now);
        $this->api = new ConnectApi($this->svc, new ConnectVerifier($this->pdo, $now, new AuditLog($this->pdo), new RateLimiter($this->pdo, 'test-secret')), new AuditLog($this->pdo), new RateLimiter($this->pdo, 'test-secret'), 'test-subject', null, $this->push);
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        $this->pdo?->exec("DELETE a FROM agents a JOIN connect_connections c ON c.id = a.connection_id WHERE c.name LIKE 'test-%'");
        $this->pdo?->exec("DELETE FROM connect_connections WHERE name LIKE 'test-%'");
    }

    private function identity(): array
    {
        $cnf = getenv('OPENSSL_CONF') ?: null;
        $opt = $cnf ? ['config' => $cnf] : [];
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC] + $opt);
        $x = openssl_csr_sign(openssl_csr_new(['commonName' => 'test-agent'], $key, $opt), null, $key, 365, $opt);
        openssl_x509_export($x, $cert);
        openssl_pkey_export($key, $priv, null, $opt);
        return ['key' => $priv, 'cert' => $cert, 'fp' => Certificates::inspect($cert)['fingerprint']];
    }

    /** @return array{id:int,ident:array<string,string>} aktive Verbindung */
    private function connection(string $scopes = 'agent.sync,agent.result'): array
    {
        $b = $this->svc->begin('test-' . bin2hex(random_bytes(3)), 'docker', explode(',', $scopes), 'admin-oid');
        $id = $this->identity();
        $base = "blogsite-connect-pair-v1\n" . ConnectService::hashCode($b['code']) . "\n" . $id['fp'] . "\n" . $this->t;
        openssl_sign($base, $der, openssl_pkey_get_private($id['key']), OPENSSL_ALGO_SHA256);
        $this->assertNotNull($this->svc->pair($b['code'], $id['cert'], base64_encode(HttpSignature::derToRaw($der)), $this->t));
        $this->svc->confirm($b['id']);
        $this->pdo->prepare('UPDATE connect_connections SET scopes = ? WHERE id = ?')->execute([$scopes, $b['id']]);
        return ['id' => $b['id'], 'ident' => $id];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function call(array $c, string $op, array $body): array
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES);
        $uri = self::BASE . '/api/connect/agent/' . $op;
        $h = HttpSignature::sign('POST', $uri, $json, 'application/json', $c['ident']['key'], $c['ident']['fp'], $this->t, bin2hex(random_bytes(12)));
        return $this->api->handle('/api/connect/agent/' . $op, ['method' => 'POST', 'uri' => $uri, 'body' => $json, 'headers' => array_change_key_case($h + ['Content-Type' => 'application/json'])]);
    }

    private function age(string $seed = 'a'): string
    {
        return "age-encryption.org/v1\n-> X25519 " . str_repeat('A', 43) . "\n" . base64_encode($seed) . "\n--- " . str_repeat('B', 43) . "\n" . str_repeat($seed, 40);
    }

    private function payload(string $key = 'recherche', string $window = '2026-12-20T10:00:00.000Z', string $seed = 'a', int $v = 1): array
    {
        $raw = $this->age($seed);
        return ['agent_key' => $key, 'config_version' => $v, 'trigger' => 'schedule', 'window_utc' => $window, 'ciphertext_b64' => base64_encode($raw), 'cipher_sha256' => hash('sha256', $raw), 'cost_cents' => 0, 'provider_run_id' => 'r1', 'finished_at' => '2026-12-20T10:00:05.000Z'];
    }

    private function syncBody(?array $agents = null): array
    {
        return ['agent_version' => '0.2.0', 'scheduler' => ['state' => 'running', 'outbox_pending' => 1, 'outbox_failed' => 0], 'agents' => $agents ?? [['key' => 'recherche', 'config_version' => 1, 'provider' => 'mock', 'paused' => false, 'schedule' => 'interval', 'next_run_utc' => '2026-12-20T10:15:00.000Z', 'last_started_utc' => null, 'last_success_utc' => null, 'last_error' => null, 'running' => 0, 'pending_transfers' => 0]]];
    }

    private function rows(string $sql, array $p = []): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($p);
        return (int) $st->fetchColumn();
    }

    public function testSyncV2StoresValidatedHealthAndAnswersWithAssessmentAndPolling(): void
    {
        $c = $this->connection();
        $body = $this->syncBody() + ['protocol' => 2, 'build' => 'dev-1', 'capabilities' => ['engineering.run', 'catalog.probe', 'BAD CAP'], 'time_utc' => gmdate('Y-m-d\TH:i:s\Z', $this->t + 30),
            'health' => ['components' => ['scheduler' => 'ready', 'storage' => 'degraded', 'evil' => 'root', 'Bad!' => 'ready']]];
        $body['agent_version'] = '0.2.7';
        [$s, $r] = $this->call($c, 'sync', $body);
        $this->assertSame(200, $s);
        $this->assertSame(2, $r['server']['schemaVersion']);
        $this->assertSame(2, $r['server']['protocolVersion']);
        $this->assertSame(20, $r['polling']['nextSyncSeconds']);
        $this->assertTrue($r['runtimeAssessment']['eligible']);
        $this->assertSame([], $r['runtimeAssessment']['missingCapabilities']);
        $ov = array_values(array_filter($this->push->overview(), fn($x) => (int) $x['id'] === $c['id']))[0];
        $this->assertSame('engineering.run,catalog.probe', $ov['runtime_caps']);
        $this->assertSame(30, (int) $ov['clock_skew_s']);
        $comp = json_decode((string) $ov['health_json'], true)['components'];
        $this->assertSame(['scheduler' => 'ready', 'storage' => 'degraded'], $comp, 'Unbekannte/ungültige Komponenten werden verworfen.');
        $this->assertSame(16, strlen((string) $ov['health_rev']));
        // Delta: gleicher Stand ⇒ unchanged, ohne erneute Health-Übertragung
        [, $r2] = $this->call($c, 'sync', $this->syncBody() + ['agent_version' => '0.2.7', 'health_rev' => $ov['health_rev']]);
        $this->assertTrue($r2['runtimeAssessment']['unchanged']);
        $this->assertSame($ov['health_rev'], $r2['runtimeAssessment']['healthRev']);
        // Health wird ohne neue Angabe nicht gelöscht
        $ov2 = array_values(array_filter($this->push->overview(), fn($x) => (int) $x['id'] === $c['id']))[0];
        $this->assertSame($ov['health_rev'], $ov2['health_rev']);
    }

    public function testSyncV2IsBackwardCompatibleAndGarbageDoesNotBreakSync(): void
    {
        $c = $this->connection();
        [$s, $r] = $this->call($c, 'sync', $this->syncBody()); // alter Agent: kein V2-Feld
        $this->assertSame(200, $s);
        $this->assertArrayHasKey('grant', $r);
        $ov = array_values(array_filter($this->push->overview(), fn($x) => (int) $x['id'] === $c['id']))[0];
        $this->assertNull($ov['runtime_caps']);
        $this->assertNull($ov['health_json']);
        [$s2, $r2] = $this->call($c, 'sync', $this->syncBody() + ['protocol' => 'x', 'build' => str_repeat('a', 99), 'capabilities' => 'nope', 'time_utc' => 'gestern', 'health' => 'kaputt']);
        $this->assertSame(200, $s2, 'Fehlerhafte V2-Angaben stören die Synchronisation nicht.');
        $this->assertArrayHasKey('grant', $r2);
        $ov2 = array_values(array_filter($this->push->overview(), fn($x) => (int) $x['id'] === $c['id']))[0];
        $this->assertNull($ov2['health_json']);
    }

    public function testSyncRegistersMirrorAndReportsOnlyFacts(): void
    {
        $c = $this->connection();
        [$s, $r] = $this->call($c, 'sync', $this->syncBody());
        $this->assertSame(200, $s);
        $this->assertSame(ConnectApi::SERVER_API, $r['api']);
        $this->assertArrayHasKey('valid_until', $r['grant']);
        $ov = array_values(array_filter($this->push->overview(), fn($x) => (int) $x['id'] === $c['id']))[0];
        $this->assertSame('online', $ov['health']);
        $this->assertSame('recherche', $ov['agents'][0]['local_key']);
        $this->assertSame('2026-12-20 10:15:00', $ov['agents'][0]['next_run_at']);
        // lokal entfernte Agenten werden im Spiegel deaktiviert, Historie bleibt
        $this->call($c, 'sync', $this->syncBody([]));
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM agents WHERE connection_id = ? AND enabled = 1', [$c['id']]));
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM agents WHERE connection_id = ?', [$c['id']]));
    }

    public function testResultIsIdempotentAndCreatesExactlyOneReviewTask(): void
    {
        $c = $this->connection();
        $this->call($c, 'sync', $this->syncBody());
        [$s1, $r1] = $this->call($c, 'results', $this->payload());
        $this->assertSame(201, $s1);
        $this->assertFalse($r1['duplicate']);
        [$s2, $r2] = $this->call($c, 'results', $this->payload());
        $this->assertSame(200, $s2);
        $this->assertTrue($r2['duplicate']);
        $this->assertSame($r1['receipt'], $r2['receipt'], 'dieselbe Empfangsbestätigung');
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM review_tasks t JOIN agents a ON a.id = t.agent_id WHERE a.connection_id = ?', [$c['id']]));
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM agent_results r JOIN agents a ON a.id = r.agent_id WHERE a.connection_id = ?', [$c['id']]));
    }

    public function testMeasuredTokensAreStoredSeparatelyAndBatchModeIsAccepted(): void
    {
        $c = $this->connection();
        $p = $this->payload() + ['ai_mode' => 'batch', 'tokens_est' => 1357, 'context_items' => 7, 'tokens_in' => 6340, 'tokens_out' => 3100, 'out_limit' => 8000];
        $this->assertSame(201, $this->call($c, 'results', $p)[0]);
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM ai_usage u JOIN agents a ON a.id = u.agent_id WHERE a.connection_id = ? AND u.ai_mode = ? AND u.tokens_in = 6340 AND u.tokens_out = 3100 AND u.out_limit = 8000 AND u.tokens_estimated = 1357', [$c['id'], 'batch']));
        $q = $this->payload('recherche', '2026-12-21T10:00:00.000Z') + ['ai_mode' => 'live', 'tokens_in' => -5, 'tokens_out' => '99', 'out_limit' => 9999999];
        $this->call($c, 'results', $q);
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM ai_usage u JOIN agents a ON a.id = u.agent_id WHERE a.connection_id = ? AND u.ai_mode = ? AND u.tokens_in IS NULL AND u.tokens_out IS NULL AND u.out_limit IS NULL', [$c['id'], 'live']), 'ungültige Werte werden nicht gespeichert (NULL, nie 0)');
    }

    public function testTokenStatsShowLastMaxAndGrowthPerComponent(): void
    {
        $c = $this->connection();
        $sizes = [[6000, 3000], [6200, 3500], [7800, 4200], [9000, 7900], [9500, 7950]];
        foreach ($sizes as $i => [$in, $out]) {
            $p = $this->payload('recherche', sprintf('2026-12-2%dT10:00:00.000Z', $i), 'a' . $i) + ['ai_mode' => 'batch', 'tokens_est' => 1300, 'context_items' => 7, 'tokens_in' => $in, 'tokens_out' => $out, 'out_limit' => 8000];
            $this->assertSame(201, $this->call($c, 'results', $p)[0]);
        }
        $a = $this->pdo->prepare("SELECT local_key FROM agents WHERE connection_id = ? AND local_key = 'recherche'");
        $a->execute([$c['id']]);
        $this->assertSame('recherche', $a->fetchColumn());
        $cfg = new \BlogSite\Connect\ConfigService($this->pdo, fn() => (new \DateTimeImmutable('@' . $this->t))->setTimezone(new \DateTimeZone('UTC')));
        $s = $cfg->tokenStats('recherche');
        $this->assertSame([5, 9500, 9500, 7950, 7950, 8000, 99], [$s['runs'], $s['in_last'], $s['in_max'], $s['out_last'], $s['out_max'], $s['limit'], $s['limit_used_pct']]);
        $this->assertEqualsWithDelta(round(((9250 - 6100) / 6100) * 100, 1), $s['in_growth_pct'], 0.05, 'Mittel der neueren gegen die ältere Hälfte');
        $this->assertSame(1300, $s['est_last']);
        $this->assertNull($cfg->tokenStats('unbekannt')['in_growth_pct']);
        $this->assertSame(0, $cfg->tokenStats('unbekannt')['runs']);
    }

    public function testAiUsageIsStoredOnceAndMissingCostStaysNull(): void
    {
        $c = $this->connection();
        $p = $this->payload() + ['ai_mode' => 'live', 'tokens_est' => 1200, 'context_items' => 7];
        unset($p['cost_cents']);
        $this->assertSame(201, $this->call($c, 'results', $p)[0]);
        $this->assertSame(200, $this->call($c, 'results', $p)[0]);
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM ai_usage u JOIN agents a ON a.id = u.agent_id WHERE a.connection_id = ? AND u.ai_mode = ? AND u.cost_cents IS NULL AND u.tokens_estimated = 1200', [$c['id'], 'live']));
        $q = $this->payload('recherche', '2026-12-21T10:00:00.000Z') + ['ai_mode' => 'bogus'];
        $this->call($c, 'results', $q);
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM ai_usage u JOIN agents a ON a.id = u.agent_id WHERE a.connection_id = ?', [$c['id']]), 'unbekannter Modus wird nicht gespeichert');
    }

    public function testSameRunWithDifferentContentIsConflictAndChangesNothing(): void
    {
        $c = $this->connection();
        $this->call($c, 'results', $this->payload('recherche', '2026-12-20T10:00:00.000Z', 'a'));
        [$s, $r] = $this->call($c, 'results', $this->payload('recherche', '2026-12-20T10:00:00.000Z', 'b'));
        $this->assertSame(409, $s);
        $this->assertSame('conflict', $r['error']);
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM agent_results r JOIN agents a ON a.id = r.agent_id WHERE a.connection_id = ?', [$c['id']]));
        $stored = $this->pdo->prepare('SELECT cipher_sha256 FROM agent_results r JOIN agents a ON a.id = r.agent_id WHERE a.connection_id = ?');
        $stored->execute([$c['id']]);
        $this->assertSame(hash('sha256', $this->age('a')), $stored->fetchColumn(), 'ursprüngliches Ergebnis unverändert');
    }

    public function testResultOfMcpJobIsLinkedToItsReviewTask(): void
    {
        $c = $this->connection();
        $m = $this->payload('recherche', '2026-12-20T10:00:00.000Z', 'j');
        unset($m['window_utc']);
        $m['trigger'] = 'command';
        $m['trigger_id'] = 'job-01HZZZZZZZZZZZZZZZZZZZZZZZ';
        $this->assertSame(201, $this->call($c, 'results', $m)[0]);
        $st = $this->pdo->prepare('SELECT t.mcp_job_id FROM review_tasks t JOIN agents a ON a.id = t.agent_id WHERE a.connection_id = ?');
        $st->execute([$c['id']]);
        $this->assertSame('01HZZZZZZZZZZZZZZZZZZZZZZZ', $st->fetchColumn(), 'Ergebnis zeigt auf den MCP-Auftrag');
    }

    /** Komponenten mit delivery=plain liefern Klartext, aber nur solange die Richtlinie "Agent-Ergebnis übernehmen" Klartext erlaubt. */
    public function testComponentPlainDeliveryFollowsEncryptionPolicy(): void
    {
        $c = $this->connection();
        $policy = new \BlogSite\Editorial\EncryptionPolicy($this->pdo);
        $mk = function (string $key): array {
            $txt = "---\ntitle: T\n---\nText";
            return ['agent_key' => $key, 'config_version' => 1, 'trigger' => 'manual', 'trigger_id' => 'ui-' . bin2hex(random_bytes(4)), 'plaintext_b64' => base64_encode($txt), 'cipher_sha256' => hash('sha256', $txt), 'cost_cents' => 0, 'finished_at' => gmdate('Y-m-d\TH:i:s\Z')];
        };
        $add = function (string $key, array $def): void {
            $this->pdo->prepare("INSERT INTO workloads (workload_key, kind, name, enabled, current_version, created_by, created_at) VALUES (?, 'agent', ?, 1, 1, 'test', UTC_TIMESTAMP())")->execute([$key, $key]);
            $id = (int) $this->pdo->lastInsertId();
            $json = json_encode($def);
            $this->pdo->prepare('INSERT INTO workload_versions (workload_id, version_no, definition, checksum, created_by, created_at) VALUES (?, 1, ?, ?, ?, UTC_TIMESTAMP())')->execute([$id, $json, hash('sha256', $json), 'test']);
        };
        try {
            $add('tst-delivery-plain', ['delivery' => 'plain']);
            $add('tst-delivery-enc', ['delivery' => 'encrypted']);
            $policy->save(['global' => 'on'], 'test');
            $this->assertSame(422, $this->call($c, 'results', $mk('tst-delivery-plain'))[0], 'Richtlinie verlangt Verschlüsselung: Klartext abgelehnt');
            $policy->save(['global' => 'off'], 'test');
            $this->assertSame(201, $this->call($c, 'results', $mk('tst-delivery-plain'))[0], 'Richtlinie erlaubt Klartext und die Komponente liefert Klartext');
            $this->assertSame(422, $this->call($c, 'results', $mk('tst-delivery-enc'))[0], 'Komponente mit Verschlüsselung liefert nie Klartext');
            $this->assertSame(422, $this->call($c, 'results', $mk('tst-delivery-unknown'))[0], 'unbekannte Komponente: kein Klartext');
        } finally {
            $this->pdo->exec("DELETE v FROM workload_versions v JOIN workloads w ON w.id = v.workload_id WHERE w.workload_key LIKE 'tst-delivery-%'");
            $this->pdo->exec("DELETE FROM workloads WHERE workload_key LIKE 'tst-delivery-%'");
            $this->pdo->exec("DELETE FROM app_settings WHERE k LIKE 'enctest.%'");
        }
    }

    public function testPlaintextResultOnlyForClaimedPublicMcpJobOfPlainGroup(): void
    {
        $c = $this->connection();
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $az = new \BlogSite\Azure\AzureConnections($this->pdo, $now);
        $jobs = new \BlogSite\Mcp\Jobs($this->pdo, $now);
        $a = $az->save('tst-plain-az', 'd085818d-dc3f-4c0c-8b3d-970ad5477bf6', '', '', 'blogqueue01', '');
        $g = $az->saveGroup('tst-plain-grp', '', $a, 'jobs-a');
        $az->setGroupMember($g, (int) $c['id'], true);
        try {
            $text = "# Entwurf\n\nÖffentlicher Text";
            $mk = static function (string $tid, string $txt): array {
                return ['agent_key' => 'recherche', 'config_version' => 1, 'trigger' => 'command', 'trigger_id' => $tid, 'plaintext_b64' => base64_encode($txt), 'cipher_sha256' => hash('sha256', $txt), 'cost_cents' => 0, 'finished_at' => '2026-12-22T01:00:00.000Z'];
            };
            $j = $jobs->register($g, 'article.review.request', ['slug' => 'x'], 'redaktion', null, 'tester')['id'];
            $this->assertSame(422, $this->call($c, 'results', $mk('job-' . $j, $text))[0], 'nicht angenommen: kein Klartext vor dem Abruf');
            $claim = $jobs->claim((int) $c['id'], $j);
            $this->assertSame('plain', $claim['delivery'], 'Standard: unverschlüsselt (ADR-CONNECT-013)');
            $this->assertSame(422, $this->call($c, 'results', $mk('cmd-1', $text))[0], 'kein Klartext ohne MCP-Auftrag');
            $this->assertSame(201, $this->call($c, 'results', $mk('job-' . $j, $text))[0]);
            $st = $this->pdo->prepare('SELECT r.is_plain, r.ciphertext FROM agent_results r JOIN agents a ON a.id = r.agent_id WHERE a.connection_id = ?');
            $st->execute([$c['id']]);
            $row = $st->fetch();
            $this->assertSame([1, $text], [(int) $row['is_plain'], $row['ciphertext']]);
            $this->pdo->prepare('UPDATE processing_groups SET mcp_plain = 0 WHERE id = ?')->execute([$g]);
            $j2 = $jobs->register($g, 'article.review.request', ['slug' => 'y'], 'redaktion', null, 'tester')['id'];
            $this->assertSame('encrypted', $jobs->claim((int) $c['id'], $j2)['delivery'], 'Verschlüsselung wieder einschaltbar');
            $this->assertSame(422, $this->call($c, 'results', $mk('job-' . $j2, $text))[0], 'Klartext abgelehnt, wenn die Gruppe verschlüsselt');
            $this->assertSame('encrypted', $jobs->claim((int) $c['id'], $jobs->register($g, 'probe.ping', [], null, null, 't')['id'])['delivery'], 'probe.ping nie im Klartext');
        } finally {
            $this->pdo->exec("DELETE FROM processing_groups WHERE name = 'tst-plain-grp'");
            $this->pdo->exec("DELETE FROM azure_connections WHERE name = 'tst-plain-az'");
        }
    }

    public function testNewWindowOrManualTriggerCreatesNewTask(): void
    {
        $c = $this->connection();
        $this->call($c, 'results', $this->payload('recherche', '2026-12-20T10:00:00.000Z', 'a'));
        $this->call($c, 'results', $this->payload('recherche', '2026-12-20T10:15:00.000Z', 'b'));
        $m = $this->payload('recherche', '2026-12-20T10:00:00.000Z', 'c');
        unset($m['window_utc']);
        $m['trigger'] = 'manual';
        $m['trigger_id'] = 'cmd-1';
        $this->assertSame(201, $this->call($c, 'results', $m)[0]);
        $this->assertSame(3, $this->rows('SELECT COUNT(*) FROM review_tasks t JOIN agents a ON a.id = t.agent_id WHERE a.connection_id = ?', [$c['id']]));
    }

    public function testPlainTextAndTamperedResultsAreRejected(): void
    {
        $c = $this->connection();
        $plain = $this->payload();
        $plain['ciphertext_b64'] = base64_encode('# Klartext');
        $plain['cipher_sha256'] = hash('sha256', '# Klartext');
        $this->assertSame(422, $this->call($c, 'results', $plain)[0]);
        $bad = $this->payload();
        $bad['cipher_sha256'] = str_repeat('0', 64);
        $this->assertSame(422, $this->call($c, 'results', $bad)[0]);
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM agent_results r JOIN agents a ON a.id = r.agent_id WHERE a.connection_id = ?', [$c['id']]));
    }

    public function testEventsTrackRunsAndNeverRevertASucceededRun(): void
    {
        $c = $this->connection();
        $ev = ['type' => 'run_started', 'agent_key' => 'recherche', 'config_version' => 1, 'trigger' => 'schedule', 'window_utc' => '2026-12-20T10:00:00.000Z', 'at' => '2026-12-20T10:00:01.000Z', 'attempt' => 1];
        $this->assertSame(200, $this->call($c, 'events', ['events' => [$ev]])[0]);
        $st = fn() => $this->pdo->query("SELECT state FROM agent_jobs WHERE worker_oid = 'connect:{$c['id']}'")->fetchColumn();
        $this->assertSame('running', $st());
        $this->call($c, 'results', $this->payload());
        $this->assertSame('succeeded', $st());
        $this->call($c, 'events', ['events' => [$ev, ['type' => 'run_failed', 'code' => 'late'] + $ev]]);
        $this->assertSame('succeeded', $st(), 'verspätetes Ereignis ändert ein fertiges Ergebnis nicht');
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM agent_jobs WHERE worker_oid = 'connect:{$c['id']}'"));
    }

    public function testConnectionsAreIsolatedAndScopesEnforced(): void
    {
        $a = $this->connection();
        $b = $this->connection();
        $this->call($a, 'results', $this->payload());
        $this->call($b, 'results', $this->payload()); // gleicher Schlüssel und gleiches Fenster auf anderer Verbindung → eigener Lauf
        $this->assertSame(2, $this->rows('SELECT COUNT(*) FROM agent_results r JOIN agents a ON a.id = r.agent_id WHERE a.connection_id IN (?,?)', [$a['id'], $b['id']]));
        $this->assertNotSame(AgentPush::runKey($a['id'], 'x', 1, 'schedule', 'w', null), AgentPush::runKey($b['id'], 'x', 1, 'schedule', 'w', null));
        // Befehle einer anderen Verbindung lassen sich nicht bestätigen
        $cmd = $this->push->enqueueCommand($a['id'], 'recherche', 'run_now', 'admin-oid');
        $res = $this->call($b, 'commands/ack', ['acks' => [['id' => $cmd, 'code' => 'ok']]]);
        $this->assertSame('unknown', $res[1]['results'][$cmd]);
        $this->assertSame('pending', $this->pdo->query("SELECT status FROM connect_commands WHERE id = '{$cmd}'")->fetchColumn());
        // Scope: ohne agent.sync keine Synchronisation, ohne agent.result keine Ergebnisse
        $r = $this->connection('agent.result');
        $this->assertSame(403, $this->call($r, 'sync', $this->syncBody())[0]);
        $s = $this->connection('agent.sync');
        $this->assertSame(403, $this->call($s, 'results', $this->payload())[0]);
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM agent_results r JOIN agents a ON a.id = r.agent_id WHERE a.connection_id IN (?,?)', [$r['id'], $s['id']]));
    }

    public function testCommandsAreDeliveredOnceAcknowledgedAndExpire(): void
    {
        $c = $this->connection();
        $id = $this->push->enqueueCommand($c['id'], 'recherche', 'run_now', 'admin-oid');
        $this->assertSame('pending', $this->push->commands($c['id'])[0]['status']);
        $r = $this->call($c, 'sync', $this->syncBody())[1];
        $this->assertSame($id, $r['commands'][0]['id']);
        $this->assertSame('delivered', $this->push->commands($c['id'])[0]['status']);
        $this->assertSame($id, $this->call($c, 'sync', $this->syncBody())[1]['commands'][0]['id'], 'unbestätigt wird erneut geliefert (Agent führt nicht doppelt aus)');
        $ack = ['acks' => [['id' => $id, 'code' => 'ok', 'data' => ['x' => 1]]]];
        $this->assertSame('ok', $this->call($c, 'commands/ack', $ack)[1]['results'][$id]);
        $this->assertSame('ok', $this->call($c, 'commands/ack', $ack)[1]['results'][$id], 'idempotent');
        $this->assertSame([], $this->call($c, 'sync', $this->syncBody())[1]['commands']);
        $old = $this->push->enqueueCommand($c['id'], null, 'refresh_status', 'admin-oid');
        $this->pdo->prepare('UPDATE connect_commands SET expires_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', $this->t - 5), $old]);
        $this->assertSame([], $this->call($c, 'sync', $this->syncBody())[1]['commands'], 'abgelaufene Befehle werden nie ausgeliefert');
        $this->assertSame('expired', $this->pdo->query("SELECT status FROM connect_commands WHERE id = '{$old}'")->fetchColumn());
        $this->expectException(\InvalidArgumentException::class);
        $this->push->enqueueCommand($c['id'], null, 'publish', 'admin-oid'); // unbekannte Befehle gibt es nicht; nie Veröffentlichung
    }

    public function testRevokedConnectionCannotPush(): void
    {
        $c = $this->connection();
        $this->assertSame(200, $this->call($c, 'sync', $this->syncBody())[0]);
        $this->svc->revoke($c['id']);
        $this->assertSame(401, $this->call($c, 'results', $this->payload())[0]);
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM agent_results r JOIN agents a ON a.id = r.agent_id WHERE a.connection_id = ?', [$c['id']]));
    }

    public function testOverviewShowsOnlyReportedFactsWithHealthStates(): void
    {
        $c = $this->connection();
        $find = fn() => array_values(array_filter($this->push->overview(), fn($x) => (int) $x['id'] === $c['id']))[0];
        $this->assertSame('unsynced', $find()['health']);
        $this->assertSame([], $find()['agents']);
        $this->call($c, 'sync', $this->syncBody());
        $this->assertSame('online', $find()['health']);
        $this->pdo->prepare('UPDATE connect_runtime SET reported_at = ? WHERE connection_id = ?')->execute([gmdate('Y-m-d H:i:s', $this->t - 600), $c['id']]);
        $this->assertSame('offline', $find()['health'], 'Heartbeat älter als 3 Minuten');
        $this->pdo->prepare('UPDATE connect_runtime SET reported_at = ?, outbox_failed = 2 WHERE connection_id = ?')->execute([gmdate('Y-m-d H:i:s', $this->t), $c['id']]);
        $this->assertSame('error', $find()['health'], 'fehlgeschlagene Übertragungen');
        $this->pdo->prepare("UPDATE connect_runtime SET outbox_failed = 0, scheduler_state = 'paused' WHERE connection_id = ?")->execute([$c['id']]);
        $this->assertSame('paused', $find()['health']);
        $this->pdo->prepare("UPDATE connect_runtime SET scheduler_state = 'running' WHERE connection_id = ?")->execute([$c['id']]);
        $this->pdo->prepare("UPDATE connect_certs SET not_after = ? WHERE connection_id = ? AND status = 'current'")->execute([gmdate('Y-m-d H:i:s', $this->t - 60), $c['id']]);
        $this->assertSame('cert_expired', $find()['health']);
        $this->assertSame('recherche', $find()['agents'][0]['local_key']);
    }

    public function testMalformedInputIsRejectedWithoutSideEffects(): void
    {
        $c = $this->connection();
        $this->assertSame(400, $this->call($c, 'sync', ['scheduler' => ['state' => 'nope'], 'agents' => []])[0]);
        $this->assertSame(400, $this->call($c, 'sync', $this->syncBody([['key' => 'Bad Key', 'config_version' => 1, 'schedule' => 'interval', 'paused' => false]]))[0]);
        $this->assertSame(400, $this->call($c, 'events', ['events' => []])[0]);
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM agents WHERE connection_id = ?', [$c['id']]));
    }

    public function testSyncStoresReportedCapabilities(): void
    {
        $c = $this->connection();
        $body = $this->syncBody();
        $body['agent_version'] = '0.2.6'; // Entwicklungsstand trägt die Nummer des letzten Releases
        $body['commands'] = ['catalog.probe', 'engineering.run', 'Bad Value!', str_repeat('x', 80)];
        [$s] = $this->call($c, 'sync', $body);
        $this->assertSame(200, $s);
        $q = $this->pdo->prepare('SELECT commands_supported FROM connect_runtime WHERE connection_id = ?');
        $q->execute([(int) $c['id']]);
        $this->assertSame('catalog.probe,engineering.run', $q->fetchColumn(), 'ungültige Einträge verworfen');
        unset($body['commands']);
        $this->call($c, 'sync', $body); // älterer Agent ohne Meldung: Beurteilung nach Version
        $q->execute([(int) $c['id']]);
        $this->assertNull($q->fetchColumn());
    }

    public function testAgentReportsEveryCommandKindTheServerCanSend(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/agent/src/push.mjs');
        preg_match("/COMMANDS = \\[(.*?)\\];/s", $src, $m);
        preg_match_all("/'([a-z_.]+)'/", $m[1] ?? '', $k);
        $this->assertSame([], array_diff(AgentPush::KINDS, $k[1]), 'Befehlsart des Servers fehlt in den gemeldeten Fähigkeiten des Agents');
    }

    public function testSyncStoresValidatedAdapterReportAndOldAgentsWithoutItStayUnknown(): void
    {
        $c = $this->connection();
        $body = $this->syncBody() + ['protocol' => 2, 'agent_version' => '0.2.7', 'adapters' => ['v' => 1, 'agent' => '0.2.7', 'build' => 'abc1234', 'items' => [
            ['id' => 'http.transport', 'type' => 'transport', 'version' => 't1', 'supported' => true, 'health' => 'ready', 'binding' => 'available', 'kinds' => ['fixture'], 'caps' => 2], ['id' => 'BAD ID', 'supported' => true]]]];
        [$s] = $this->call($c, 'sync', $body);
        $this->assertSame(200, $s);
        $row = $this->pdo->prepare('SELECT adapters_json, adapters_at FROM connect_runtime WHERE connection_id = ?');
        $row->execute([$c['id']]);
        $r = $row->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['http.transport'], array_column(json_decode((string) $r['adapters_json'], true)['items'], 'id'));
        $this->assertNotNull($r['adapters_at']);
        [$s2] = $this->call($c, 'sync', $this->syncBody() + ['protocol' => 2, 'agent_version' => '0.2.7', 'adapters' => 'kaputt']); // ungültig ⇒ ignoriert, Sync bleibt gültig, alter Stand bleibt
        $this->assertSame(200, $s2);
        $row->execute([$c['id']]);
        $this->assertNotNull($row->fetch(\PDO::FETCH_ASSOC)['adapters_json']);
    }
}
