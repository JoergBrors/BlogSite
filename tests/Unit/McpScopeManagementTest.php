<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Auth\Identity;
use BlogSite\Mcp\{Diagnostics, McpServer, OAuthException, OAuthServer, Profiles, Tokens};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ADR-CONNECT-019: Profile-Registry, engineering:propose über OAuth nur für freigegebene Clients, Entzug, kurze Laufzeit, keine Eskalation. Synthetische tst-Daten. */
final class McpScopeManagementTest extends TestCase
{
    private \PDO $pdo;
    private Tokens $tokens;
    private OAuthServer $oauth;
    private const BASE = 'https://www.example.test';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT engineering_approved FROM mcp_clients LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 066.');
        }
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->tokens = new Tokens($this->pdo, $now);
        $this->oauth = new OAuthServer($this->pdo, $now, $this->tokens, self::BASE);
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
        $this->pdo->exec("DELETE FROM mcp_tokens WHERE owner_oid LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM mcp_oauth_codes WHERE owner_oid LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM mcp_clients WHERE name LIKE 'Tst%'");
    }

    /** @return array{0:string,1:string} */
    private static function pkce(): array
    {
        $v = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
        return [$v, rtrim(strtr(base64_encode(hash('sha256', $v, true)), '+/', '-_'), '=')];
    }

    /** @return array<string,mixed> Token-Antwort */
    private function connect(string $cid, array $scopes, string $oid = 'tst-eng'): array
    {
        [$verifier, $challenge] = self::pkce();
        $q = ['response_type' => 'code', 'client_id' => $cid, 'redirect_uri' => 'https://claude.ai/cb', 'scope' => implode(' ', $scopes), 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'resource' => self::BASE . '/mcp'];
        $v = $this->oauth->validateAuthorize($q);
        $code = $this->oauth->issueCode($v, $oid, $scopes);
        return $this->oauth->token(['grant_type' => 'authorization_code', 'client_id' => $cid, 'code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => 'https://claude.ai/cb']);
    }

    public function testRegistryIsConsistentWithToolCatalog(): void
    {
        $scopes = array_keys(Tokens::SCOPES);
        foreach (Profiles::all() as $id => $p) {
            $this->assertSame([], array_diff($p['scopes'], $scopes), "Profil $id nutzt unbekannten Scope");
            foreach ($p['groups'] as $g) {
                $this->assertContains($g, Profiles::groups(), "Profil $id: Gruppe $g unbekannt");
            }
            foreach ($p['clientApproval'] as $s) {
                $this->assertContains($s, $p['scopes']);
            }
            if (in_array('catalog:admin', $p['scopes'], true)) {
                $this->assertSame(['personal'], $p['auth'], 'catalog:admin nie über OAuth');
            }
        }
        foreach (array_keys(McpServer::catalog()) as $tool) {
            $this->assertArrayHasKey($tool, Profiles::THEME_OF, "Werkzeug $tool ohne Gruppe");
        }
        $this->assertSame(['articles:read'], Profiles::get('research_reader')['scopes']);
        $this->assertSame(['articles:read', 'drafts:write'], Profiles::get('research_author')['scopes']);
        $this->assertSame(['articles:read', 'engineering:propose'], Profiles::get('catalog_engineer')['scopes']);
        $this->assertSame(['articles:read', 'drafts:write', 'engineering:propose'], Profiles::get('research_engineer')['scopes']);
        $this->assertSame(['articles:read', 'catalog:admin'], Profiles::get('catalog_admin')['scopes']);
    }

    public function testEngineeringProfileCoversAllSeventeenTools(): void
    {
        $eng = array_values(array_filter(array_keys(McpServer::catalog()), static fn($n) => McpServer::catalog()[$n][2] === 'engineering:propose'));
        $this->assertCount(17, $eng);
        $this->assertSame([], array_diff($eng, Profiles::toolsOf('catalog_engineer')));
        $this->assertSame([], array_intersect($eng, Profiles::toolsOf('research_reader')), 'Reader sieht keine Engineering-Werkzeuge');
        $this->assertSame([], array_intersect(Profiles::toolsOf('catalog_engineer'), array_filter(array_keys(McpServer::catalog()), static fn($n) => McpServer::catalog()[$n][2] === 'catalog:admin')), 'Engineer erhält keine Admin-Werkzeuge');
    }

    public function testScopeNeedsOwnerRole(): void
    {
        $admin = new Identity('', 'o', '', ['BlogSite.Admin']);
        $author = new Identity('', 'o', '', ['BlogSite.Author']);
        $this->assertContains('engineering:propose', Profiles::personalScopes($admin));
        $this->assertNotContains('engineering:propose', Profiles::personalScopes($author));
        $this->assertNotContains('catalog:admin', Profiles::personalScopes($author));
        $this->assertContains('drafts:write', Profiles::personalScopes($author));
    }

    public function testMetadataAdvertisesEngineeringButNeverCatalogAdmin(): void
    {
        $m = $this->oauth->authorizationServerMetadata();
        $this->assertContains('engineering:propose', $m['scopes_supported']);
        $this->assertNotContains('catalog:admin', $m['scopes_supported']);
        $this->assertContains('engineering:propose', $this->oauth->protectedResourceMetadata()['scopes_supported']);
    }

    public function testUnapprovedClientCannotRequestEngineering(): void
    {
        $cid = $this->oauth->addClient('TstUnapproved', ['https://claude.ai/cb']);
        [, $ch] = self::pkce();
        $q = ['response_type' => 'code', 'client_id' => $cid, 'redirect_uri' => 'https://claude.ai/cb', 'scope' => 'articles:read engineering:propose', 'code_challenge' => $ch, 'code_challenge_method' => 'S256'];
        try {
            $this->oauth->validateAuthorize($q);
            $this->fail('invalid_scope erwartet');
        } catch (OAuthException $e) {
            $this->assertSame('invalid_scope', $e->error);
        }
        $q['scope'] = 'catalog:admin';
        $this->expectException(OAuthException::class);
        $this->oauth->validateAuthorize($q);
    }

    public function testDefaultScopeDependsOnClientApproval(): void
    {
        $cid = $this->oauth->addClient('TstDefault', ['https://claude.ai/cb']);
        [, $ch] = self::pkce();
        $q = ['response_type' => 'code', 'client_id' => $cid, 'redirect_uri' => 'https://claude.ai/cb', 'code_challenge' => $ch, 'code_challenge_method' => 'S256'];
        $v = $this->oauth->validateAuthorize($q);
        $this->assertNotContains('engineering:propose', $v['scopes'], 'nicht freigegebener Client: nie Engineering');
        $this->assertSame([], $v['offerable']);
        $this->oauth->setEngineeringApproval($cid, true, 'tst-admin');
        $v = $this->oauth->validateAuthorize($q);
        $this->assertContains('engineering:propose', $v['scopes'], 'ohne scope-Parameter wird das Freigegebene angeboten (die Zustimmung bleibt beim Benutzer)');
        $this->assertNotContains('catalog:admin', $v['scopes']);
        $this->assertFalse($v['requested']);
    }

    public function testBaseOnlyRequestOffersApprovedScopeWithoutAddingIt(): void
    {
        $cid = $this->oauth->addClient('TstBase', ['https://claude.ai/cb']);
        $this->oauth->setEngineeringApproval($cid, true, 'tst-admin');
        [, $ch] = self::pkce();
        $v = $this->oauth->validateAuthorize(['response_type' => 'code', 'client_id' => $cid, 'redirect_uri' => 'https://claude.ai/cb', 'scope' => 'articles:read drafts:write', 'code_challenge' => $ch, 'code_challenge_method' => 'S256']);
        $this->assertSame(['articles:read', 'drafts:write'], $v['scopes'], 'keine stille Erweiterung');
        $this->assertSame(['engineering:propose'], $v['offerable'], 'wird auf der Zustimmungsseite ausdrücklich angeboten');
        $this->assertTrue($v['requested']);
        $cid2 = $this->oauth->addClient('TstBase2', ['https://claude.ai/cb']);
        $v2 = $this->oauth->validateAuthorize(['response_type' => 'code', 'client_id' => $cid2, 'redirect_uri' => 'https://claude.ai/cb', 'scope' => 'articles:read', 'code_challenge' => $ch, 'code_challenge_method' => 'S256']);
        $this->assertSame([], $v2['offerable'], 'ohne Clientfreigabe nichts anzubieten');
    }

    public function testMissingScopeAnswersWithRequiredScopeForInsufficientScope(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Mcp/McpServer.php');
        $this->assertStringContainsString("'required_scope'", $src);
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Mcp/McpRoutes.php');
        $this->assertStringContainsString('error="insufficient_scope"', $routes);
        $this->assertStringContainsString('resource_metadata=', $routes);
    }

    public function testApprovedClientGetsShortLivedEngineeringToken(): void
    {
        $cid = $this->oauth->addClient('TstApproved', ['https://claude.ai/cb']);
        $this->assertTrue($this->oauth->setEngineeringApproval($cid, true, 'tst-admin'));
        $r = $this->connect($cid, ['articles:read', 'engineering:propose']);
        $this->assertSame(Tokens::PRIVILEGED_ACCESS_TTL, $r['expires_in']);
        $this->assertSame('articles:read engineering:propose', $r['scope']);
        $a = $this->tokens->authenticate($r['access_token']);
        $this->assertNotNull($a);
        $this->assertContains('engineering:propose', $a['scopes']);
        $plain = $this->connect($this->oauth->addClient('TstPlain', ['https://claude.ai/cb']), ['articles:read']);
        $this->assertSame(Tokens::ACCESS_TTL, $plain['expires_in']);
    }

    public function testRevokingApprovalDisablesTokensAndRefresh(): void
    {
        $cid = $this->oauth->addClient('TstRevoke', ['https://claude.ai/cb']);
        $this->oauth->setEngineeringApproval($cid, true, 'tst-admin');
        $r = $this->connect($cid, ['articles:read', 'engineering:propose']);
        $other = $this->connect($cid, ['articles:read'], 'tst-other');
        $this->oauth->setEngineeringApproval($cid, false, 'tst-admin');
        $this->assertNull($this->tokens->authenticate($r['access_token']), 'Zugriffstoken sofort wirkungslos');
        $this->assertNotNull($this->tokens->authenticate($other['access_token']), 'Token ohne Engineering bleibt');
        $this->expectException(OAuthException::class);
        $this->oauth->token(['grant_type' => 'refresh_token', 'client_id' => $cid, 'refresh_token' => $r['refresh_token']]);
    }

    public function testApprovalRemovedBeforeAuthenticationBlocksEvenWithoutRevokeRun(): void
    {
        $cid = $this->oauth->addClient('TstDirect', ['https://claude.ai/cb']);
        $this->oauth->setEngineeringApproval($cid, true, 'tst-admin');
        $r = $this->connect($cid, ['articles:read', 'engineering:propose']);
        $this->pdo->prepare('UPDATE mcp_clients SET engineering_approved = 0 WHERE client_id = ?')->execute([$cid]); // nur Flag, kein Widerruf
        $this->assertNull($this->tokens->authenticate($r['access_token']));
    }

    public function testRefreshNeverWidensScopes(): void
    {
        $cid = $this->oauth->addClient('TstNoEscalate', ['https://claude.ai/cb']);
        $r = $this->connect($cid, ['articles:read']);
        $this->oauth->setEngineeringApproval($cid, true, 'tst-admin'); // Freigabe nachträglich: bestehendes Token wird nicht erweitert
        $n = $this->oauth->token(['grant_type' => 'refresh_token', 'client_id' => $cid, 'refresh_token' => $r['refresh_token']]);
        $this->assertSame('articles:read', $n['scope']);
    }

    public function testOwnerRoleLossNeutralizesEngineeringScope(): void
    {
        $oid = 'tst-role-' . bin2hex(random_bytes(3));
        $this->pdo->prepare('INSERT INTO known_users (oid, roles, first_seen, last_login) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE roles = VALUES(roles)')->execute([$oid, 'BlogSite.Author']);
        try {
            $t = $this->tokens->create('personal', $oid, ['articles:read', 'engineering:propose'], null, 'x', 3600);
            $a = $this->tokens->authenticate($t['token']);
            $this->assertSame(['articles:read'], array_values($this->tokens->ownerScopes($a)));
        } finally {
            $this->pdo->prepare('DELETE FROM known_users WHERE oid = ?')->execute([$oid]);
        }
    }

    public function testMigrationIsIdempotent(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/066_mcp_scope_management.sql');
        foreach (array_filter(array_map('trim', explode(';', (string) preg_replace('/^--.*$/m', '', $sql)))) as $stmt) {
            $this->pdo->exec($stmt);
        }
        $this->assertTrue(true);
    }

    private function diag(): Diagnostics
    {
        return new Diagnostics($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')), self::BASE);
    }

    public function testOverallIsWorstFindingAndOptionalNeverBlocks(): void
    {
        $mk = static fn(string $st, bool $opt = false) => ['state' => $st, 'optional' => $opt];
        $this->assertSame('READY', Diagnostics::overall([$mk('READY'), $mk('CLIENT_APPROVAL_REQUIRED', true)]));
        $this->assertSame('ROLE_MISSING', Diagnostics::overall([$mk('READY'), $mk('TOOL_DISABLED'), $mk('ROLE_MISSING')]));
        $this->assertSame('BLOCKED', Diagnostics::overall([$mk('BLOCKED'), $mk('READY')]));
        foreach (Profiles::all() as $id => $p) {
            foreach ($this->diag()->system($id, static fn() => false) as $c) {
                $this->assertContains($c['state'], Diagnostics::STATES);
            }
        }
    }

    public function testSystemCheckNeverReportsReadyWithoutEvidence(): void
    {
        $checks = $this->diag()->system('catalog_engineer', static fn() => false);
        $this->assertNotSame('READY', Diagnostics::overall($checks), 'Werkzeuge aus: nie READY');
        $tools = array_values(array_filter($checks, static fn($c) => $c['id'] === 'tools'))[0];
        $this->assertSame('TOOL_DISABLED', $tools['state']);
        $this->assertNotSame('', $tools['action'], 'Handlungsempfehlung');
        $this->assertSame('READY', Diagnostics::overall($this->diag()->system('off', static fn() => false)));
    }

    public function testForAuthClassifiesMissingScopeAndClientApproval(): void
    {
        $cid = $this->oauth->addClient('TstDiag', ['https://claude.ai/cb']);
        $auth = ['oid' => 'tst-d', 'scopes' => ['articles:read'], 'client_id' => $cid, 'kind' => 'access'];
        $d = $this->diag()->forAuth($auth, ['articles:read'], 'catalog_engineer', static fn() => true);
        $this->assertSame(['engineering:propose'], $d['missingScopes']);
        $this->assertSame('CLIENT_APPROVAL_REQUIRED', $d['state']);
        $this->oauth->setEngineeringApproval($cid, true, 'tst-admin');
        $d = $this->diag()->forAuth($auth, ['articles:read'], 'catalog_engineer', static fn() => true);
        $this->assertSame('REAUTH_REQUIRED', $d['state'], 'freigegeben, aber Token trägt den Scope nicht');
        $personal = ['oid' => 'tst-d', 'scopes' => ['articles:read'], 'client_id' => null, 'kind' => 'personal'];
        $this->assertSame('SCOPE_MISSING', $this->diag()->forAuth($personal, ['articles:read'], 'catalog_engineer', static fn() => true)['state']);
        $roleLoss = $this->diag()->forAuth($personal, ['articles:read', 'engineering:propose'], 'catalog_engineer', static fn() => true);
        $this->assertSame('ROLE_MISSING', $roleLoss['state']);
        $off = $this->diag()->forAuth(['oid' => 'x', 'scopes' => ['articles:read'], 'client_id' => null, 'kind' => 'personal'], ['articles:read'], 'research_reader', static fn() => false);
        $this->assertSame('TOOL_DISABLED', $off['state']);
    }

    public function testDiagnoseToolShowsOnlyOwnDataAndNoSecrets(): void
    {
        $other = $this->oauth->addClient('TstForeign', ['https://claude.ai/cb']);
        $mine = $this->tokens->createPersonal('tst-me', ['drafts:write'], 'Mein Token', 3);
        $this->tokens->createPersonal('tst-other', ['articles:read'], 'Fremdes Token', 3);
        $a = $this->tokens->authenticate($mine['token']);
        $a['token_scopes'] = $a['scopes'];
        $srv = new McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))), static fn() => true, static fn() => null);
        $resp = $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'mcp_diagnose', 'arguments' => []]]), $a);
        $text = json_encode($resp[1]);
        $this->assertStringNotContainsString($mine['token'], $text);
        $this->assertStringNotContainsString('bsm_', $text);
        $this->assertStringNotContainsString($other, $text);
        $this->assertStringNotContainsString('Fremdes', $text);
        $this->assertStringContainsString('drafts:write', $text);
        $list = $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']), ['oid' => 'tst-me', 'scopes' => ['drafts:write'], 'client_id' => null, 'kind' => 'personal']);
        $this->assertContains('mcp_diagnose', array_column($list[1]['result']['tools'], 'name'), 'sichtbar für jeden authentifizierten Zugang');
    }

    public function testLifecycleFlagsProblemsWithoutChangingRights(): void
    {
        $cid = $this->oauth->addClient('TstLife', ['https://claude.ai/cb']);
        $this->oauth->setEngineeringApproval($cid, true, 'tst-admin');
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_tool_grants')->fetchColumn();
        $this->diag()->lifecycle();
        $this->assertSame($before, (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_tool_grants')->fetchColumn(), 'keine Rechteänderung durch Überwachung');
    }

    /** „Cockpit zurücksetzen“ quittiert auch die Sammelmeldung abgelehnter MCP-Aufrufe; nur neue Ablehnungen nach dem Zurücksetzen zählen wieder. */
    public function testDeniedCallWarningIsAcknowledgedByCockpitReset(): void
    {
        $this->pdo->beginTransaction();
        try {
            $ins = $this->pdo->prepare('INSERT INTO audit_events (type, outcome, at_utc) VALUES (?,?,?)');
            $utc = new \DateTimeZone('UTC');
            $at = static fn(string $m): string => (new \DateTimeImmutable($m, $utc))->format('Y-m-d H:i:s');
            for ($i = 0; $i < 25; $i++) {
                $ins->execute(['mcp.call', 'denied', $at('-3 hours')]);
            }
            $has = fn(): bool => (bool) array_filter($this->diag()->lifecycle(), static fn($x) => str_contains($x['text'], 'abgelehnte MCP-Aufrufe'));
            $this->assertTrue($has(), 'Warnung ohne Quittierung');
            $ins->execute(['cockpit.reset', 'success', $at('-1 hours')]);
            $this->assertFalse($has(), 'nach dem Zurücksetzen quittiert');
            for ($i = 0; $i < 25; $i++) {
                $ins->execute(['mcp.call', 'denied', $at('-10 minutes')]);
            }
            $this->assertTrue($has(), 'neue Ablehnungen nach dem Zurücksetzen erscheinen wieder');
        } finally {
            $this->pdo->rollBack();
        }
    }

    public function testEngineeringToolsRejectUnapprovedOauthButAcceptApprovedClient(): void
    {
        $tools = new \BlogSite\Mcp\EngineeringTools($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')), static function (): void {
        });
        $cid = $this->oauth->addClient('TstEngTool', ['https://claude.ai/cb']);
        $auth = ['oid' => 'tst-engtool', 'scopes' => ['articles:read', 'engineering:propose'], 'client_id' => $cid, 'kind' => 'access'];
        try {
            $tools->run('engineering_list', [], $auth);
            $this->fail('nicht freigegebener Client');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('not_authorized', $e->getMessage());
        }
        $this->oauth->setEngineeringApproval($cid, true, 'tst-admin');
        $this->assertIsArray($tools->run('engineering_list', [], $auth));
        $this->pdo->prepare('UPDATE mcp_clients SET enabled = 0 WHERE client_id = ?')->execute([$cid]);
        $this->expectException(\InvalidArgumentException::class);
        $tools->run('engineering_list', [], $auth);
    }

    public function testRuntimeDecisionUsesReportedCommandsNotVersionNumber(): void
    {
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $n = (string) $this->pdo->query("SELECT COUNT(*) FROM connect_connections WHERE status = 'active'")->fetchColumn();
        $this->assertNotSame('', $n); // Entscheidungslogik ist gegen die Quelle geprüft, nicht gegen die Dev-Runtime
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Connect/RuntimeAssessment.php'); // zentrale Bewertung (ADR-CONNECT-021)
        $this->assertStringContainsString("'engineering' => ['engineering.run']", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Connect/Capabilities.php'));
        $this->assertStringContainsString("version_compare", $src, 'Rückfall nur für Agents ohne Fähigkeitsmeldung');
        $this->assertStringContainsString('RuntimeAssessment', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Mcp/Diagnostics.php'), 'Diagnose nutzt dieselbe Bewertung');
    }
}
