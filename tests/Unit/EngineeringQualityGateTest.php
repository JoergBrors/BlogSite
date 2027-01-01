<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{EngineeringJobs, EngineeringReadiness, EngineeringStore};
use BlogSite\Mcp\McpServer;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ACE-04..08 serverseitig: Telemetrie, atomarer Abschluss, vollständige Berichte (Pagination, Abschneiden), NOT_APPLICABLE, getrennte Bewertung. Nur synthetische Daten. */
final class EngineeringQualityGateTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private int $a;
    private McpServer $srv;
    private const OWNER = 'tst-eng-qg';
    private const AUTH = ['oid' => self::OWNER, 'kind' => 'personal', 'scopes' => ['engineering:propose']];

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
        $this->srv = new McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => $this->t), fn() => true, fn() => null, null, null, static function (...$a): void {
        });
        $this->clean();
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['test-engqg-' . bin2hex(random_bytes(3)), ]);
        $this->a = (int) $this->pdo->lastInsertId();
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
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-engqg-%'");
    }

    private function jobs(): EngineeringJobs
    {
        return new EngineeringJobs($this->pdo, fn() => $this->t);
    }

    /** @return array{0:string,1:string,2:array<string,mixed>} runId, token, draft */
    private function claimed(): array
    {
        $run = (new EngineeringStore($this->pdo, fn() => $this->t))->startRun(self::OWNER, 'Apple Security Releases', [], 'k-' . bin2hex(random_bytes(3)));
        $this->jobs()->dispatch($run['id'], self::OWNER, $this->a, ['catalogId' => 'tst-eng-qg', 'urls' => ['https://example.org/feed.xml'], 'mode' => 'fixture']);
        $c = $this->jobs()->claim($this->a, $run['id'], 'x');
        $cat = ['schemaVersion' => 1, 'id' => 'tst-eng-qg', 'name' => 'T', 'visibility' => 'public', 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'enabled' => false, 'trust' => 'official']]];
        return [$run['id'], $c['token'], $this->jobs()->draft($this->a, $run['id'], $c['token'], 'tst-eng-qg', $cat)];
    }

    /** @return array<string,mixed> */
    private function tool(string $name, array $args): array
    {
        $r = $this->srv->handle((string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]), self::AUTH)[1] ?? [];
        self::assertFalse($r['result']['isError'] ?? false, json_encode($r));
        return $r['result']['structuredContent'] ?? [];
    }

    private function runRow(string $id): array
    {
        return $this->pdo->query("SELECT state, progress, used, iteration FROM eng_runs WHERE id = '$id'")->fetch(\PDO::FETCH_ASSOC);
    }

    public function testFinishWritesStateUsedAndFinalProgressInOneStepAndNeverLeavesRunning(): void
    {
        [$id, $tok] = $this->claimed();
        $this->jobs()->heartbeat($this->a, $id, $tok, ['used' => ['requests' => 0, 'seconds' => 3, 'iterations' => 1, 'fixtureHits' => 12, 'wallMs' => 3100], 'progress' => ['status' => 'running', 'iteration' => 1]]);
        self::assertSame('running', json_decode($this->runRow($id)['progress'], true)['status']);
        $this->jobs()->finish($this->a, $id, $tok, 'done', 'ok', ['requests' => 0, 'seconds' => 4, 'iterations' => 2, 'fixtureHits' => 20, 'cacheHits' => 3, 'wallMs' => 4200], ['status' => 'done', 'iteration' => 2, 'steps' => 9]);
        $r = $this->runRow($id);
        self::assertSame('done', $r['state']);
        $p = json_decode($r['progress'], true);
        self::assertSame('done', $p['status']);
        self::assertTrue($p['final']);
        self::assertSame(9, $p['steps']);
        $u = json_decode($r['used'], true);
        self::assertSame([0, 20, 3, 4200, 2], [$u['requests'], $u['fixtureHits'], $u['cacheHits'], $u['wallMs'], (int) $r['iteration']]);
    }

    public function testFinishWithoutProgressStillNormalizesAndStaleRowsAreNormalizedOnRead(): void
    {
        [$id, $tok] = $this->claimed();
        $this->jobs()->heartbeat($this->a, $id, $tok, ['used' => [], 'progress' => ['status' => 'running', 'iteration' => 1]]);
        $this->jobs()->finish($this->a, $id, $tok, 'failed', 'x');
        self::assertSame('failed', json_decode($this->runRow($id)['progress'], true)['status'], 'auch ohne Fortschritt des Agents');
        self::assertSame('done', EngineeringJobs::progressFor(['status' => 'running'], 'done')['status'], 'ältere Zeile: Lesen normalisiert');
        self::assertSame('running', EngineeringJobs::progressFor(['status' => 'running'], 'running')['status']);
        $ov = $this->tool('engineering_overview', ['runId' => $id]);
        self::assertSame('failed', $ov['agent']['progress']['status']);
    }

    public function testTelemetryIsMonotonicAndSeparateFromTheBudget(): void
    {
        [$id, $tok] = $this->claimed();
        $this->jobs()->heartbeat($this->a, $id, $tok, ['used' => ['requests' => 0, 'fixtureHits' => 50, 'cacheHits' => 4, 'wallMs' => 5000]]);
        $this->jobs()->heartbeat($this->a, $id, $tok, ['used' => ['requests' => 0, 'fixtureHits' => 10, 'cacheHits' => 1, 'wallMs' => 100]]); // Rückstellversuch
        $u = json_decode($this->runRow($id)['used'], true);
        self::assertSame([0, 50, 4, 5000], [$u['requests'], $u['fixtureHits'], $u['cacheHits'], $u['wallMs']]);
        $hb = $this->jobs()->heartbeat($this->a, $id, $tok, ['used' => ['fixtureHits' => 1000000]]);
        self::assertNull($hb['stop'], 'Fixture-Zugriffe lösen nie den Budgetstopp aus');
    }

    public function testReportKeepsMeasurementsLimitsAndEvidenceAndAcceptsNotApplicable(): void
    {
        [$id, $tok, $d] = $this->claimed();
        $f = [
            ['id' => 'src:records', 'verdict' => 'pass', 'scope' => 'src', 'value' => 2, 'threshold' => 1, 'op' => 'min'],
            ['id' => 'src:freshness_days', 'verdict' => 'fail', 'scope' => 'src', 'value' => 40.5, 'threshold' => 30, 'op' => 'max', 'detail' => 'zu alt', 'evidence' => [['src' => 's1', 'id' => 'a', 'title' => 't'], ['x' => 1], ['y' => 2], ['z' => 3]]],
            ['id' => 'stage:lookup', 'verdict' => 'not_applicable', 'detail' => 'keine Lookup-Regel konfiguriert'],
            ['id' => 'component:mcp_availability', 'verdict' => 'unknown', 'value' => ['nested' => 'x'], 'op' => 'evil'],
        ];
        $r = $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], 'quality', ['findingsTotal' => 4], $f, false, 'idem-qg-0001');
        self::assertSame('fail', $r['verdict']);
        $row = $this->pdo->query("SELECT findings, metrics FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'")->fetch(\PDO::FETCH_ASSOC);
        $fs = json_decode($row['findings'], true);
        self::assertSame([2, 1, 'min'], [$fs[0]['value'], $fs[0]['threshold'], $fs[0]['op']]);
        self::assertCount(3, $fs[1]['evidence'], 'höchstens drei Belege');
        self::assertSame('not_applicable', $fs[2]['verdict']);
        self::assertArrayNotHasKey('value', $fs[3], 'Nicht-Skalare werden verworfen');
        self::assertArrayNotHasKey('op', $fs[3]);
        $m = json_decode($row['metrics'], true);
        self::assertSame([4, 4, false], [$m['findingsReceived'], $m['findingsStored'], $m['findingsTruncatedServer']]);
        $ok = $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], 'dryrun', [], [['id' => 'x', 'verdict' => 'not_applicable']], false, 'idem-qg-0002');
        self::assertSame('pass', $ok['verdict'], 'NOT_APPLICABLE macht einen Bericht weder unbekannt noch fehlerhaft');
    }

    public function testReportPaginationCountsFiltersAndTruncationFlags(): void
    {
        [$id, $tok, $d] = $this->claimed();
        $f = [];
        for ($i = 0; $i < 520; $i++) {
            $f[] = ['id' => 'c:' . $i, 'verdict' => $i % 10 === 0 ? 'unknown' : 'pass', 'scope' => 'c', 'value' => $i, 'threshold' => 1000, 'op' => 'max'];
        }
        $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], 'quality', ['findingsTotal' => 520, 'thresholds' => ['source' => ['minRecords' => 1]]], $f, false, 'idem-qg-0003');
        $g = $this->tool('quality_report_get', ['runId' => $id, 'detail' => 'standard', 'kind' => 'quality', 'limit' => 50]);
        $rep = $g['reports'][0];
        self::assertSame(500, $rep['counts']['total']);
        self::assertSame(520, $rep['counts']['sourceTotal']);
        self::assertTrue($rep['counts']['truncatedAtSource'], 'vom Server abgeschnitten: gekennzeichnet');
        self::assertSame(['total' => 500, 'returned' => 50, 'offset' => 0, 'limit' => 50, 'hasMore' => true, 'filter' => null], $rep['findingsPage']);
        self::assertSame(['minRecords' => 1], $rep['thresholds']['source']);
        $p2 = $this->tool('quality_report_get', ['runId' => $id, 'detail' => 'full', 'kind' => 'quality', 'offset' => 480, 'limit' => 50]);
        self::assertSame(20, $p2['reports'][0]['findingsPage']['returned']);
        self::assertFalse($p2['reports'][0]['findingsPage']['hasMore']);
        $u = $this->tool('quality_report_get', ['runId' => $id, 'detail' => 'standard', 'kind' => 'quality', 'verdict' => 'unknown', 'limit' => 200]);
        self::assertSame(50, $u['reports'][0]['findingsPage']['total']);
        self::assertSame(50, $u['reports'][0]['counts']['byVerdict']['unknown']);
        $s = $this->tool('quality_report_get', ['runId' => $id, 'detail' => 'summary']);
        self::assertArrayNotHasKey('findings', $s['reports'][0]);
        self::assertSame(500, $s['reports'][0]['counts']['total'], 'auch die Kurzfassung nennt die Gesamtzahl');
    }

    public function testReadinessKeepsSubmittabilityReviewCompletenessAndActivationSeparate(): void
    {
        [$id, $tok, $d] = $this->claimed();
        $rd = new EngineeringReadiness($this->pdo);
        $draftId = (int) $this->pdo->query("SELECT id FROM eng_drafts WHERE run_id = '$id'")->fetchColumn();
        $a0 = $rd->assess($draftId, $d['configHash']);
        self::assertFalse($a0['submittable']);
        self::assertSame('not_ready', $a0['activationReadiness']);
        self::assertContains('missing_report', $a0['submitBlockers']);
        // nur ein Qualitätsbericht (simuliert, mit unknown): einreichbar, aber Prüfung unvollständig und nur bedingt aktivierungsbereit
        $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], 'quality', [], [['id' => 'a', 'verdict' => 'pass'], ['id' => 'b', 'verdict' => 'unknown']], true, 'idem-qg-0004');
        $a1 = $rd->assess($draftId, $d['configHash']);
        self::assertTrue($a1['submittable']);
        self::assertFalse($a1['reviewComplete']);
        self::assertContains('missing:dryrun', $a1['reviewGaps']);
        self::assertContains('missing:config', $a1['reviewGaps']);
        self::assertSame('conditional', $a1['activationReadiness']);
        self::assertSame(1, $a1['unknownFindings']);
        self::assertTrue($a1['requiresAdmin']);
        // vollständig, aber mit simulierter MCP-Stufe ⇒ weiter bedingt
        $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], 'dryrun', ['simulatedStages' => ['mcp']], [['id' => 'stage:mcp', 'verdict' => 'unknown']], true, 'idem-qg-0005');
        $this->tool('draft_validate', ['runId' => $id]); // Konfigurationsbericht entsteht serverseitig
        $a2 = $rd->assess($draftId, $d['configHash']);
        self::assertContains('simulated:mcp', $a2['reviewGaps']);
        self::assertSame('conditional', $a2['activationReadiness']);
        // unknown-frei und ohne Lücken ⇒ ready (die Entscheidung bleibt beim Administrator)
        $this->pdo->exec("DELETE FROM eng_reports WHERE draft_id = $draftId");
        $this->tool('draft_validate', ['runId' => $id]);
        foreach (['dryrun', 'quality'] as $k => $kind) {
            $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], $kind, [], [['id' => 'a', 'verdict' => 'pass'], ['id' => 'n', 'verdict' => 'not_applicable']], false, 'idem-qg-01' . $k);
        }
        $a3 = $rd->assess($draftId, $d['configHash']);
        self::assertSame('ready', $a3['activationReadiness']);
        self::assertTrue($a3['reviewComplete']);
        // ein fehlgeschlagener Bericht JEDER Art blockiert das Einreichen, auch wenn der zuletzt gespeicherte besteht
        $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], 'dryrun', ['x' => 1], [['id' => 'stage:x', 'verdict' => 'fail']], false, 'idem-qg-0009');
        $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], 'quality', ['x' => 2], [['id' => 'a', 'verdict' => 'pass']], false, 'idem-qg-0010');
        $a4 = $rd->assess($draftId, $d['configHash']);
        self::assertSame('not_ready', $a4['activationReadiness']);
        self::assertContains('failed:dryrun', $a4['submitBlockers']);
        try {
            $this->tool('draft_submit', ['runId' => $id]);
            self::fail('fail blockiert');
        } catch (\Throwable) {
            self::assertTrue(true);
        }
    }

    public function testSubmitReturnsTheAssessmentAndNeverActivates(): void
    {
        [$id, $tok, $d] = $this->claimed();
        $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], 'quality', [], [['id' => 'a', 'verdict' => 'pass']], false, 'idem-qg-0011');
        $s = $this->tool('draft_submit', ['runId' => $id]);
        self::assertSame('submitted', $s['status']);
        self::assertSame('conditional', $s['assessment']['activationReadiness'], 'fehlende Pflichtnachweise ergeben keine uneingeschränkte Bereitschaft');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM catalogs WHERE catalog_key = 'tst-eng-qg'")->fetchColumn());
    }
}
