<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, EngineeringActivator};
use BlogSite\Mcp\{CatalogAdminTools, McpServer, OAuthServer, Profiles, Tokens};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Granulare administrative OAuth-Scopes (ADR-CONNECT-022): Modell ohne Datenbank, Regelantrag und Freigabe mit synthetischen Daten (tst-ap-*). */
final class OAuthAdminScopesTest extends TestCase
{
    private ?\PDO $pdo = null;
    private \DateTimeImmutable $t;
    /** @var list<array<int,?string>> */
    private array $audit = [];
    private const OAUTH = ['oid' => 'tst-ap-user', 'kind' => 'oauth', 'scopes' => ['enrichment:propose', 'catalog:review']];

    protected function setUp(): void
    {
        $this->t = new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC'));
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT base_version, proposal FROM eng_drafts LIMIT 1');
            $this->pdo->query('SELECT admin_scopes FROM mcp_clients LIMIT 1');
        } catch (\Throwable) {
            $this->pdo = null;
        }
        if ($this->pdo) {
            $this->clean();
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        foreach ($this->pdo->query("SELECT id FROM eng_runs WHERE owner LIKE 'tst-ap-%'")->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $this->pdo->exec("DELETE a FROM eng_approvals a JOIN eng_drafts d ON d.id = a.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE r FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_steps WHERE run_id = '$id'");
        }
        $this->pdo->exec("DELETE FROM eng_runs WHERE owner LIKE 'tst-ap-%'");
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-ap-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-ap-%'");
    }

    private function db(): \PDO
    {
        return $this->pdo ?? self::markTestSkipped('Keine Datenbank mit Migration 071.');
    }

    // ---- Modell (ohne Datenbank) ----

    public function testAdminScopesAreNeverBlanketOAuthScopes(): void
    {
        foreach (['catalog:review', 'enrichment:propose'] as $s) {
            self::assertContains($s, Profiles::CLIENT_APPROVED, $s);
            self::assertContains($s, Profiles::PRIVILEGED, $s);
            self::assertNotContains($s, Tokens::oauthScopes(), "$s wird nie ungefragt angeboten");
            self::assertContains($s, Tokens::oauthKnownScopes(), $s);
            self::assertContains($s, Profiles::SCOPE_IMPLIES['catalog:admin'] ?? [], "catalog:admin schließt $s ein");
        }
        self::assertContains('catalog:admin', Profiles::PERSONAL_ONLY, 'Schreibender Admin-Scope bleibt persönlichen Tokens vorbehalten');
        self::assertNotContains('catalog:admin', Profiles::CLIENT_APPROVED);
        self::assertNotContains('catalog:admin', Tokens::oauthKnownScopes());
    }

    public function testApprovedScopesComeOnlyFromClientApproval(): void
    {
        self::assertSame([], OAuthServer::approvedScopes([]));
        self::assertSame(['engineering:propose'], OAuthServer::approvedScopes(['engineering_approved' => 1]));
        self::assertSame(['catalog:review', 'enrichment:propose'], OAuthServer::approvedScopes(['admin_scopes' => 'catalog:review,enrichment:propose']));
        self::assertSame(['catalog:review'], OAuthServer::approvedScopes(['admin_scopes' => 'catalog:review,catalog:admin,quatsch']), 'unbekannte und persönliche Scopes sind nie freigebbar');
    }

    public function testToolsNeedTheirScopeAndOAuthCannotWrite(): void
    {
        $cat = McpServer::catalog();
        self::assertSame('enrichment:propose', $cat['enrichment_rule_propose'][2]);
        self::assertFalse($cat['enrichment_rule_propose'][3], 'standardmäßig aus');
        foreach (['catalog_update', 'catalog_rollback', 'enrichment_update_profile', 'enrichment_test'] as $w) {
            self::assertSame('catalog:admin', $cat[$w][2], "$w bleibt persönlich");
        }
        $tools = new CatalogAdminTools($this->pdo ?? new \PDO('sqlite::memory:'), fn() => $this->t, static function (...$a): void {});
        foreach (['catalog_update', 'catalog_rollback', 'enrichment_update_profile', 'enrichment_test'] as $w) {
            try {
                $tools->run($w, ['key' => 'x'], self::OAUTH);
                self::fail("$w über OAuth muss scheitern");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('persönlichen Token', $e->getMessage());
            }
        }
    }

    public function testPublicMcpStaysReadOnlyAndFreeOfAdminTools(): void
    {
        foreach (['enrichment_rule_propose', 'catalog_update', 'catalog_rollback', 'catalog_validate', 'enrichment_status'] as $t) {
            self::assertNotContains($t, \BlogSite\PublicMcp::TOOL_NAMES, $t);
        }
    }

    // ---- Regelantrag (mit Datenbank) ----

    /** @return array<string,mixed> */
    private function def(string $id, array $states): array
    {
        $rule = static fn(string $rid, bool $on): array => ['id' => $rid, 'name' => 'R ' . $rid, 'type' => 'article_url', 'enabled' => $on, 'input' => ['field' => 'canonical_url'],
            'http' => ['method' => 'GET', 'allowedHosts' => ['example.org'], 'allowedContentTypes' => ['text/html'], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2],
            'limits' => ['maxPerRun' => 10, 'cacheDays' => 7, 'minIntervalMs' => 2000], 'extract' => ['title' => true, 'identifiers' => ['cve']],
            'output' => ['target' => 'enrichment.' . str_replace('-', '_', $rid), 'includeProvenance' => true, 'persistRawBody' => false]];
        return ['schemaVersion' => 2, 'id' => $id, 'name' => 'V2', 'category' => 'other', 'visibility' => 'public',
            'sources' => [['id' => 'feed', 'name' => 'F', 'type' => 'rss', 'url' => 'https://example.org/feed', 'enabled' => false]], 'processing' => [['type' => 'normalize']],
            'enrichment' => ['enabled' => true, 'rules' => array_map($rule, array_keys($states), array_values($states))]];
    }

    private function tools(): CatalogAdminTools
    {
        return new CatalogAdminTools($this->db(), fn() => $this->t, function (...$a): void {
            $this->audit[] = $a;
        });
    }

    public function testProposalNeverActivatesAndIsBoundToVersionAndHash(): void
    {
        $repo = new CatalogRepository($this->db(), fn() => $this->t);
        $repo->save($this->def('tst-ap-a', ['rul-a' => false, 'rul-b' => true]), 'test');
        $v = (int) $repo->get('tst-ap-a')['version_no'];
        $r = $this->tools()->run('enrichment_rule_propose', ['key' => 'tst-ap-a', 'baseVersion' => $v, 'ruleId' => 'rul-a', 'action' => 'activate', 'reason' => 'Regel nach Test aktivieren', 'idempotencyKey' => 'tst-ap-k1'], self::OAUTH);
        self::assertSame('submitted', $r['status']);
        self::assertTrue($r['requestedEnabled']);
        self::assertSame($v, (int) $repo->get('tst-ap-a')['version_no'], 'Antrag ändert den Catalog nicht');
        self::assertFalse(array_column($repo->get('tst-ap-a')['definition']['enrichment']['rules'], 'enabled', 'id')['rul-a']);
        self::assertSame('mcp.rule_propose', $this->audit[0][0]);
        self::assertStringNotContainsString('token', strtolower(json_encode($this->audit)), 'keine Geheimnisse im Audit');

        $again = $this->tools()->run('enrichment_rule_propose', ['key' => 'tst-ap-a', 'baseVersion' => $v, 'ruleId' => 'rul-a', 'action' => 'activate', 'reason' => 'Regel nach Test aktivieren', 'idempotencyKey' => 'tst-ap-k1'], self::OAUTH);
        self::assertTrue($again['reused'], 'Idempotenz');

        // falscher Hash → abgelehnt; richtiger Hash → nur die beantragte Regel wird umgestellt, die andere bleibt
        $act = new EngineeringActivator($this->db(), fn() => $this->t);
        try {
            $act->approve($r['runId'], [$r['draftId'] => str_repeat('0', 64)], 'admin', null, true);
            self::fail('Hash-Bindung');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('hash_mismatch', $e->getMessage());
        }
        $act->approve($r['runId'], [$r['draftId'] => $r['configHash']], 'admin', null, true);
        $now = $repo->get('tst-ap-a');
        self::assertSame(['rul-a' => true, 'rul-b' => true], array_column($now['definition']['enrichment']['rules'], 'enabled', 'id'));
        self::assertSame($v + 1, (int) $now['version_no']);
    }

    public function testStaleBaseVersionAndUnknownRuleAreRejected(): void
    {
        $repo = new CatalogRepository($this->db(), fn() => $this->t);
        $repo->save($this->def('tst-ap-b', ['rul-a' => true]), 'test');
        $v = (int) $repo->get('tst-ap-b')['version_no'];
        foreach ([['baseVersion' => $v + 5, 'ruleId' => 'rul-a', 'm' => 'Versionskonflikt'], ['baseVersion' => $v, 'ruleId' => 'gibtsnicht', 'm' => 'existiert in diesem Catalog nicht']] as $c) {
            try {
                $this->tools()->run('enrichment_rule_propose', ['key' => 'tst-ap-b', 'baseVersion' => $c['baseVersion'], 'ruleId' => $c['ruleId'], 'action' => 'deactivate', 'reason' => 'Regel abschalten'], self::OAUTH);
                self::fail($c['m']);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($c['m'], $e->getMessage());
            }
        }
        // Antrag, dann Catalog ändert sich → Freigabe scheitert mit version_conflict
        $r = $this->tools()->run('enrichment_rule_propose', ['key' => 'tst-ap-b', 'baseVersion' => $v, 'ruleId' => 'rul-a', 'action' => 'deactivate', 'reason' => 'Regel abschalten'], self::OAUTH);
        $repo->save($this->def('tst-ap-b', ['rul-a' => true, 'rul-b' => false]), 'test');
        try {
            (new EngineeringActivator($this->db(), fn() => $this->t))->approve($r['runId'], [$r['draftId'] => $r['configHash']], 'admin', null, true);
            self::fail('version_conflict');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('version_conflict', $e->getMessage());
        }
    }

    public function testRollbackRestoresRuleConfigurationButNotActivationState(): void
    {
        $repo = new CatalogRepository($this->db(), fn() => $this->t);
        $repo->save($this->def('tst-ap-c', ['rul-a' => false]), 'test');
        $d2 = $this->def('tst-ap-c', ['rul-a' => true]);
        $d2['enrichment']['rules'][0]['limits']['maxPerRun'] = 99;
        $repo->save($d2, 'test');
        $v = (int) $repo->get('tst-ap-c')['version_no'];
        $r = $this->tools()->run('enrichment_rule_propose', ['key' => 'tst-ap-c', 'baseVersion' => $v, 'ruleId' => 'rul-a', 'action' => 'rollback', 'toVersion' => $v - 1, 'reason' => 'Limit zurücksetzen'], self::OAUTH);
        (new EngineeringActivator($this->db(), fn() => $this->t))->approve($r['runId'], [$r['draftId'] => $r['configHash']], 'admin', null, true);
        $rule = $repo->get('tst-ap-c')['definition']['enrichment']['rules'][0];
        self::assertSame(10, $rule['limits']['maxPerRun'], 'Konfiguration zurückgesetzt');
        self::assertTrue($rule['enabled'], 'Aktivstatus bleibt wie beantragt');
    }

    // ---- Engineering-Client (engineering:propose) ----

    private function srv(): McpServer
    {
        return new McpServer(new \BlogSite\ArticleRepository($this->db()), new \BlogSite\Mcp\Jobs($this->db(), fn() => $this->t), fn() => true, fn() => null, null, null, function (...$a): void {
            $this->audit[] = $a;
        });
    }

    /** @return array<string,mixed> */
    private function rpc(array $scopes, string $method, array $params): array
    {
        return $this->srv()->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]), ['scopes' => $scopes, 'oid' => 'tst-ap-eng', 'kind' => 'oauth'])[1];
    }

    public function testEngineeringScopeDiscoversAndUsesRuleProposalButNoAdminTools(): void
    {
        self::assertSame(['enrichment:propose'], Profiles::SCOPE_IMPLIES['engineering:propose']);
        self::assertSame('Engineering', Profiles::THEME_OF['enrichment_rule_propose']);
        foreach (['catalog_engineer', 'research_engineer'] as $p) {
            self::assertContains('enrichment_rule_propose', Profiles::toolsOf($p), "$p sieht das Antragswerkzeug");
            self::assertNotContains('catalog_update', Profiles::toolsOf($p));
        }
        self::assertNotContains('enrichment_rule_propose', Profiles::toolsOf('research_reader'));
        $names = array_column($this->rpc(['articles:read', 'engineering:propose'], 'tools/list', [])['result']['tools'], 'name');
        self::assertContains('enrichment_rule_propose', $names);
        foreach (['catalog_update', 'catalog_rollback', 'catalog_validate', 'enrichment_status'] as $t) {
            self::assertNotContains($t, $names, "$t bleibt Admin-Scopes vorbehalten");
        }
        $call = fn(array $sc, string $tool) => $this->rpc($sc, 'tools/call', ['name' => $tool, 'arguments' => ['key' => 'tst-ap-none', 'baseVersion' => 1, 'ruleId' => 'rul-a', 'action' => 'deactivate', 'reason' => 'Regel abschalten']]);
        self::assertArrayNotHasKey('error', $call(['engineering:propose'], 'enrichment_rule_propose'), 'Scope genügt; fachlicher Fehler statt Scope-Fehler');
        self::assertArrayHasKey('error', $call(['articles:read', 'drafts:write'], 'enrichment_rule_propose'));
        self::assertArrayHasKey('error', $call(['engineering:propose'], 'catalog_update'));
    }

    public function testEngineeringClientProposalReachesCockpitApprovalOnly(): void
    {
        $repo = new CatalogRepository($this->db(), fn() => $this->t);
        $repo->save($this->def('tst-ap-e', ['rul-a' => true]), 'test');
        $v = (int) $repo->get('tst-ap-e')['version_no'];
        $r = $this->rpc(['engineering:propose'], 'tools/call', ['name' => 'enrichment_rule_propose', 'arguments' => ['key' => 'tst-ap-e', 'baseVersion' => $v, 'ruleId' => 'rul-a', 'action' => 'deactivate', 'reason' => 'Regel abschalten']]);
        self::assertArrayNotHasKey('error', $r);
        self::assertSame('submitted', $r['result']['structuredContent']['status']);
        self::assertTrue($repo->get('tst-ap-e')['definition']['enrichment']['rules'][0]['enabled'], 'bestehende aktive Regel bleibt bis zur Freigabe aktiv');
        self::assertSame($v, (int) $repo->get('tst-ap-e')['version_no']);
    }
}
