<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{EngineeringJobs, EngineeringReadiness, EngineeringStore};
use BlogSite\Connect\AgentPush;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ADR-CATALOG-030, AP11: Agent-Server-Protokoll (Lease, Heartbeat, Abbruch, idempotente und versionsgebundene Berichte). Nur synthetische Daten. */
final class EngineeringJobsTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private int $a;
    private int $b;
    private const OWNER = 'tst-eng-jobs';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT lease_until FROM eng_runs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 065.');
        }
        $this->t = new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC'));
        $this->clean();
        foreach (['a', 'b'] as $k) {
            $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['test-engjobs-' . $k . bin2hex(random_bytes(2))]);
            $this->$k = (int) $this->pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        foreach ($this->pdo->query("SELECT id FROM eng_runs WHERE owner = '" . self::OWNER . "'")->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $this->pdo->exec("DELETE r FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
        }
        $this->pdo->exec("DELETE FROM eng_runs WHERE owner = '" . self::OWNER . "'");
        $this->pdo->exec("DELETE FROM connect_commands WHERE created_by = '" . self::OWNER . "'");
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-engjobs-%'");
    }

    private function jobs(): EngineeringJobs
    {
        return new EngineeringJobs($this->pdo, fn() => $this->t);
    }

    /** @return array<string,mixed> */
    private function cat(): array
    {
        return ['schemaVersion' => 1, 'id' => 'tst-eng-jobs', 'name' => 'T', 'visibility' => 'public', 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'enabled' => false, 'trust' => 'official']]];
    }

    /** @return string runId */
    private function dispatched(): string
    {
        $run = (new EngineeringStore($this->pdo, fn() => $this->t))->startRun(self::OWNER, 'Apple Security Releases', [], 'k-' . bin2hex(random_bytes(3)));
        $d = $this->jobs()->dispatch($run['id'], self::OWNER, $this->a, ['catalogId' => 'tst-eng-jobs', 'urls' => ['https://example.org/feed.xml'], 'mode' => 'fixture']);
        self::assertTrue($d['dispatched']);
        return $run['id'];
    }

    public function testDispatchIsIdempotentAndQueuesOneCommandOnlyForTheAssignedConnection(): void
    {
        $id = $this->dispatched();
        self::assertFalse($this->jobs()->dispatch($id, self::OWNER, $this->b, [])['dispatched'], 'zweite Zuweisung ändert nichts');
        $n = $this->pdo->query("SELECT COUNT(*) FROM connect_commands WHERE created_by = '" . self::OWNER . "' AND kind = 'engineering.run' AND connection_id = {$this->a}")->fetchColumn();
        self::assertSame(1, (int) $n);
        $this->expectException(\InvalidArgumentException::class);
        $this->jobs()->dispatch($id, 'anderer-besitzer', $this->a, []);
    }

    public function testOnlyTheAssignedConnectionCanClaimAndOnlyOneLeaseWins(): void
    {
        $id = $this->dispatched();
        try {
            $this->jobs()->claim($this->b, $id, '0.2.7');
            self::fail('fremde Verbindung darf nicht übernehmen');
        } catch (\InvalidArgumentException) {
        }
        $c = $this->jobs()->claim($this->a, $id, '0.2.7');
        self::assertSame('claimed', $c['status']);
        self::assertSame('held', $this->jobs()->claim($this->a, $id, '0.2.7')['status'], 'parallele Übernahme');
        self::assertSame('running', (new EngineeringStore($this->pdo, fn() => $this->t))->run($id, self::OWNER)['state']);
        self::assertSame('fixture', $c['input']['mode']);
    }

    public function testExpiredLeaseAllowsResumeAndTokenOfOldProcessIsRejected(): void
    {
        $id = $this->dispatched();
        $c1 = $this->jobs()->claim($this->a, $id, 'x');
        $this->t = $this->t->modify('+' . (EngineeringJobs::LEASE_SECONDS + 5) . ' seconds');
        self::assertSame(['stop' => 'lease_lost'], $this->jobs()->heartbeat($this->a, $id, $c1['token'], []), 'abgelaufene Lease');
        $c2 = $this->jobs()->claim($this->a, $id, 'x');
        self::assertSame('claimed', $c2['status']);
        self::assertSame(2, $c2['attempt']);
        self::assertSame('lease_lost', $this->jobs()->heartbeat($this->a, $id, $c1['token'], [])['stop'], 'alter Token');
        self::assertNull($this->jobs()->heartbeat($this->a, $id, $c2['token'], ['used' => ['requests' => 3, 'seconds' => 2, 'iterations' => 1]])['stop']);
    }

    public function testHeartbeatNeverResetsBudgetAndSignalsCancelPauseAndBudget(): void
    {
        $id = $this->dispatched();
        $c = $this->jobs()->claim($this->a, $id, 'x');
        $this->jobs()->heartbeat($this->a, $id, $c['token'], ['used' => ['requests' => 40, 'seconds' => 5, 'iterations' => 2]]);
        $this->jobs()->heartbeat($this->a, $id, $c['token'], ['used' => ['requests' => 1, 'seconds' => 1, 'iterations' => 0]]);
        $r = (new EngineeringStore($this->pdo, fn() => $this->t))->run($id, self::OWNER);
        self::assertSame(40, $r['used']['requests'], 'Verbrauch wächst nur');
        self::assertSame('budget', $this->jobs()->heartbeat($this->a, $id, $c['token'], ['used' => ['requests' => 99999]])['stop']);
        $this->jobs()->requestCancel($id, self::OWNER);
        self::assertSame('cancel', $this->jobs()->heartbeat($this->a, $id, $c['token'], [])['stop']);
        self::assertSame('cancelled', $this->jobs()->finish($this->a, $id, $c['token'], 'done', null)['state'], 'Abbruch gewinnt gegen done');
    }

    public function testReportsAreBoundToDraftHashIdempotentAndMarkedAsAgentOrigin(): void
    {
        $id = $this->dispatched();
        $c = $this->jobs()->claim($this->a, $id, 'x');
        $d = $this->jobs()->draft($this->a, $id, $c['token'], 'tst-eng-jobs', $this->cat());
        $f = [['id' => 'source:reachable', 'verdict' => 'pass'], ['id' => 'component:mcp', 'verdict' => 'unknown']];
        $r1 = $this->jobs()->report($this->a, $id, $c['token'], $d['version'], $d['configHash'], 'quality', ['x' => 1], $f, true, 'idem-0001-abcdef');
        $r2 = $this->jobs()->report($this->a, $id, $c['token'], $d['version'], $d['configHash'], 'quality', ['x' => 1], $f, true, 'idem-0001-abcdef');
        self::assertFalse($r1['duplicate']);
        self::assertTrue($r2['duplicate']);
        self::assertSame($r1['reportHash'], $r2['reportHash']);
        self::assertSame('unknown', $r1['verdict']);
        $row = $this->pdo->query("SELECT COUNT(*) c, MAX(origin) o, MAX(simulated) s FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['1', 'agent', '1'], [(string) $row['c'], $row['o'], (string) $row['s']]);
        try {
            $this->jobs()->report($this->a, $id, $c['token'], $d['version'], str_repeat('a', 64), 'quality', [], $f, true, 'idem-0002-abcdef');
            self::fail('falscher Hash');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('stale_draft', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->jobs()->report($this->a, $id, 'ffffffffffffffff', $d['version'], $d['configHash'], 'quality', [], $f, true, 'idem-0003-abcdef'); // falscher Token
    }

    public function testRepeatedLeaseExpiryEndsTheRunAfterMaxAttemptsAndReaperReleasesOrphans(): void
    {
        $id = $this->dispatched();
        for ($i = 0; $i < EngineeringJobs::MAX_ATTEMPTS; $i++) {
            self::assertSame('claimed', $this->jobs()->claim($this->a, $id, 'x')['status']);
            $this->t = $this->t->modify('+200 seconds');
        }
        self::assertSame(1, $this->jobs()->reapExpired());
        self::assertSame('failed', (new EngineeringStore($this->pdo, fn() => $this->t))->run($id, self::OWNER)['state']);
        self::assertSame('closed', $this->jobs()->claim($this->a, $id, 'x')['status']);
    }

    public function testAgentPushProtocolValidatesInputAndStaysOnItsConnection(): void
    {
        $id = $this->dispatched();
        $push = new AgentPush($this->pdo, fn() => $this->t);
        $c = $push->engineering($this->a, ['op' => 'claim', 'runId' => $id, 'agent_version' => '0.2.7']);
        self::assertSame('claimed', $c['status']);
        foreach ([['op' => 'claim', 'runId' => 'zz'], ['op' => 'nope', 'runId' => $id], ['op' => 'heartbeat', 'runId' => $id, 'token' => 'x']] as $bad) {
            try {
                $push->engineering($this->a, $bad);
                self::fail('ungültig');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $push->engineering($this->b, ['op' => 'heartbeat', 'runId' => $id, 'token' => $c['token']]);
    }

    public function testFinishPersistsStepsAndPlaceholderReportsOnEarlyAbortWithoutPass(): void
    {
        $id = $this->dispatched();
        $c = $this->jobs()->claim($this->a, $id, 'x');
        $this->jobs()->draft($this->a, $id, $c['token'], 'tst-eng-jobs', $this->cat());
        $steps = [['step' => 'probe', 'iteration' => 0, 'state' => 'ok', 'ms' => 12], ['step' => 'nichtbekannt', 'state' => 'ok'], ['step' => 'dryrun', 'iteration' => 1, 'state' => 'failed', 'error' => 'internal_error']];
        $r = $this->jobs()->finish($this->a, $id, $c['token'], 'failed', 'Abbruch', null, null, $steps);
        self::assertSame('failed', $r['state']);
        self::assertEqualsCanonicalizing(['dryrun', 'quality'], $r['placeholderReports']);
        $n = $this->pdo->query("SELECT COUNT(*) FROM eng_steps WHERE run_id = '$id'")->fetchColumn();
        self::assertSame(2, (int) $n, 'unbekannte Schrittnamen werden verworfen');
        $rows = $this->pdo->query("SELECT r.kind, r.origin, r.simulated, r.verdict FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'")->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame('server', $row['origin']);
            self::assertSame(1, (int) $row['simulated']);
            self::assertNotSame('pass', $row['verdict']);
        }
    }

    public function testNonCriticalWarningNeedsReasonedAdminDecisionBoundToHashAndCriticalNeverWaivable(): void
    {
        $id = $this->dispatched();
        $c = $this->jobs()->claim($this->a, $id, 'x');
        $d = $this->jobs()->draft($this->a, $id, $c['token'], 'tst-eng-jobs', $this->cat());
        $f = [['id' => 's1:freshness_days', 'verdict' => 'warn', 'severity' => 'warning', 'scope' => 's1', 'detail' => 'News 241 Tage'], ['id' => 'security:x', 'verdict' => 'fail', 'critical' => true]];
        $r = $this->jobs()->report($this->a, $id, $c['token'], $d['version'], $d['configHash'], 'quality', [], [$f[0]], true, 'idem-w-0001-abcdef');
        self::assertSame('warn', $r['verdict'], 'Warnung allein ergibt weder pass noch fail');
        $store = new EngineeringStore($this->pdo, fn() => $this->t);
        $draftId = (int) $this->pdo->query("SELECT id FROM eng_drafts WHERE run_id = '$id' ORDER BY version DESC LIMIT 1")->fetchColumn();
        $ready = (new EngineeringReadiness($this->pdo))->assess($draftId, $d['configHash']);
        self::assertSame('conditional', $ready['activationReadiness']);
        self::assertNotSame('pass', $ready['technicalQuality'], 'fehlende Nachweise und Warnung: nie pass');
        self::assertTrue($ready['submittable'], 'Warnung blockiert das Einreichen nicht');
        foreach ([['s1:freshness_days', 'kurz'], ['security:x', 'Begründung ist lang genug']] as [$fid, $why]) {
            try {
                $store->waive($draftId, $d['configHash'], $fid, $why, 'admin-oid');
                self::fail('unzulässig akzeptiert: ' . $fid);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            $store->waive($draftId, str_repeat('b', 64), 's1:freshness_days', 'Saisonende, Daten historisch', 'admin-oid');
            self::fail('falscher Hash');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('stale_hash', $e->getMessage());
        }
        $store->waive($draftId, $d['configHash'], 's1:freshness_days', 'Saisonende, Daten historisch', 'admin-oid');
        $after = (new EngineeringReadiness($this->pdo))->assess($draftId, $d['configHash']);
        self::assertSame(1, $after['acceptedWarnings']);
        self::assertSame([], $after['qualityWarnings']);
    }

    public function testDraftKeepsSourceFreshnessLosslessAndAnswersItBackToTheAgent(): void
    {
        $id = $this->dispatched();
        $c = $this->jobs()->claim($this->a, $id, 'x');
        $cat = $this->cat();
        $cat['sources'][0]['freshness'] = ['kind' => 'news', 'basis' => 'published', 'maxAgeDays' => 365, 'severity' => 'warning'];
        $d = $this->jobs()->draft($this->a, $id, $c['token'], 'tst-eng-jobs', $cat);
        $stored = (new EngineeringStore($this->pdo, fn() => $this->t))->draftBy($id, (int) $d['version']);
        self::assertSame(['kind' => 'news', 'maxAgeDays' => 365, 'basis' => 'published', 'severity' => 'warning'], $stored['config']['sources'][0]['freshness']);
    }
}
