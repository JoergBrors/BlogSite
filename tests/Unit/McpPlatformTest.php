<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Azure\{AzureConnections, QueueClient};
use BlogSite\Mcp\{Jobs, McpServer, OAuthException, OAuthServer, Tokens};
use BlogSite\{ArticleRepository, Db, Env};
use PHPUnit\Framework\TestCase;

final class McpPlatformTest extends TestCase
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
            $this->pdo->query('SELECT 1 FROM mcp_tokens LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 027.');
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
        $this->pdo->exec("DELETE FROM processing_groups WHERE name LIKE 'tst-mcp%'");
        $this->pdo->exec("DELETE FROM azure_connections WHERE name LIKE 'tst-mcp%'");
        $this->pdo->exec("DELETE FROM mcp_jobs WHERE created_by LIKE 'mcp:%'");
    }

    private static function pkce(): array
    {
        $v = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
        return [$v, rtrim(strtr(base64_encode(hash('sha256', $v, true)), '+/', '-_'), '=')];
    }

    public function testPersonalTokenStoresOnlyHashAndCanBeRevoked(): void
    {
        $t = $this->tokens->createPersonal('tst-u1', ['articles:read'], 'Test', 500);
        $this->assertMatchesRegularExpression('/^bsm_[A-Za-z0-9_-]{43}$/', $t['token']);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM mcp_tokens WHERE token_hash = '" . $t['token'] . "'")->fetchColumn(), 'Klartext nie gespeichert');
        $a = $this->tokens->authenticate($t['token']);
        $this->assertSame(['tst-u1', ['articles:read']], [$a['oid'], $a['scopes']]);
        $this->assertLessThanOrEqual(90 * 86400 + 5, strtotime($t['expires'] . ' UTC') - time(), 'höchstens 90 Tage');
        $this->assertNull($this->tokens->authenticate('bsm_' . str_repeat('x', 43)));
        $this->assertFalse($this->tokens->revoke($t['id'], 'tst-fremd'));
        $this->assertTrue($this->tokens->revoke($t['id'], 'tst-u1'));
        $this->assertNull($this->tokens->authenticate($t['token']));
        $this->expectException(\InvalidArgumentException::class);
        $this->tokens->createPersonal('tst-u1', ['admin:all'], 'x', 1);
    }

    public function testOAuthFlowWithPkceRefreshRotationAndReuseDetection(): void
    {
        $cid = $this->oauth->addClient('Tst Client', ['https://client.example/cb']);
        [$ver, $chal] = self::pkce();
        $q = ['response_type' => 'code', 'client_id' => $cid, 'redirect_uri' => 'https://client.example/cb', 'state' => 's1', 'scope' => 'articles:read', 'code_challenge' => $chal, 'code_challenge_method' => 'S256', 'resource' => self::BASE . '/mcp'];
        $v = $this->oauth->validateAuthorize($q);
        $code = $this->oauth->issueCode($v, 'tst-u2', ['articles:read']);
        $tok = $this->oauth->token(['grant_type' => 'authorization_code', 'client_id' => $cid, 'code' => $code, 'code_verifier' => $ver, 'redirect_uri' => 'https://client.example/cb', 'resource' => self::BASE . '/mcp']);
        $this->assertSame('Bearer', $tok['token_type']);
        $this->assertSame('tst-u2', $this->tokens->authenticate($tok['access_token'])['oid']);
        try { // Code ist einmalig
            $this->oauth->token(['grant_type' => 'authorization_code', 'client_id' => $cid, 'code' => $code, 'code_verifier' => $ver, 'redirect_uri' => 'https://client.example/cb']);
            $this->fail('Wiederverwendung des Codes muss scheitern');
        } catch (OAuthException $e) {
            $this->assertSame('invalid_grant', $e->error);
        }
        $r1 = $this->oauth->token(['grant_type' => 'refresh_token', 'client_id' => $cid, 'refresh_token' => $tok['refresh_token']]);
        $this->assertNotSame($tok['refresh_token'], $r1['refresh_token'], 'Rotation');
        try { // Wiederverwendung des alten Refresh-Tokens → gesamte Familie widerrufen
            $this->oauth->token(['grant_type' => 'refresh_token', 'client_id' => $cid, 'refresh_token' => $tok['refresh_token']]);
            $this->fail();
        } catch (OAuthException) {
            $this->addToAssertionCount(1);
        }
        $this->assertNull($this->tokens->authenticate($r1['access_token']), 'Familie widerrufen');
        $this->expectException(OAuthException::class);
        $this->oauth->token(['grant_type' => 'refresh_token', 'client_id' => $cid, 'refresh_token' => $r1['refresh_token']]);
    }

    public function testDisablingAClientInvalidatesItsTokensImmediately(): void
    {
        $cid = $this->oauth->addClient('Tst Client Off', ['https://client.example/cb']);
        $t = $this->tokens->create('access', 'tst-u9', ['articles:read'], $cid, null, 3600);
        $this->assertNotNull($this->tokens->authenticate($t['token']));
        $this->pdo->prepare('UPDATE mcp_clients SET enabled = 0 WHERE client_id = ?')->execute([$cid]);
        $this->assertNull($this->tokens->authenticate($t['token']), 'deaktivierter Client: sofort ungültig, auch ohne Widerruf');
        $this->pdo->prepare('UPDATE mcp_clients SET enabled = 1 WHERE client_id = ?')->execute([$cid]);
        $this->tokens->revokeClient($cid);
        $this->assertNull($this->tokens->authenticate($t['token']), 'revokeClient widerruft alle Tokens des Clients');
    }

    public function testOwnerRoleLossMakesScopesIneffective(): void
    {
        $this->pdo->prepare("INSERT INTO known_users (oid, roles, first_seen, last_login) VALUES ('tst-roles', 'BlogSite.Admin', UTC_TIMESTAMP(), UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE roles = 'BlogSite.Admin'")->execute();
        try {
            $t = $this->tokens->createPersonal('tst-roles', ['articles:read', 'drafts:write', 'catalog:admin'], 'Test', 30);
            $auth = $this->tokens->authenticate($t['token']);
            $this->assertSame(['articles:read', 'catalog:admin', 'drafts:write'], $this->tokens->ownerScopes($auth), 'Administrator darf alle');
            $this->pdo->exec("UPDATE known_users SET roles = 'BlogSite.Viewer' WHERE oid = 'tst-roles'");
            $this->assertSame(['articles:read'], $this->tokens->ownerScopes($auth), 'Admin- und Schreib-Scope verfallen mit der Rolle');
            $this->pdo->exec("UPDATE known_users SET roles = '' WHERE oid = 'tst-roles'");
            $this->assertSame([], $this->tokens->ownerScopes($auth), 'ohne Rollen wirkungslos');
            $this->assertSame([], $this->tokens->ownerScopes(['oid' => 'tst-unbekannt', 'scopes' => ['articles:read']]), 'unbekannter Besitzer wirkungslos');
        } finally {
            $this->pdo->exec("DELETE FROM known_users WHERE oid = 'tst-roles'");
        }
    }

    public function testPersonalTokensAreShortLivedAndAdminScopeEvenShorter(): void
    {
        $day = 86400;
        $a = $this->tokens->createPersonal('tst-ttl', ['articles:read'], 'a', 90);
        $b = $this->tokens->createPersonal('tst-ttl', ['catalog:admin'], 'b', 90);
        $now = time();
        $this->assertEqualsWithDelta($now + 30 * $day, strtotime($a['expires'] . ' UTC'), 5);
        $this->assertEqualsWithDelta($now + 7 * $day, strtotime($b['expires'] . ' UTC'), 5);
    }

    public function testAuthorizeRejectsBadRequests(): void
    {
        $cid = $this->oauth->addClient('Tst Client2', ['https://client.example/cb']);
        [, $chal] = self::pkce();
        $ok = ['response_type' => 'code', 'client_id' => $cid, 'redirect_uri' => 'https://client.example/cb', 'code_challenge' => $chal, 'code_challenge_method' => 'S256'];
        $this->assertSame(['articles:read', 'drafts:write'], $this->oauth->validateAuthorize($ok)['scopes'], 'ohne scope: alles Unterstützte anbieten (Zustimmung kürzt nach Rolle)');
        $this->assertSame(['articles:read'], $this->oauth->validateAuthorize($ok + ['scope' => 'articles:read'])['scopes'], 'ausdrücklich angefragt bleibt maßgeblich');
        $cases = [
            'redirect nicht exakt' => [['redirect_uri' => 'https://client.example/cb/'] + $ok, false],
            'fremder Client' => [['client_id' => 'mcpc_unbekannt'] + $ok, false],
            'PKCE plain' => [['code_challenge_method' => 'plain'] + $ok, true],
            'ohne PKCE' => [array_diff_key($ok, ['code_challenge' => 1]), true],
            'falsche Audience' => [['resource' => 'https://evil.example/mcp'] + $ok, true],
            'unbekannter Scope' => [['scope' => 'admin'] + $ok, true],
        ];
        foreach ($cases as $name => [$q, $redirectable]) {
            try {
                $this->oauth->validateAuthorize($q);
                $this->fail($name);
            } catch (OAuthException $e) {
                $this->assertSame($redirectable, $e->redirectable, $name);
            }
        }
        [$ver] = self::pkce(); // falscher Verifier
        $code = $this->oauth->issueCode($this->oauth->validateAuthorize($ok), 'tst-u3', ['articles:read']);
        $this->expectException(OAuthException::class);
        $this->oauth->token(['grant_type' => 'authorization_code', 'client_id' => $cid, 'code' => $code, 'code_verifier' => $ver, 'redirect_uri' => 'https://client.example/cb']);
    }

    public function testDynamicRegistrationIsLimitedToKnownHosts(): void
    {
        $r = $this->oauth->register(['client_name' => 'Tst DCR', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
        $this->assertStringStartsWith('mcpc_', $r['client_id']);
        foreach ([['https://evil.example/cb'], ['http://claude.ai/cb'], ['https://claude.ai/cb#frag'], []] as $uris) {
            try {
                $this->oauth->register(['client_name' => 'Tst Evil', 'redirect_uris' => $uris]);
                $this->fail(json_encode($uris));
            } catch (OAuthException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(['https://www.example.test'], $this->oauth->protectedResourceMetadata()['authorization_servers']);
        $this->assertSame(['S256'], $this->oauth->authorizationServerMetadata()['code_challenge_methods_supported']);
    }

    public function testMcpProtocolToolsScopesAndPrivacy(): void
    {
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $jobs = new Jobs($this->pdo, $now);
        $az = new AzureConnections($this->pdo, $now);
        $a = $az->save('tst-mcp-az', 'd085818d-dc3f-4c0c-8b3d-970ad5477bf6', '', '', 'blogqueue01', '');
        $g = $az->saveGroup('tst-mcp-grp', '', $a, 'mcp-jobs');
        $sent = [];
        $queue = new QueueClient('blogqueue01', fn() => 'T', function ($m, $u, $h, $b) use (&$sent) {
            $sent[] = $b;
            return [201, [], ''];
        });
        $grants = ['article_create_draft' => true, 'article_request_review' => true, 'article_request_revision' => true];
        $srv = new McpServer(new ArticleRepository($this->pdo), $jobs, fn(string $t) => $grants[$t] ?? (McpServer::catalog()[$t][3]), fn() => ['id' => $g, 'queue' => $queue, 'name' => 'mcp-jobs', 'component' => 'redaktion']);
        $reader = ['oid' => 'tst-r', 'scopes' => ['articles:read'], 'id' => 1];
        $writer = ['oid' => 'tst-w', 'scopes' => ['articles:read', 'drafts:write'], 'id' => 2];
        $call = fn(array $m, array $auth) => $srv->handle(json_encode(['jsonrpc' => '2.0'] + $m), $auth);

        [$st, $init] = $call(['id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']], $reader);
        $this->assertSame([200, '2025-03-26'], [$st, $init['result']['protocolVersion']]);
        $this->assertSame(202, $call(['method' => 'notifications/initialized'], $reader)[0]);
        $this->assertSame(400, $srv->handle('[{"jsonrpc":"2.0"}]', $reader)[0], 'Batches nicht unterstützt');
        $names = fn(array $auth) => array_column($call(['id' => 2, 'method' => 'tools/list'], $auth)[1]['result']['tools'], 'name');
        $this->assertNotContains('article_create_draft', $names($reader), 'Schreibwerkzeug nur mit Scope');
        $this->assertContains('article_create_draft', $names($writer));

        $this->assertContains('article_list_categories', $names($reader), 'Lesewerkzeug mit articles:read');
        $this->assertFalse(McpServer::catalog()['article_request_review'][3] || McpServer::catalog()['article_request_revision'][3], 'neue Schreibwerkzeuge sind ohne ausdrückliche Freigabe aus');
        $this->assertContains('article_request_review', $names($writer));
        $this->assertNotContains('article_request_revision', $names($reader));
        $nf = $call(['id' => 20, 'method' => 'tools/call', 'params' => ['name' => 'article_request_review', 'arguments' => ['slug' => 'gibt-es-nicht']]], $writer)[1];
        $this->assertTrue($nf['result']['isError'] ?? false, 'unbekannter Artikel wird abgelehnt, kein Auftrag');
        $this->assertArrayHasKey('error', $call(['id' => 21, 'method' => 'tools/call', 'params' => ['name' => 'article_request_revision', 'arguments' => ['slug' => 'x', 'instruction' => 'ab']]], $writer)[1], 'zu kurze Anweisung ungültig');
        $this->assertNotContains('article_publish', $names($writer), 'es gibt kein Veröffentlichen');
        $this->assertArrayHasKey('error', $call(['id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'article_create_draft', 'arguments' => ['topic' => 'Thema X']]], $reader)[1]);
        $this->assertArrayHasKey('error', $call(['id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'article_create_draft', 'arguments' => ['topic' => 'Thema X', 'evil' => 1]]], $writer)[1], 'Zusatzfelder abgelehnt');

        $r = $call(['id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'article_create_draft', 'arguments' => ['topic' => 'Geheimwort-Thema', 'notes' => 'Notiz', 'idempotencyKey' => 'abc12345-key']]], $writer)[1]['result'];
        $jobId = $r['structuredContent']['jobId'];
        $this->assertSame('enqueued', $r['structuredContent']['state']);
        $this->assertStringNotContainsString('Geheimwort', base64_decode((string) preg_replace('/.*<MessageText>(.*)<\/MessageText>.*/', '$1', $sent[0])), 'Queue ohne Nutzdaten');
        $dup = $call(['id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'article_create_draft', 'arguments' => ['topic' => 'Geheimwort-Thema', 'notes' => 'Notiz', 'idempotencyKey' => 'abc12345-key']]], $writer)[1]['result']['structuredContent'];
        $this->assertSame([$jobId, true, 1], [$dup['jobId'], $dup['duplicate'], count($sent)], 'Idempotenz: kein zweiter Auftrag, keine zweite Nachricht');
        $st = $call(['id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'job_get_result', 'arguments' => ['jobId' => $jobId]]], $writer)[1]['result'];
        $this->assertSame('enqueued', $st['structuredContent']['state']);
        $this->assertStringNotContainsString('Geheimwort', json_encode($st), 'Ergebnisabfrage liefert nie Inhalte');
        $other = $call(['id' => 8, 'method' => 'tools/call', 'params' => ['name' => 'job_get_status', 'arguments' => ['jobId' => $jobId]]], ['oid' => 'tst-x', 'scopes' => ['articles:read'], 'id' => 3])[1]['result'];
        $this->assertTrue($other['isError'], 'fremde Aufträge sind nicht sichtbar');
        $this->assertSame('not_found', $other['structuredContent']['error']['code'], 'maschinenlesbarer Fehlercode');
        foreach (['processingStatus' => 'queued', 'reviewStatus' => 'none', 'publicationStatus' => 'not_published', 'publicAvailability' => 'pending'] as $k => $v) {
            $this->assertSame($v, $st['structuredContent'][$k], $k);
        }
        $this->assertNull($st['structuredContent']['article']);
        $conf = $call(['id' => 81, 'method' => 'tools/call', 'params' => ['name' => 'article_create_draft', 'arguments' => ['topic' => 'Ganz anderes Thema', 'idempotencyKey' => 'abc12345-key']]], $writer)[1]['result'];
        $this->assertTrue($conf['isError']);
        $this->assertSame('idempotency_conflict', $conf['structuredContent']['error']['code'], 'gleiche Kennung, anderer Inhalt');
        $this->assertSame('failed', $call(['id' => 9, 'method' => 'tools/call', 'params' => ['name' => 'job_cancel', 'arguments' => ['jobId' => $jobId]]], $writer)[1]['result']['structuredContent']['state']);
        $s = $call(['id' => 10, 'method' => 'tools/call', 'params' => ['name' => 'article_search', 'arguments' => ['query' => 'blog', 'limit' => 3]]], $reader)[1]['result'];
        // Direkt übernehmen: der KI-Client liefert den fertigen Text mit; er geht in die Auftragsdaten, nie in die Queue-Nachricht
        $md = "# Titel\n\nFertiger Text mit Geheimsatz-XYZ im Artikel.";
        $before = count($sent);
        $m = $call(['id' => 30, 'method' => 'tools/call', 'params' => ['name' => 'article_create_draft', 'arguments' => ['topic' => 'Direkt', 'markdown' => $md]]], $writer)[1]['result'];
        $payload = json_decode((string) \BlogSite\Db::pdo()->query("SELECT payload FROM mcp_jobs WHERE id = '" . $m['structuredContent']['jobId'] . "'")->fetchColumn(), true);
        $this->assertSame($md, $payload['markdown']);
        $this->assertStringNotContainsString('Geheimsatz', base64_decode((string) preg_replace('/.*<MessageText>(.*)<\/MessageText>.*/', '$1', $sent[$before])), 'Text nie in der Queue');
        $this->assertArrayHasKey('error', $call(['id' => 31, 'method' => 'tools/call', 'params' => ['name' => 'article_create_draft', 'arguments' => ['topic' => 'Direkt', 'markdown' => 'zu kurz']]], $writer)[1]);
        $this->assertFalse($s['isError']);
    }
}
