<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Agents\{AgentApi, AgentDefinition, JobQueue, MachineTokenVerifier, Registry, Schedule, Scheduler};
use BlogSite\Auth\{Authorization, HttpClient};
use BlogSite\Security\{AuditLog, RateLimiter};
use DateTimeImmutable as D;
use DateTimeZone as Z;
use Firebase\JWT\JWT;
use PDO;
use PHPUnit\Framework\TestCase;

final class AgentsTest extends TestCase
{
    private const RCPT = 'age1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq';
    private ?PDO $pdo = null;
    private D $clock;
    private array $keys = [];

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        $this->clock = new D('2026-06-10 10:00:00', new Z('UTC'));
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM agent_jobs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema verfügbar.');
        }
        $this->pdo->exec("DELETE FROM agents WHERE agent_key LIKE 'test-%'");
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null) { return; }
        $this->pdo?->exec("DELETE FROM agents WHERE agent_key LIKE 'test-%'");
        $this->pdo?->exec("DELETE FROM audit_events WHERE actor_oid LIKE 'test-%'");
    }

    private function now(): \Closure
    {
        return fn() => $this->clock;
    }

    private function def(array $over = []): string
    {
        return json_encode($over + ['provider' => 'mock', 'model' => 'mock-1', 'instructions_ref' => 'agents/test.md', 'sources_allowlist' => ['example.org'], 'recipients' => [self::RCPT], 'schedule' => ['kind' => 'daily', 'time' => '06:30']]);
    }

    private function queue(): JobQueue
    {
        return new JobQueue($this->pdo, $this->now(), fn() => 0.5);
    }

    private function agent(string $key = 'test-a', array $over = []): array
    {
        $r = (new Registry($this->pdo, $this->now()))->save($key, $this->def($over), 'test-admin');
        return [$r['id'], $r['version']];
    }

    private function age(string $t = 'x'): string
    {
        return "age-encryption.org/v1\n" . str_repeat('A', 40) . $t;
    }

    /* ---- Definition ---- */

    public function testDefinitionRejectsUnknownKeysSecretsAndBadValues(): void
    {
        $ok = AgentDefinition::validate($this->def());
        $this->assertSame(1, $ok['concurrency']);
        $this->assertSame(900, $ok['budget']['max_runtime_seconds']);
        foreach ([
            ['api_key' => 'sk-123'], ['sources_allowlist' => ['http://x.de']], ['sources_allowlist' => ['10.0.0.1']], ['sources_allowlist' => ['*.x.de']],
            ['recipients' => []], ['recipients' => ['age1zzz']], ['instructions_ref' => '../etc/passwd'], ['provider' => 'Bad Provider'],
            ['schedule' => ['kind' => 'interval', 'minutes' => 7]], ['schedule' => ['kind' => 'daily', 'time' => '25:00']], ['concurrency' => 99], ['budget' => ['foo' => 1]],
        ] as $bad) {
            try {
                AgentDefinition::validate($this->def($bad));
                $this->fail('akzeptiert: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        AgentDefinition::validate(str_repeat(' ', 9000) . '{}');
    }

    /* ---- Zeitplan, Sommerzeit ---- */

    public function testDailyScheduleInBerlinAcrossDst(): void
    {
        $tz = new Z('Europe/Berlin');
        $s = Schedule::validate(['kind' => 'daily', 'time' => '06:30']);
        $w = Schedule::latest($s, new D('2026-06-10 10:00:00', new Z('UTC')), $tz);
        $this->assertSame('2026-06-10 04:30', $w->format('Y-m-d H:i'));           // CEST = UTC+2
        $w = Schedule::latest($s, new D('2026-01-15 10:00:00', new Z('UTC')), $tz);
        $this->assertSame('2026-01-15 05:30', $w->format('Y-m-d H:i'));           // CET = UTC+1
        $this->assertSame('2026-01-16 05:30', Schedule::next($s, new D('2026-01-15 10:00:00', new Z('UTC')), $tz)->format('Y-m-d H:i'));
    }

    public function testNonexistentAndAmbiguousLocalTimesRunExactlyOnce(): void
    {
        $tz = new Z('Europe/Berlin');
        $s = Schedule::validate(['kind' => 'daily', 'time' => '02:30']);
        // 29.03.2026: 02:30 existiert nicht (02:00 → 03:00) → läuft zur nächsten gültigen Zeit 03:30 CEST = 01:30 UTC
        $this->assertSame('2026-03-29 01:30', Schedule::latest($s, new D('2026-03-29 12:00:00', new Z('UTC')), $tz)->format('Y-m-d H:i'));
        // 25.10.2026: 02:30 kommt doppelt vor → nur das erste Auftreten (CEST) = 00:30 UTC
        $w1 = Schedule::latest($s, new D('2026-10-25 12:00:00', new Z('UTC')), $tz);
        $this->assertSame('2026-10-25 00:30', $w1->format('Y-m-d H:i'));
        $this->assertSame('2026-10-26 01:30', Schedule::next($s, $w1, $tz)->format('Y-m-d H:i')); // danach der nächste Tag, kein zweites Fenster
    }

    public function testIntervalWindowsAreAlignedAndWeekdaysRespected(): void
    {
        $s = Schedule::validate(['kind' => 'interval', 'minutes' => 60]);
        $this->assertSame('2026-06-10 10:00', Schedule::latest($s, new D('2026-06-10 10:42:00', new Z('UTC')), new Z('UTC'))->format('Y-m-d H:i'));
        $wk = Schedule::validate(['kind' => 'daily', 'time' => '08:00', 'days' => [1]]); // Montag
        $this->assertSame('Monday', Schedule::latest($wk, new D('2026-06-10 10:00:00', new Z('UTC')), new Z('UTC'))->format('l'));
    }

    /* ---- Scheduler ---- */

    public function testTickIsIdempotentAndHonorsCatchup(): void
    {
        [$id] = $this->agent();
        $sch = new Scheduler($this->pdo, $this->now(), new Z('Europe/Berlin'));
        $this->clock = new D('2026-06-10 04:35:00', new Z('UTC'));      // 5 Minuten nach dem Fenster
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM agent_jobs')->fetchColumn();
        $this->assertSame(1, $sch->tick());
        $this->assertSame(0, $sch->tick());                              // doppelter Trigger
        $this->assertSame(0, $sch->tick());
        $this->assertSame($before + 1, (int) $this->pdo->query('SELECT COUNT(*) FROM agent_jobs')->fetchColumn());
        $this->clock = new D('2026-06-10 20:00:00', new Z('UTC'));      // Fenster liegt > 120 min zurück → verfällt
        $this->assertSame(0, $sch->tick());
        $this->pdo->prepare('UPDATE agents SET enabled = 0 WHERE id = ?')->execute([$id]);
        $this->clock = new D('2026-06-11 04:35:00', new Z('UTC'));
        $this->assertSame(0, $sch->tick());                              // deaktiviert
    }

    public function testManualTriggerAlwaysCreatesAnotherJob(): void
    {
        [$id] = $this->agent('test-m', ['schedule' => ['kind' => 'manual']]);
        $sch = new Scheduler($this->pdo, $this->now(), new Z('UTC'));
        $this->assertNotNull($sch->trigger($id));
        $this->assertNotNull($sch->trigger($id));
        $this->assertSame(0, $sch->tick()); // manuell: kein Zeitfenster
    }

    /* ---- Claim, Lease, Fencing ---- */

    public function testClaimIsExclusiveAndFenceIncreasesAfterLeaseExpiry(): void
    {
        [$id, $v] = $this->agent('test-c', ['lease_seconds' => 60]);
        $q = $this->queue();
        $job = $q->enqueue($id, $v, 'manual', null, 3);
        $a = $q->claim('test-w1');
        $this->assertSame($job, $a['id']);
        $this->assertSame(1, $a['fence']);
        $this->assertNull($q->claim('test-w2'), 'zweiter Worker bekommt nichts');
        $this->assertSame('ok', $q->heartbeat($job, 1));
        $this->clock = $this->clock->modify('+10 minutes');                       // Worker-Absturz: Lease abgelaufen
        $this->assertSame(1, $q->reap());
        $this->clock = $this->clock->modify('+2 hours');                          // Backoff vorbei
        $b = $q->claim('test-w2');
        $this->assertSame(2, $b['fence']);
        // Der alte Worker darf weder Heartbeat noch Ergebnis noch Fehler schreiben
        $this->assertSame('stale', $q->heartbeat($job, 1));
        $this->assertSame('stale', $q->complete($job, 1, $this->age('old'), null, null));
        $this->assertSame('stale', $q->fail($job, 1, 'runner_error', false));
        $this->assertSame('ok', $q->complete($job, 2, $this->age('new'), 'run-1', 12));
        $this->assertSame('succeeded', $q->row($job)['state']);
    }

    public function testResultIsIdempotentAndNeverAcceptsPlaintext(): void
    {
        [$id, $v] = $this->agent('test-r');
        $q = $this->queue();
        $job = $q->enqueue($id, $v, 'manual', null, 3);
        $c = $q->claim('test-w');
        $this->assertSame('invalid', $q->complete($job, $c['fence'], "Klartext ohne age-Kopf, lang genug für die Mindestlänge....", null, null));
        $this->assertSame('invalid', $q->complete($job, $c['fence'], "-----BEGIN AGE ENCRYPTED FILE-----\nxxxx", null, null));
        $this->assertSame('ok', $q->complete($job, $c['fence'], $this->age('a'), null, null));
        $this->assertSame('duplicate', $q->complete($job, $c['fence'], $this->age('a'), null, null));
        $this->assertSame('conflict', $q->complete($job, $c['fence'], $this->age('b'), null, null));
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM agent_results WHERE job_id = {$job}")->fetchColumn());
        $this->assertNull($q->claim('test-w2'));
    }

    public function testRetryBackoffRateLimitAndPermanentFailure(): void
    {
        [$id, $v] = $this->agent('test-f', ['max_attempts' => 3]);
        $q = $this->queue();
        $job = $q->enqueue($id, $v, 'manual', null, 3);
        $c = $q->claim('test-w');
        $this->assertSame('retry', $q->fail($job, $c['fence'], 'provider_timeout', true));
        $row = $q->row($job);
        $this->assertSame('retry_wait', $row['state']);
        $this->assertSame(30, (new D($row['available_at'], new Z('UTC')))->getTimestamp() - $this->clock->getTimestamp());   // Versuch 1: 30 s (Jitter 0,5 → ±0)
        $this->assertNull($q->claim('test-w'), 'vor Ablauf des Backoffs nicht erneut');
        $this->clock = $this->clock->modify('+1 minute');
        $c = $q->claim('test-w');
        $this->assertSame(2, $c['attempt']);
        $this->assertSame('retry', $q->fail($job, $c['fence'], 'provider_rate_limited', true, 600));       // Retry-After wird beachtet
        $this->assertSame(600, (new D($q->row($job)['available_at'], new Z('UTC')))->getTimestamp() - $this->clock->getTimestamp());
        $this->clock = $this->clock->modify('+11 minutes');
        $c = $q->claim('test-w');
        $this->assertSame('failed', $q->fail($job, $c['fence'], 'provider_timeout', true), 'Versuche erschöpft');
        $this->assertSame('failed', $q->row($job)['state']);
        $this->assertSame([30, 60, 120], [JobQueue::backoff(1, fn() => 0.5), JobQueue::backoff(2, fn() => 0.5), JobQueue::backoff(3, fn() => 0.5)]);
        $this->assertSame(3600, JobQueue::backoff(20, fn() => 0.5));
        $this->assertTrue(JobQueue::backoff(3, fn() => 0.0) < JobQueue::backoff(3, fn() => 1.0));
        $job2 = $q->enqueue($id, $v, 'manual', null, 3);
        $c = $q->claim('test-w');
        $this->assertSame('failed', $q->fail($job2, $c['fence'], 'invalid_output', false), 'permanente Fehler wiederholen nicht');
    }

    public function testCrashAfterAllAttemptsMarksFailed(): void
    {
        [$id, $v] = $this->agent('test-x', ['lease_seconds' => 30]);
        $q = $this->queue();
        $job = $q->enqueue($id, $v, 'manual', null, 1);
        $q->claim('test-w');
        $this->clock = $this->clock->modify('+5 minutes');
        $q->reap();
        $this->assertSame('failed', $q->row($job)['state']);
    }

    public function testConcurrencyLimitAndCancelFencesOutWorker(): void
    {
        [$id, $v] = $this->agent('test-p', ['concurrency' => 1]);
        $q = $this->queue();
        $j1 = $q->enqueue($id, $v, 'manual', null, 3);
        $j2 = $q->enqueue($id, $v, 'manual', null, 3);
        $a = $q->claim('test-w1');
        $this->assertNull($q->claim('test-w2'), 'Parallelitätsgrenze je Agent');
        $this->assertTrue($q->cancel($a['id']));
        $this->assertSame('stale', $q->complete($a['id'], $a['fence'], $this->age(), null, null), 'abgebrochener Job nimmt kein Ergebnis mehr an');
        $this->assertNotNull($q->claim('test-w2'));
        $this->assertContains($q->row($j1)['state'], ['cancelled', 'leased']);
        unset($j2);
    }

    public function testRuntimeAndDailyCostBudgets(): void
    {
        [$id, $v] = $this->agent('test-b', ['concurrency' => 5, 'budget' => ['max_runtime_seconds' => 60, 'max_cost_cents_per_run' => 40, 'max_cost_cents_per_day' => 100]]);
        $q = $this->queue();
        $job = $q->enqueue($id, $v, 'manual', null, 3);
        $c = $q->claim('test-w');
        $this->clock = $this->clock->modify('+2 minutes');
        $this->assertSame('budget', $q->heartbeat($job, $c['fence']));
        $this->assertSame('failed', $q->row($job)['state']);
        // Tagesbudget: unbekannte Kosten zählen mit dem Höchstwert je Lauf (40), nie als 0
        for ($i = 0; $i < 2; $i++) {
            $j = $q->enqueue($id, $v, 'manual', null, 3);
            $c = $q->claim('test-w');
            $q->complete($j, $c['fence'], $this->age((string) $i), null, null);
        }
        $q->enqueue($id, $v, 'manual', null, 3);
        $this->assertNull($q->claim('test-w'), '3 Läufe mit unbekannten Kosten zählen je 40 = 120 ≥ 100: Tagesbudget erschöpft');
    }

    /* ---- Token und API ---- */

    private function api(string $tid = 'tenant-1'): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $d = openssl_pkey_get_details($key);
        $b = static fn($x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
        $jwks = json_encode(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b($d['rsa']['n']), 'e' => $b($d['rsa']['e'])]]]);
        $http = new class($jwks) implements HttpClient {
            public function __construct(private string $j) {}
            public function get(string $url): string { return $this->j; }
            public function postForm(string $url, array $form): string { return ''; }
        };
        $ver = new MachineTokenVerifier($tid, 'api://blogsite', $http);
        $limiter = new RateLimiter($this->pdo, str_repeat('s', 40));
        $api = new AgentApi($this->queue(), new Scheduler($this->pdo, $this->now(), new Z('UTC')), new Registry($this->pdo, $this->now()), $ver, new AuditLog($this->pdo, 'hash'), $limiter, new \BlogSite\Agents\McpServers($this->pdo, $this->now()));
        $tok = function (array $over = []) use ($key, $tid): string {
            $c = $over + ['iss' => "https://login.microsoftonline.com/{$tid}/v2.0", 'tid' => $tid, 'aud' => 'api://blogsite', 'oid' => 'test-worker', 'roles' => [Authorization::AGENT], 'iat' => time(), 'exp' => time() + 600];
            return JWT::encode(array_filter($c, static fn($v) => $v !== null), $key, 'RS256', 'k1');
        };
        return [$api, $tok, $key];
    }

    public function testTokenVerifierRejectsWrongIssuerAudienceTenantScopeAndRole(): void
    {
        [, $tok] = $this->api();
        $http = new class implements HttpClient { public function get(string $u): string { return ''; } public function postForm(string $u, array $f): string { return ''; } };
        [$api, $tok] = $this->api();
        $call = fn(string $t) => $api->handle('POST', '/api/agent/jobs/claim', 'Bearer ' . $t, '{}')[0];
        $this->assertSame(200, $call($tok()));
        foreach ([['iss' => 'https://evil.example/x/v2.0'], ['aud' => 'api://other'], ['tid' => 'tenant-2'], ['exp' => time() - 3600], ['scp' => 'user_impersonation'], ['nonce' => 'abc'], ['roles' => []], ['roles' => [Authorization::AUTHOR]], ['oid' => null]] as $bad) {
            $this->assertSame(401, $call($tok($bad)), json_encode(array_keys($bad)));
        }
        $this->assertSame(401, $api->handle('POST', '/api/agent/jobs/claim', null, '{}')[0]);
        $this->assertSame(401, $api->handle('POST', '/api/agent/jobs/claim', 'Bearer abc.def.ghi', '{}')[0]);
        $this->assertSame(405, $api->handle('GET', '/api/agent/jobs/claim', 'Bearer x', '')[0]);
        // Token mit fremdem Schlüssel
        [, $tokOther] = $this->api();
        $this->assertSame(401, $call($tokOther()));
        unset($http);
    }

    public function testApiFlowAndNoPublishRoute(): void
    {
        [$id] = $this->agent('test-api', ['schedule' => ['kind' => 'manual']]);
        (new Scheduler($this->pdo, $this->now(), new Z('UTC')))->trigger($id);
        [$api, $tok] = $this->api();
        $h = 'Bearer ' . $tok();
        [$s, $r] = $api->handle('POST', '/api/agent/jobs/claim', $h, '{}');
        $this->assertSame(200, $s);
        $job = $r['job'];
        $this->assertSame([self::RCPT], $job['definition']['recipients']);
        $this->assertArrayNotHasKey('api_key', $job['definition']);
        $this->assertSame([], $job['mcp_servers']);
        $this->assertSame(200, $api->handle('POST', "/api/agent/jobs/{$job['id']}/heartbeat", $h, json_encode(['fence' => $job['fence']]))[0]);
        $this->assertSame(400, $api->handle('POST', "/api/agent/jobs/{$job['id']}/result", $h, json_encode(['fence' => $job['fence'], 'ciphertext_b64' => '***']))[0]);
        $this->assertSame(422, $api->handle('POST', "/api/agent/jobs/{$job['id']}/result", $h, json_encode(['fence' => $job['fence'], 'ciphertext_b64' => base64_encode('Klartext Klartext Klartext Klartext Klartext Klartext')]))[0]);
        $this->assertSame(409, $api->handle('POST', "/api/agent/jobs/{$job['id']}/result", $h, json_encode(['fence' => 99, 'ciphertext_b64' => base64_encode($this->age())]))[0]);
        $this->assertSame(200, $api->handle('POST', "/api/agent/jobs/{$job['id']}/result", $h, json_encode(['fence' => $job['fence'], 'ciphertext_b64' => base64_encode($this->age()), 'cost_cents' => 5]))[0]);
        foreach (['/api/agent/publish', '/api/agent/articles/1/publish', '/api/agent/jobs/1/publish', '/workspace/veroeffentlichen'] as $p) {
            $this->assertSame(404, $api->handle('POST', $p, $h, '{}')[0], $p);
        }
        $this->assertFalse(Authorization::can([Authorization::AGENT], 'publish'));
        $this->assertFalse(Authorization::can([Authorization::AGENT], 'agent.manage'));
        $this->assertFalse(Authorization::can([Authorization::ADMIN], 'agent.claim'));
        $this->assertFalse(Authorization::can([Authorization::AUTHOR], 'agent.results.read'));
        $this->assertTrue(Authorization::can([Authorization::EDITOR], 'agent.results.read'));
    }
}
