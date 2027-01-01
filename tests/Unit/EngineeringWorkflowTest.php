<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, EngineeringJobs, EngineeringMonitor, EngineeringStore};
use BlogSite\Mcp\McpServer;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ADR-CATALOG-030, AP13/AP15: Monitor → Auftrag → Übernahme → Zuweisung → Test → Überblick → Freigabeantrag über MCP. Nur synthetische Daten, eigene Testverbindung. */
final class EngineeringWorkflowTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private McpServer $srv;
    private int $conn = 0;
    private const A = ['oid' => 'tst-eng-wf-a', 'kind' => 'personal', 'scopes' => ['engineering:propose']];
    private const B = ['oid' => 'tst-eng-wf-b', 'kind' => 'personal', 'scopes' => ['engineering:propose']];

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
        $this->srv = new McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => $this->t), fn() => true, fn() => null, null, null, function (...$a): void {
        });
        $this->clean();
        // Testverbindung, die vor echten Runtimes sortiert („0…“): Befehle dieses Tests gehen nie an eine echte Runtime
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['0test-engwf-' . bin2hex(random_bytes(2))]);
        $this->conn = (int) $this->pdo->lastInsertId();
        // Bereite Testruntime (ADR-CONNECT-021): Heartbeat leicht in der Zukunft, damit sie bei Gleichstand vor einer echten Runtime gewählt wird
        $this->pdo->prepare("INSERT INTO connect_runtime (connection_id, reported_at, agent_version, commands_supported, scheduler_state, outbox_pending, outbox_failed) VALUES (?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), '0.2.7', 'engineering.run,catalog.probe', 'running', 0, 0)")->execute([$this->conn]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        foreach ($this->pdo->query("SELECT id FROM eng_runs WHERE owner LIKE 'tst-eng-wf-%' OR idem_key IN (SELECT idem_key FROM eng_runs WHERE goal LIKE '%tst-eng-wf-cat%')")->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $this->pdo->exec("DELETE r FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_runs WHERE id = '$id'");
        }
        $this->pdo->exec("DELETE FROM connect_commands WHERE created_by LIKE 'tst-eng-wf-%'");
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE '0test-engwf-%'");
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key = 'tst-eng-wf-cat'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key = 'tst-eng-wf-cat'");
    }

    /** @return array<string,mixed> */
    private function def(): array
    {
        return ['schemaVersion' => 1, 'id' => 'tst-eng-wf-cat', 'name' => 'WF', 'visibility' => 'public', 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'enabled' => false, 'trust' => 'official']]];
    }

    /** @param array<string,mixed> $args @param array<string,mixed> $auth @return array<string,mixed> */
    private function ok(string $tool, array $args, array $auth = self::A): array
    {
        $r = $this->srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]), $auth)[1] ?? [];
        self::assertArrayNotHasKey('error', $r, $tool . ' ' . json_encode($r));
        self::assertFalse((bool) ($r['result']['isError'] ?? false), $tool . ' ' . json_encode($r['result'] ?? []));
        return $r['result']['structuredContent'] ?? [];
    }

    private function failed(string $tool, array $args, array $auth = self::A): bool
    {
        $r = $this->srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]), $auth)[1] ?? [];
        return isset($r['error']) || (bool) ($r['result']['isError'] ?? false);
    }

    public function testMonitorFindingBecomesALimitedJobThatAnExternalAgentAdoptsRunsRetestsAndSubmits(): void
    {
        $repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $repo->save($this->def(), 'test');
        $active = $this->pdo->query("SELECT current_version FROM catalogs WHERE catalog_key = 'tst-eng-wf-cat'")->fetchColumn();
        $mon = new EngineeringMonitor($this->pdo, fn() => $this->t);
        $made = $mon->propose([['catalog' => 'tst-eng-wf-cat', 'findings' => [['id' => 'source_error', 'detail' => '1 von 1 Quelle(n) fehlerhaft']]]]);
        $id = $made[0]['runId'];
        // begrenzt und idempotent
        $run = (new EngineeringStore($this->pdo, fn() => $this->t))->run($id, EngineeringMonitor::OWNER);
        self::assertSame(['maxIterations' => 3, 'maxRequests' => 60, 'maxSeconds' => 300], $run['budget']);
        self::assertTrue($mon->propose([['catalog' => 'tst-eng-wf-cat', 'findings' => [['id' => 'source_error', 'detail' => 'x']]]])[0]['reused']);
        // fremder Agent sieht ihn nur als übernehmbar, kann ihn aber nicht lesen oder starten
        $l = $this->ok('engineering_list', [], self::A);
        self::assertContains($id, array_column($l['adoptable'], 'runId'));
        self::assertTrue($this->failed('engineering_overview', ['runId' => $id], self::A));
        self::assertTrue($this->failed('engineering_dispatch', ['runId' => $id], self::A));
        // Übernahme: nur einmal
        $this->ok('engineering_adopt', ['runId' => $id], self::A);
        self::assertTrue($this->failed('engineering_adopt', ['runId' => $id], self::B));
        self::assertNotContains($id, array_column($this->ok('engineering_list', [], self::B)['adoptable'], 'runId'));
        // Zuweisung ohne Freigabe echter Abrufe = Fixtures; Seed ist die aktive Definition
        $d = $this->ok('engineering_dispatch', ['runId' => $id], self::A);
        self::assertTrue($d['dispatched']);
        self::assertSame('fixture', $d['mode']);
        $j = new EngineeringJobs($this->pdo, fn() => $this->t);
        $c = $j->claim($this->conn, $id, '0.2.7');
        self::assertSame('claimed', $c['status']);
        self::assertSame('tst-eng-wf-cat', $c['seed']['id'], 'Ausgangskonfiguration = aktive Definition (nur gelesen)');
        self::assertSame(['https://example.org/feed.xml'], $c['input']['urls']);
        // Agent liefert Entwurf + Berichte
        $draft = $this->def();
        $draft['name'] = 'WF verbessert';
        $v = $j->draft($this->conn, $id, $c['token'], 'tst-eng-wf-cat', $draft);
        $j->report($this->conn, $id, $c['token'], $v['version'], $v['configHash'], 'dryrun', ['x' => 1], [['id' => 'stage:parsing', 'verdict' => 'pass'], ['id' => 'stage:mcp', 'verdict' => 'unknown']], true, 'idem-wf-dryrun-001');
        $j->finish($this->conn, $id, $c['token'], 'done', 'Qualitätsziele erreicht.');
        // Ein Aufruf: Überblick sagt, was fehlt
        $o = $this->ok('engineering_overview', ['runId' => $id]);
        self::assertSame(['quality'], $o['missingReports']);
        self::assertFalse($o['submittable']);
        self::assertTrue($o['reports'][0]['simulated']);
        self::assertSame('agent', $o['reports'][0]['origin']);
        self::assertSame(1, $o['draft']['version']);
        self::assertContains('stage:mcp', array_column($o['openFindings'], 'id'));
        // Erneut testen (Version) → Zuweisung auf Entwurfsseed, Budget kumulativ
        $d2 = $this->ok('engineering_dispatch', ['runId' => $id, 'version' => 1]);
        self::assertTrue($d2['dispatched']);
        $c2 = $j->claim($this->conn, $id, '0.2.7');
        self::assertSame('WF verbessert', $c2['seed']['name'], 'Seed ist die getestete Entwurfsversion');
        self::assertSame(1, $c2['attempt'], 'Versuche zählen je Zuweisung');
        $j->report($this->conn, $id, $c2['token'], 1, $v['configHash'], 'quality', ['verdict' => 'unknown'], [['id' => 'source:reachable', 'verdict' => 'pass'], ['id' => 'component:mcp', 'verdict' => 'unknown']], false, 'idem-wf-quality-001');
        $j->finish($this->conn, $id, $c2['token'], 'done', null);
        $o2 = $this->ok('engineering_overview', ['runId' => $id]);
        self::assertSame([], $o2['missingReports']);
        self::assertTrue($o2['submittable']);
        $s = $this->ok('draft_submit', ['runId' => $id, 'version' => 1]);
        self::assertSame('submitted', $s['status']);
        // Cockpit: Auftrag, Fortschritt, Herkunft/simuliert, Versionsverlauf; Seite rendert ohne Fehler
        $act = new \BlogSite\Catalog\EngineeringActivator($this->pdo, fn() => $this->t);
        $draftId = (int) $this->pdo->query("SELECT id FROM eng_drafts WHERE run_id = '$id' AND version = 1")->fetchColumn();
        $det = $act->detail($draftId);
        self::assertSame('fixture', $det['job']['mode']);
        self::assertTrue($det['job']['dispatched']);
        self::assertSame('agent', $det['reports']['dryrun']['origin']);
        self::assertTrue($det['reports']['dryrun']['simulated']);
        self::assertFalse($det['reports']['quality']['simulated']);
        self::assertCount(1, $det['versions']);
        self::assertContains($id, array_column($act->runs(50), 'id'));
        $html = \BlogSite\View::render('freigaben', ['csrf' => 'x', 'message' => null, 'ok' => true, 'canManage' => true, 'queue' => $act->queue(), 'jobs' => $act->runs(15), 'detail' => $det, 'monitorRuns' => []]);
        self::assertStringContainsString('Aufträge', $html);
        self::assertStringContainsString('enthält simulierte Stufen', $html);
        self::assertStringContainsString('real verarbeitet', $html);
        self::assertStringContainsString('Fixtures/Replay', $html);
        // Aktive Konfiguration blieb unverändert
        self::assertEquals($active, $this->pdo->query("SELECT current_version FROM catalogs WHERE catalog_key = 'tst-eng-wf-cat'")->fetchColumn());
        self::assertSame('WF', $repo->get('tst-eng-wf-cat')['definition']['name']);
    }

    public function testStartWithUrlsDispatchesInOneCallAndLiveNeedsExplicitApprovalPerJob(): void
    {
        $r = $this->ok('engineering_start', ['goal' => 'Apple Security Releases prüfen', 'catalogId' => 'tst-eng-wf-cat', 'urls' => ['https://example.org/feed.xml'], 'idempotencyKey' => 'wf-start-1']);
        self::assertTrue($r['dispatched']);
        self::assertSame('fixture', $r['mode']);
        $cmds = $this->pdo->query("SELECT COUNT(*) FROM connect_commands WHERE kind = 'engineering.run' AND connection_id = {$this->conn}")->fetchColumn();
        self::assertSame(1, (int) $cmds);
        self::assertSame('fixture', json_decode((string) $this->pdo->query("SELECT input FROM eng_runs WHERE id = '{$r['id']}'")->fetchColumn(), true)['mode']);
        $again = $this->ok('engineering_start', ['goal' => 'Apple Security Releases prüfen', 'catalogId' => 'tst-eng-wf-cat', 'urls' => ['https://example.org/feed.xml'], 'idempotencyKey' => 'wf-start-1']);
        self::assertFalse($again['dispatched'], 'idempotent: kein zweiter Befehl');
        $live = $this->ok('engineering_start', ['goal' => 'Live-Lauf Test', 'catalogId' => 'tst-eng-wf-cat', 'urls' => ['https://example.org/feed.xml'], 'allowLive' => true, 'idempotencyKey' => 'wf-start-2']);
        self::assertSame('live', $live['mode']);
    }

    /** P0 (ACE-01): dynamische URL-Schlüssel in fixtures/alternatives werden typisiert akzeptiert – in engineering_start und engineering_dispatch. */
    public function testFixturesWithUrlKeysAreAcceptedByStartAndDispatchAndStayOffline(): void
    {
        $fx = ['https://developer.apple.com/news/rss/news.rss' => ['status' => 200, 'headers' => ['content-type' => 'application/rss+xml'], 'body' => '<rss><channel><item><title>x</title></item></channel></rss>'],
            'https://support.apple.com/en-us/100100' => ['body' => '<html><body>HT</body></html>']];
        $alt = ['apple-news' => ['https://developer.apple.com/news/releases/rss/releases.rss']];
        $r = $this->ok('engineering_start', ['goal' => 'Apple Fixtures', 'catalogId' => 'tst-eng-wf-cat', 'urls' => ['https://developer.apple.com/news/rss/news.rss'], 'fixtures' => $fx, 'alternatives' => $alt, 'idempotencyKey' => 'wf-fx-1']);
        self::assertTrue($r['dispatched']);
        self::assertSame('fixture', $r['mode']);
        $in = json_decode((string) $this->pdo->query("SELECT input FROM eng_runs WHERE id = '{$r['id']}'")->fetchColumn(), true);
        self::assertSame($fx, $in['fixtures']);
        self::assertSame($alt, $in['alternatives']);
        self::assertSame('fixture', $in['mode']);
        $d = $this->ok('engineering_dispatch', ['runId' => $r['id'], 'fixtures' => $fx + ['https://example.org/more' => ['status' => 404, 'body' => '']], 'alternatives' => $alt]);
        self::assertSame('fixture', $d['mode'] ?? 'fixture');
    }

    public function testDynamicMapsRejectEverythingOutsideTheirSchema(): void
    {
        $base = ['goal' => 'Apple', 'catalogId' => 'tst-eng-wf-cat'];
        $cases = [
            'unbekanntes Feld außerhalb der Map' => ['extraField' => 1],
            'URL-Schlüssel ohne http(s)' => ['fixtures' => ['file:///etc/passwd' => ['body' => 'x']]],
            'Schlüssel ohne Schema' => ['fixtures' => ['developer.apple.com' => ['body' => 'x']]],
            'Schlüssel mit Leerzeichen' => ['fixtures' => ['https://a.example/ x' => ['body' => 'x']]],
            'unbekanntes Feld im Fixture-Eintrag' => ['fixtures' => ['https://a.example/x' => ['body' => 'x', 'url' => 'https://evil.example']]],
            'Body fehlt' => ['fixtures' => ['https://a.example/x' => ['status' => 200]]],
            'Body kein Text' => ['fixtures' => ['https://a.example/x' => ['body' => ['x']]]],
            'Status außerhalb' => ['fixtures' => ['https://a.example/x' => ['status' => 99, 'body' => '']]],
            'Status kein Integer' => ['fixtures' => ['https://a.example/x' => ['status' => '200', 'body' => '']]],
            'Header kein Text' => ['fixtures' => ['https://a.example/x' => ['headers' => ['x-a' => 1], 'body' => '']]],
            'Header-Name ungültig' => ['fixtures' => ['https://a.example/x' => ['headers' => ['x a' => 'b'], 'body' => '']]],
            'Body zu groß' => ['fixtures' => ['https://a.example/x' => ['body' => str_repeat('a', 400001)]]],
            'Eintrag statt Objekt eine Liste' => ['fixtures' => ['https://a.example/x' => ['a', 'b']]],
            'Alternativen: Wert kein Array' => ['alternatives' => ['apple-news' => 'https://a.example/x']],
            'Alternativen: zu viele Adressen' => ['alternatives' => ['apple-news' => array_fill(0, 6, 'https://a.example/x')]],
            'Alternativen: Schlüssel ungültig' => ['alternatives' => ['a b' => ['https://a.example/x']]],
            'Alternativen: Adresse kein Text' => ['alternatives' => ['apple-news' => [1]]],
        ];
        foreach ($cases as $label => $extra) {
            self::assertTrue($this->failed('engineering_start', $base + $extra), 'start: ' . $label);
            self::assertTrue($this->failed('engineering_dispatch', ['runId' => 'X'] + $extra), 'dispatch: ' . $label);
        }
        $many = [];
        for ($i = 0; $i < 61; $i++) {
            $many['https://a.example/' . $i] = ['body' => ''];
        }
        self::assertTrue($this->failed('engineering_start', $base + ['fixtures' => $many]), 'mehr als 60 Fixtures');
        $big = [];
        for ($i = 0; $i < 6; $i++) {
            $big['https://a.example/' . $i] = ['body' => str_repeat('a', 400000)];
        }
        self::assertTrue($this->failed('engineering_start', $base + ['fixtures' => $big]), 'Gesamtgröße über 2 000 000 Zeichen');
        $r = $this->srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'engineering_start', 'arguments' => $base + ['fixtures' => ['https://a.example/x' => ['body' => 'x', 'url' => 'u']]]]]), self::A)[1];
        self::assertStringContainsString('unbekanntes Feld url', json_encode($r, JSON_UNESCAPED_UNICODE), 'verständliche Fehlermeldung mit Pfad');
    }

    public function testLargeFixtureSetSurvivesStorageUnchanged(): void
    {
        $fx = [];
        for ($i = 0; $i < 6; $i++) {
            $fx['https://developer.apple.com/doc/' . $i] = ['body' => str_repeat('ä<p>Security Update</p>', 12000)]; // je > 200 KB, insgesamt > 1,2 MB (früher TEXT mit 64 KiB)
        }
        $r = $this->ok('engineering_start', ['goal' => 'Große Fixtures', 'catalogId' => 'tst-eng-wf-cat', 'urls' => ['https://developer.apple.com/doc/0'], 'fixtures' => $fx, 'idempotencyKey' => 'wf-fx-big']);
        $in = json_decode((string) $this->pdo->query("SELECT input FROM eng_runs WHERE id = '{$r['id']}'")->fetchColumn(), true);
        self::assertSame($fx, $in['fixtures'], 'Fixtures werden vollständig gespeichert');
    }

    /** ACE-02 über den echten MCP-Weg: draft_diff zeigt die Änderung von enrichment.enabled mit Pfad und Werten (früher nur „Regeln: 1 → 1“). */
    public function testDraftDiffReportsSemanticChangesOverMcp(): void
    {
        $def = $this->def() + ['enrichment' => ['enabled' => false, 'rules' => []]];
        $def['schemaVersion'] = 2;
        (new CatalogRepository($this->pdo, fn() => $this->t))->save($def, 'test');
        $run = $this->ok('engineering_start', ['goal' => 'Diff prüfen', 'idempotencyKey' => 'wf-diff-1']);
        $draft = $def;
        $draft['enrichment']['enabled'] = true;
        $draft['sources'][0]['trust'] = 'community';
        $draft['name'] = 'WF 2';
        $this->ok('draft_save', ['runId' => $run['id'], 'kind' => 'catalog', 'target' => 'tst-eng-wf-cat', 'json' => json_encode($draft)]);
        $d = $this->ok('draft_diff', ['runId' => $run['id']]);
        $by = array_column($d['entries'], null, 'path');
        self::assertSame(['aus', 'an'], [$by['enrichment.enabled']['before'], $by['enrichment.enabled']['after']]);
        self::assertSame('Anreicherungsstatus', $by['enrichment.enabled']['area']);
        self::assertSame('Quellen', $by['sources[s1].trust']['area']);
        self::assertTrue($by['sources[s1].trust']['security']);
        self::assertSame('Allgemein', $by['name']['area']);
        self::assertGreaterThanOrEqual(1, $d['summary']['security']);
        self::assertContains('[Anreicherungsstatus] Anreicherung aktiv: aus → an (sicherheitsrelevant)', $d['changes']);
        self::assertStringNotContainsString('Anreicherungsregeln: 1 → 1', json_encode($d));
    }

    public function testToolSchemaDescribesFixtureMapsForClients(): void
    {
        $list = $this->srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']), self::A)[1]['result']['tools'] ?? [];
        foreach ($list as $t) {
            if (in_array($t['name'], ['engineering_start', 'engineering_dispatch'], true)) {
                $fx = $t['inputSchema']['properties']['fixtures'];
                self::assertSame(['status', 'headers', 'body'], array_keys($fx['additionalProperties']['properties']));
                self::assertFalse($fx['additionalProperties']['additionalProperties']);
                self::assertSame(60, $fx['maxProperties']);
                self::assertSame('array', $t['inputSchema']['properties']['alternatives']['additionalProperties']['type']);
            }
        }
    }

    public function testHeartbeatBudgetStopsRunsAndExhaustedRunsCannotBeRedispatched(): void
    {
        $id = $this->ok('engineering_start', ['goal' => 'Budgettest abc', 'catalogId' => 'tst-eng-wf-cat', 'urls' => ['https://example.org/feed.xml'], 'budget' => ['maxRequests' => 5], 'idempotencyKey' => 'wf-b'])['id'];
        $j = new EngineeringJobs($this->pdo, fn() => $this->t);
        $c = $j->claim($this->conn, $id, 'x');
        self::assertSame('budget', $j->heartbeat($this->conn, $id, $c['token'], ['used' => ['requests' => 6]])['stop']);
        $j->finish($this->conn, $id, $c['token'], 'exhausted', 'budget_exhausted: maxRequests 5 überschritten.');
        self::assertTrue($this->failed('engineering_dispatch', ['runId' => $id]), 'erschöpfte Läufe bleiben beendet');
        self::assertSame('exhausted', $this->ok('engineering_status', ['runId' => $id])['run']['state']);
    }
}
