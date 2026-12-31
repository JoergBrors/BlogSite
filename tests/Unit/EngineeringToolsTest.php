<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Mcp\{EngineeringTools, McpServer, Tokens};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ADR-CATALOG-030, AP4: Entwurfswerkzeuge über MCP – Berechtigungen, Isolation, Idempotenz, keine Aktivierung. Nur synthetische Daten. */
final class EngineeringToolsTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private McpServer $srv;
    /** @var list<array<int,?string>> */
    private array $audit = [];
    private const A = ['oid' => 'tst-eng-a', 'kind' => 'personal', 'scopes' => ['engineering:propose']];
    private const B = ['oid' => 'tst-eng-b', 'kind' => 'personal', 'scopes' => ['engineering:propose']];

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM eng_runs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 064.');
        }
        $this->t = new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC'));
        $this->srv = new McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => $this->t), fn() => true, fn() => null, null, null, function (...$a): void {
            $this->audit[] = $a;
        });
        $this->clean();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        foreach ($this->pdo->query("SELECT id FROM eng_runs WHERE owner LIKE 'tst-eng-%'")->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $this->pdo->exec("DELETE a FROM eng_approvals a JOIN eng_drafts d ON d.id = a.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE r FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_steps WHERE run_id = '$id'");
        }
        $this->pdo->exec("DELETE FROM eng_runs WHERE owner LIKE 'tst-eng-%'");
        $this->pdo->exec("DELETE FROM connect_commands WHERE created_by LIKE 'tst-eng-%'");
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-eng-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-eng-%'");
    }

    /** @param array<string,mixed> $args @param array<string,mixed> $auth @return array<string,mixed> */
    private function call(string $tool, array $args, array $auth = self::A): array
    {
        return $this->srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]), $auth)[1] ?? [];
    }

    /** @return array<string,mixed> */
    private function ok(string $tool, array $args, array $auth = self::A): array
    {
        $r = $this->call($tool, $args, $auth);
        self::assertArrayNotHasKey('error', $r, $tool . ' ' . json_encode($r));
        self::assertFalse((bool) ($r['result']['isError'] ?? false), $tool . ' ' . json_encode($r['result'] ?? []));
        return $r['result']['structuredContent'] ?? [];
    }

    private function failed(array $r): bool
    {
        return isset($r['error']) || (bool) ($r['result']['isError'] ?? false);
    }

    /** @return array<string,mixed> */
    private function cat(string $name = 'T'): array
    {
        return ['schemaVersion' => 1, 'id' => 'tst-eng-cat', 'name' => $name, 'visibility' => 'public', 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'enabled' => false, 'trust' => 'official']]];
    }

    public function testScopeIsPersonalAdminOnlyAndNeverOffered(): void
    {
        self::assertArrayHasKey('engineering:propose', Tokens::SCOPES);
        self::assertNotContains('engineering:propose', Tokens::oauthScopes());
        foreach (EngineeringTools::TOOLS as $t) {
            self::assertSame('engineering:propose', McpServer::catalog()[$t][2], $t);
            self::assertFalse(McpServer::catalog()[$t][3], "$t ist standardmäßig aus");
        }
    }

    public function testPermissionsScopeKindAndOwnerIsolation(): void
    {
        self::assertTrue($this->failed($this->call('engineering_start', ['goal' => 'Apple Security Releases'], ['oid' => 'tst-eng-a', 'kind' => 'personal', 'scopes' => ['articles:read', 'catalog:admin']])), 'falscher Scope');
        self::assertTrue($this->failed($this->call('engineering_start', ['goal' => 'Apple Security Releases'], ['oid' => 'tst-eng-a', 'kind' => 'access', 'scopes' => ['engineering:propose']])), 'OAuth-Token nicht erlaubt');
        $run = $this->ok('engineering_start', ['goal' => 'Apple Security Releases', 'idempotencyKey' => 'k']);
        self::assertTrue($this->failed($this->call('engineering_status', ['runId' => $run['id']], self::B)), 'fremder Lauf');
        self::assertTrue($this->failed($this->call('draft_save', ['runId' => $run['id'], 'kind' => 'catalog', 'target' => 'tst-eng-cat', 'json' => json_encode($this->cat())], self::B)));
    }

    public function testFlowDraftValidateDiffSubmitWithoutActivation(): void
    {
        $run = $this->ok('engineering_start', ['goal' => 'Commvault Security', 'idempotencyKey' => 'k2']);
        self::assertSame($run['id'], $this->ok('engineering_start', ['goal' => 'Commvault Security', 'idempotencyKey' => 'k2'])['id'], 'idempotent');
        $d = $this->ok('draft_save', ['runId' => $run['id'], 'kind' => 'catalog', 'target' => 'tst-eng-cat', 'json' => json_encode($this->cat())]);
        self::assertSame(1, $d['version']);
        self::assertSame($d['version'], $this->ok('draft_save', ['runId' => $run['id'], 'kind' => 'catalog', 'target' => 'tst-eng-cat', 'json' => json_encode($this->cat())])['version'], 'unverändert = keine neue Version');
        self::assertTrue($this->failed($this->call('draft_submit', ['runId' => $run['id']])), 'ohne Bericht kein Antrag');
        $v = $this->ok('draft_validate', ['runId' => $run['id']]);
        self::assertContains($v['verdict'], ['pass', 'unknown']);
        $d2 = $this->ok('draft_save', ['runId' => $run['id'], 'kind' => 'catalog', 'target' => 'tst-eng-cat', 'json' => json_encode($this->cat('Neu'))]);
        self::assertSame(2, $d2['version']);
        self::assertTrue($this->failed($this->call('draft_submit', ['runId' => $run['id']])), 'Bericht gehört zur alten Konfiguration');
        $this->ok('draft_validate', ['runId' => $run['id']]);
        $diff = $this->ok('draft_diff', ['runId' => $run['id'], 'fromVersion' => 1]);
        self::assertNotEmpty($diff['changes']);
        $s = $this->ok('draft_submit', ['runId' => $run['id']]);
        self::assertSame('submitted', $s['status']);
        self::assertSame(2, count($this->ok('draft_list', ['runId' => $run['id']])['drafts']));
        self::assertSame('Neu', $this->ok('draft_get', ['runId' => $run['id']])['config']['name']);
        self::assertArrayNotHasKey('config', $this->ok('draft_get', ['runId' => $run['id'], 'detail' => 'summary']));
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM catalogs WHERE catalog_key = 'tst-eng-cat'")->fetchColumn(), 'nichts aktiviert/angelegt');
        self::assertNotEmpty(array_filter($this->audit, fn($a) => str_starts_with((string) $a[0], 'engineering.')), 'Audit');
    }

    public function testUnsupportedAndUnsafeConfigurationIsRejectedAndNothingStored(): void
    {
        $run = $this->ok('engineering_start', ['goal' => 'Azure Updates', 'idempotencyKey' => 'k3']);
        $bad = $this->cat();
        $bad['sources'][0]['type'] = 'html';
        self::assertTrue($this->failed($this->call('draft_save', ['runId' => $run['id'], 'kind' => 'catalog', 'target' => 'tst-eng-cat', 'json' => json_encode($bad)])));
        $bad = $this->cat();
        $bad['sources'][0]['apiKey'] = 'geheim';
        self::assertTrue($this->failed($this->call('draft_save', ['runId' => $run['id'], 'kind' => 'catalog', 'target' => 'tst-eng-cat', 'json' => json_encode($bad)])), 'Zugangsdaten im Entwurf');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM eng_drafts WHERE run_id = '{$run['id']}'")->fetchColumn());
        self::assertTrue($this->failed($this->call('draft_save', ['runId' => $run['id'], 'kind' => 'catalog', 'target' => 'anderes-ziel', 'json' => json_encode($this->cat())])), 'ID ≠ Ziel');
    }

    public function testPauseResumeCancelAndReportsNeverMarkMissingAsPassed(): void
    {
        $run = $this->ok('engineering_start', ['goal' => 'Azure Updates', 'idempotencyKey' => 'k5']);
        $this->pdo->prepare("UPDATE eng_runs SET state = 'paused' WHERE id = ?")->execute([$run['id']]);
        self::assertSame('running', $this->ok('engineering_resume', ['runId' => $run['id']])['state']);
        self::assertTrue($this->failed($this->call('engineering_resume', ['runId' => $run['id']], self::B)), 'fremder Lauf');
        $d = $this->ok('draft_save', ['runId' => $run['id'], 'kind' => 'catalog', 'target' => 'tst-eng-cat', 'json' => json_encode($this->cat())]);
        $rep = $this->ok('quality_report_get', ['runId' => $run['id']]);
        self::assertSame(['config', 'dryrun', 'quality'], $rep['missing'], 'ohne Berichte: nichts nachgewiesen');
        $this->ok('draft_validate', ['runId' => $run['id']]);
        $rep = $this->ok('quality_report_get', ['runId' => $run['id'], 'detail' => 'standard']);
        self::assertSame(['dryrun', 'quality'], $rep['missing']);
        self::assertTrue($rep['reports'][0]['currentConfig']);
        $this->ok('draft_save', ['runId' => $run['id'], 'kind' => 'catalog', 'target' => 'tst-eng-cat', 'json' => json_encode($this->cat('Neu'))]);
        self::assertSame(['config', 'dryrun', 'quality'], $this->ok('quality_report_get', ['runId' => $run['id']])['missing'], 'neue Version: alte Berichte gelten nicht');
        self::assertSame('cancelled', $this->ok('engineering_cancel', ['runId' => $run['id']])['state']);
        self::assertTrue($this->failed($this->call('engineering_resume', ['runId' => $run['id']])), 'abgebrochen bleibt abgebrochen');
        unset($d);
    }

    public function testBudgetIsCappedAndSourceProbeValidatesUrlAndOwner(): void
    {
        $r = $this->ok('engineering_start', ['goal' => 'Security Radar', 'idempotencyKey' => 'k4', 'budget' => ['maxRequests' => 500]]);
        self::assertSame(500, $r['budget']['maxRequests']);
        self::assertTrue($this->failed($this->call('engineering_start', ['goal' => 'Security Radar', 'budget' => ['maxRequests' => 501]])), 'Schema begrenzt Budget');
        foreach (['http://example.org/f', 'https://user:pw@example.org/f', 'ftp://x', 'https://'] as $u) {
            self::assertTrue($this->failed($this->call('source_probe', ['url' => $u])), $u);
        }
        $p = $this->call('source_probe', ['url' => 'https://example.org/feed.xml']);
        if (!$this->failed($p)) { // nur wenn eine aktive Runtime existiert
            $id = $p['result']['structuredContent']['probeId'];
            self::assertContains($this->ok('source_probe_result', ['probeId' => $id])['state'], ['pending', 'delivered']);
            self::assertTrue($this->failed($this->call('source_probe_result', ['probeId' => $id], self::B)), 'fremde Prüfung');
        } else {
            self::assertStringContainsString('no_runtime', json_encode($p));
        }
    }
}
