<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, EnrichmentMaster, EnrichmentPlanner, EnrichmentRunProposals, EnrichmentRuns};
use BlogSite\Connect\AgentPush;
use BlogSite\Mcp\{CatalogAdminTools, McpServer, Profiles};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Reenrichment nach Aktivierung (P0 Post-Activation): Plan, Antrag, Freigabe, Scope-Abgleich. Nur synthetische Catalogs `tst-*` und eine eigene Test-Runtime. */
final class EnrichmentPostActivationTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private CatalogRepository $repo;
    private int $conn = 0;
    private int $cid = 0;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT proposal_id, plan_hash FROM enrichment_runs LIMIT 1');
            $this->pdo->query('SELECT scope_state FROM technical_documents LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 081.');
        }
        $this->t = new \DateTimeImmutable('2027-01-02 10:00:00', new \DateTimeZone('UTC'));
        $this->repo = new CatalogRepository($this->pdo, fn() => $this->t);
        $this->clean();
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['0test-enr-' . bin2hex(random_bytes(4)), ]);
        $this->conn = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO connect_runtime (connection_id, reported_at, agent_version, commands_supported, scheduler_state, outbox_pending, outbox_failed) VALUES (?, UTC_TIMESTAMP(), '0.2.9', 'enrichment.run', 'idle', 0, 0)")->execute([$this->conn]);
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
        $d['id'] = 'tst-postact';
        $d['enrichment']['enabled'] = true;
        $d['sources'][0]['enabled'] = true;
        $d['linkPolicy'] = ['enabled' => true, 'hosts' => ['example.org'], 'paths' => ['/ok/'], 'types' => ['html'], 'maxDepth' => 1, 'maxRequests' => 5];
        $this->repo->save($d, 'oid');
        $this->repo->setEnabled('tst-postact', true);
        $this->cid = (int) $this->pdo->query("SELECT id FROM catalogs WHERE catalog_key = 'tst-postact'")->fetchColumn();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM enrichment_runs WHERE catalog_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM enrichment_proposals WHERE kind = 'run' AND target LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM connect_commands WHERE connection_id IN (SELECT id FROM connect_connections WHERE name LIKE '0test-enr-%')");
        $this->pdo->exec("DELETE FROM connect_runtime WHERE connection_id IN (SELECT id FROM connect_connections WHERE name LIKE '0test-enr-%')");
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE '0test-enr-%'");
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-%'");
    }

    private function tools(): CatalogAdminTools
    {
        return new CatalogAdminTools($this->pdo, fn() => $this->t, static function (): void {
        });
    }

    private function doc(string $url): void
    {
        $this->pdo->prepare("INSERT INTO technical_documents (catalog_id, source_id, url, url_hash, title, content_type, content_hash, fetched_at) VALUES (?, 's', ?, ?, 't', 'text/html', ?, NOW())")
            ->execute([$this->cid, $url, hash('sha256', $url), hash('sha256', 'c' . $url)]);
    }

    private function oauth(): array
    {
        return ['oid' => 'tst-client', 'kind' => 'oauth', 'scopes' => ['catalog:review', 'enrichment:propose']];
    }

    public function testPlanTreatsMissingEvaluatedHashAsStaleNeverCurrent(): void
    {
        $this->pdo->prepare("INSERT INTO catalog_records (catalog_id, source_id, external_id, catalog_version, title, retrieved_at, first_seen_at, content_hash) VALUES (?, 's', 'e1', 1, 't', NOW(), NOW(), ?)")->execute([$this->cid, str_repeat('a', 64)]);
        $rid = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO catalog_enrichment_results (catalog_id, record_id, rule_id, rule_type, status, data, fetched_at, config_hash, content_hash) VALUES (?, ?, 'heise-article', 'article', 'ok', '{}', NOW(), 'abc', 'x')")->execute([$this->cid, $rid]);
        $p = (new EnrichmentPlanner($this->pdo, fn() => $this->t))->plan('tst-postact');
        $this->assertSame('STALE', $p['verdict']);
        $this->assertSame(1, $p['results']['unproven']);
        $this->assertSame(1, $p['staleReasons']['evaluation_unproven']);
        $this->assertSame(16, strlen($p['planHash']));
        $this->assertSame('stale_only', $p['recommended']['mode']);
    }

    public function testPlanHashChangesWithRulesLinkPolicyAndFactSchemasButNotWithTitle(): void
    {
        $d = (array) $this->repo->get('tst-postact')['definition'];
        $base = EnrichmentPlanner::fingerprint($d);
        $this->assertSame($base, EnrichmentPlanner::fingerprint(['name' => 'anders'] + $d));
        $e = $d;
        $e['linkPolicy']['hosts'][] = 'other.example';
        $this->assertNotSame($base, EnrichmentPlanner::fingerprint($e));
        $f = $d;
        $f['enrichment']['rules'][0]['limits']['cacheDays'] = 3;
        $this->assertNotSame($base, EnrichmentPlanner::fingerprint($f));
    }

    public function testProposeBindsVersionAndHashStartsNothingAndIsIdempotent(): void
    {
        $plan = (new EnrichmentPlanner($this->pdo, fn() => $this->t))->plan('tst-postact');
        $a = ['key' => 'tst-postact', 'baseVersion' => $plan['version'], 'planHash' => $plan['planHash'], 'mode' => 'stale_only', 'limit' => 50, 'reason' => 'Nach Aktivierung nachziehen', 'idempotencyKey' => 'k1'];
        $r = $this->tools()->run('enrichment_run_propose', $a, $this->oauth());
        $this->assertSame('pending', $r['status']);
        $this->assertFalse($r['reused']);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM enrichment_runs WHERE catalog_key = 'tst-postact'")->fetchColumn(), 'Antrag startet nichts');
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM connect_commands WHERE connection_id = {$this->conn}")->fetchColumn());
        $again = $this->tools()->run('enrichment_run_propose', $a, $this->oauth());
        $this->assertTrue($again['reused']);
        $this->assertSame($r['proposalId'], $again['proposalId']);
    }

    public function testProposeRejectsStaleBindingBadModeAndBadScope(): void
    {
        $plan = (new EnrichmentPlanner($this->pdo, fn() => $this->t))->plan('tst-postact');
        $ok = ['key' => 'tst-postact', 'baseVersion' => $plan['version'], 'planHash' => $plan['planHash'], 'mode' => 'stale_only', 'reason' => 'Begründung hier'];
        foreach ([['baseVersion' => 99], ['planHash' => '0000000000000000'], ['mode' => 'dry_run'], ['mode' => 'alles'], ['scope' => ['x' => 'y']], ['reason' => 'ab'], ['key' => 'nope-none']] as $bad) {
            try {
                $this->tools()->run('enrichment_run_propose', $bad + $ok, $this->oauth());
                $this->fail('muss abgelehnt werden: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testApprovalStartsRunOnlyWhileBindingIsUnchanged(): void
    {
        $plan = (new EnrichmentPlanner($this->pdo, fn() => $this->t))->plan('tst-postact');
        $mk = fn(string $k) => $this->tools()->run('enrichment_run_propose', ['key' => 'tst-postact', 'baseVersion' => $plan['version'], 'planHash' => $plan['planHash'], 'mode' => 'stale_only', 'reason' => 'Freigabe testen', 'idempotencyKey' => $k], $this->oauth())['proposalId'];
        $mm = new EnrichmentMaster($this->pdo, \Closure::fromCallable(fn() => $this->t));
        $id = $mk('a');
        $msg = $mm->decide($id, true, 'tst-admin');
        $this->assertStringContainsString('beauftragt', $msg);
        $run = $this->pdo->query("SELECT * FROM enrichment_runs WHERE catalog_key = 'tst-postact'")->fetch();
        $this->assertSame($id, (int) $run['proposal_id']);
        $this->assertSame($plan['planHash'], $run['plan_hash']);
        $this->assertSame($plan['version'], (int) $run['catalog_version']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM connect_commands WHERE connection_id = {$this->conn}")->fetchColumn());
        (new EnrichmentRuns($this->pdo, fn() => $this->t))->cancel($run['id'], 'tst');
        // Konfiguration ändert sich nach dem Antrag ⇒ Freigabe startet nichts
        $id2 = $mk('b');
        $d = (array) $this->repo->get('tst-postact')['definition'];
        $d['linkPolicy']['hosts'][] = 'other.example';
        $this->repo->save($d, 'oid');
        try {
            $mm->decide($id2, true, 'tst-admin');
            $this->fail('geänderter Catalog darf nicht starten');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('geändert', $e->getMessage());
        }
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM enrichment_runs WHERE catalog_key = 'tst-postact'")->fetchColumn());
    }

    public function testReconcileMarksOutOfScopeAndKeepsHistory(): void
    {
        $this->doc('https://example.org/ok/a');
        $this->doc('https://example.org/old/b');
        $pl = new EnrichmentPlanner($this->pdo, fn() => $this->t);
        $this->assertSame(['total' => 2, 'inScope' => 1, 'outOfScope' => 1, 'degraded' => 0], $pl->plan('tst-postact')['documents']);
        $r = $pl->reconcileScope('tst-postact');
        $this->assertSame(['inScope' => 1, 'outOfScope' => 1, 'changed' => 2], $r);
        $this->assertSame('out_of_scope', $this->pdo->query("SELECT scope_state FROM technical_documents WHERE url LIKE '%/old/b'")->fetchColumn());
        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM technical_documents WHERE catalog_id = {$this->cid}")->fetchColumn(), 'nie gelöscht');
        $this->assertSame(0, $pl->reconcileScope('tst-postact')['changed']);
    }

    public function testCompletedRealRunReconcilesScopeButDryRunDoesNot(): void
    {
        $this->doc('https://example.org/old/b');
        $runs = new EnrichmentRuns($this->pdo, fn() => $this->t);
        $push = new AgentPush($this->pdo, fn() => $this->t);
        $dry = $runs->request('tst-postact', 'dry_run', [], 10, 'mcp:x');
        $push->catalogs($this->conn, ['op' => 'enrich_run', 'runId' => $dry['runId'], 'catalog' => 'tst-postact', 'state' => 'completed', 'counters' => ['dryRun' => true]]);
        $this->assertNull($this->pdo->query("SELECT scope_state FROM technical_documents WHERE catalog_id = {$this->cid}")->fetchColumn());
        $real = $runs->request('tst-postact', 'stale_only', [], 10, 'mcp:x');
        $push->catalogs($this->conn, ['op' => 'enrich_run', 'runId' => $real['runId'], 'catalog' => 'tst-postact', 'state' => 'completed', 'counters' => ['processed' => 1]]);
        $this->assertSame('out_of_scope', $this->pdo->query("SELECT scope_state FROM technical_documents WHERE catalog_id = {$this->cid}")->fetchColumn());
    }

    public function testToolsAreScopedNarrowlyAndOauthCannotUseAdminWrites(): void
    {
        $tools = (new \ReflectionClassConstant(McpServer::class, 'TOOLS'))->getValue();
        $this->assertSame('catalog:review', $tools['enrichment_plan_read'][2]);
        $this->assertSame('enrichment:propose', $tools['enrichment_run_propose'][2]);
        $this->assertContains('enrichment_run_propose', CatalogAdminTools::PROPOSE);
        $this->assertNotContains('enrichment_run_propose', CatalogAdminTools::WRITE);
        $this->expectException(\InvalidArgumentException::class);
        $this->tools()->run('enrichment_request_run', ['key' => 'tst-postact', 'mode' => 'full'], $this->oauth());
    }

    public function testCockpitPanelShowsStaleCountersEscapedAndFlagsUnprovenAsStale(): void
    {
        $plan = (new EnrichmentPlanner($this->pdo, fn() => $this->t))->plan('tst-postact');
        $plan['staleReasons'] = ['evaluation_unproven' => 7, '<b>x</b>' => 1];
        $html = \BlogSite\View::render('_reenrich-plan', ['plan' => $plan]);
        $this->assertStringContainsString('Ergebnisse ohne nachgewiesenen Auswertungsstand: 7', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringContainsString($plan['planHash'], $html);
    }
}
