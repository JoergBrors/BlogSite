<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Connect\{AgentPush, ConfigService};
use PHPUnit\Framework\TestCase;

/** Control Plane: Desired-Paket, Version/Prüfsumme, Zuweisung mit Epoche und Übergabe (ADR-PLATFORM-003..005). Synthetische Daten. */
final class ConfigServiceTest extends TestCase
{
    private ?\PDO $pdo = null;
    private ConfigService $cfg;
    private AgentPush $push;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM workloads LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 019.');
        }
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->cfg = new ConfigService($this->pdo, $now);
        $this->push = new AgentPush($this->pdo, $now);
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        if (!$this->pdo) {
            return;
        }
        $this->pdo->exec("DELETE FROM agent_users WHERE email LIKE '%@agent-test.invalid'");
        $this->pdo->exec("DELETE FROM age_recipients WHERE name LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM workloads WHERE workload_key LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM provider_profiles WHERE name LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-cfg-%'");
    }

    private function conn(string $scopes = 'agent.sync,agent.result'): int
    {
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', ?, 'x', NOW())")->execute(['test-cfg-' . bin2hex(random_bytes(3)), $scopes]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function def(array $o = []): array
    {
        return $o + ['name' => 'Test', 'task' => 'Prüfe Quellen', 'instructions' => 'Fasse zusammen.', 'provider' => 'mock', 'review' => true, 'schedule' => ['kind' => 'interval', 'minutes' => 30]];
    }

    private function syncIn(array $config = [], array $extra = []): array
    {
        return $extra + ['agent_version' => '0.3.0', 'scheduler' => ['state' => 'running'], 'agents' => [], 'config' => $config];
    }

    public function testVersionOnlyChangesWithContent(): void
    {
        $c = $this->conn();
        $w = $this->cfg->saveWorkload('tst-a', 'research', 'A', $this->def(), 'admin');
        $this->cfg->assign($w['id'], $c);
        $v1 = $this->cfg->current($c);
        $this->assertSame($v1['version'], $this->cfg->current($c)['version'], 'unverändert = gleiche Version');
        $this->assertSame(64, strlen($v1['checksum']));
        $this->cfg->saveWorkload('tst-a', 'research', 'A', $this->def(['task' => 'Neu']), 'admin');
        $v2 = $this->cfg->current($c);
        $this->assertSame($v1['version'] + 1, $v2['version']);
        $this->assertNotSame($v1['checksum'], $v2['checksum']);
        $this->assertStringNotContainsString('secret', strtolower($v2['package']) . '');
    }

    public function testSyncDeliversDesiredOnlyOnDeviation(): void
    {
        $c = $this->conn();
        $w = $this->cfg->saveWorkload('tst-b', 'openai', 'B', $this->def(), 'admin');
        $this->cfg->assign($w['id'], $c);
        $out = $this->push->sync($c, $this->syncIn(['applied_version' => 0]));
        $this->assertArrayHasKey('desired', $out);
        $d = $out['desired'];
        $this->assertSame(hash('sha256', $d['package']), $d['checksum']);
        $again = $this->push->sync($c, $this->syncIn(['applied_version' => $d['version'], 'checksum' => $d['checksum'], 'state' => 'synced']));
        $this->assertArrayNotHasKey('desired', $again);
        $full = $this->push->sync($c, $this->syncIn(['applied_version' => $d['version'], 'checksum' => $d['checksum'], 'full' => true]));
        $this->assertArrayHasKey('desired', $full);
        $row = $this->pdo->query("SELECT applied_version, config_state FROM connect_runtime WHERE connection_id = {$c}")->fetch();
        $this->assertSame($d['version'], (int) $row['applied_version']);
    }

    public function testValidationRejectsUnsafeDefinitions(): void
    {
        foreach ([['publish' => true], ['review' => false], ['privateContentToProvider' => true], ['provider' => 'evil'], ['schedule' => ['kind' => 'interval', 'minutes' => 1]], ['recipients' => ['AGE-SECRET-KEY-1AAA']]] as $bad) {
            try {
                $this->cfg->saveWorkload('tst-c', 'custom', 'C', $this->def($bad), 'admin');
                $this->fail('akzeptiert: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->cfg->saveWorkload('Bad Key', 'custom', 'C', $this->def(), 'admin');
    }

    public function testBatchOnlyIsRejectedForProvidersWithoutVerifiedBatch(): void
    {
        ConfigService::validateDefinition($this->def(['provider' => 'openai', 'research' => ['mode' => 'batch_only']]));
        ConfigService::validateDefinition($this->def(['provider' => 'anthropic', 'research' => ['mode' => 'batch_preferred']]));
        ConfigService::validateDefinition($this->def(['provider' => 'mock', 'research' => ['mode' => 'batch_only']]));
        $this->assertStringContainsString('Ausführungsmodus', \BlogSite\Connect\Hints::label('batch_unsupported'));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Batch');
        ConfigService::validateDefinition($this->def(['provider' => 'anthropic', 'research' => ['mode' => 'batch_only']]));
    }

    public function testBatchOnlyExcludesWebSearch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Websuche');
        ConfigService::validateDefinition($this->def(['provider' => 'openai', 'research' => ['mode' => 'batch_only', 'webSearch' => true]]));
    }

    public function testHistoryShowsRequestedRunsWithStatus(): void
    {
        $conn = $this->conn();
        $this->cfg->saveWorkload('tst-hist', 'custom', 'H', $this->def(), 'admin');
        $this->assertSame([], $this->cfg->history('tst-hist')['requests']);
        $id = $this->push->enqueueCommand($conn, 'tst-hist', 'run_now', 'admin');
        $rq = $this->cfg->history('tst-hist')['requests'];
        $this->assertCount(1, $rq);
        $this->assertSame($id, $rq[0]['id']);
        $this->assertSame('pending', $rq[0]['status']);
    }

    public function testOfflineRuntimesListsOnlyStaleActiveOnes(): void
    {
        $stale = $this->conn();
        $fresh = $this->conn();
        $rep = $this->pdo->prepare("INSERT INTO connect_runtime (connection_id, applied_version, config_state, scheduler_state, reported_at) VALUES (?, 1, ?, 'running', ?) ON DUPLICATE KEY UPDATE reported_at = VALUES(reported_at)");
        $rep->execute([$stale, 'synced', gmdate('Y-m-d H:i:s', time() - 3600)]);
        $rep->execute([$fresh, 'synced', gmdate('Y-m-d H:i:s')]);
        $names = array_column($this->cfg->offlineRuntimes(), 'name');
        $nm = $this->pdo->prepare('SELECT name FROM connect_connections WHERE id = ?');
        $nm->execute([$stale]);
        $this->assertContains($nm->fetchColumn(), $names);
        $nm->execute([$fresh]);
        $this->assertNotContains($nm->fetchColumn(), $names);
    }

    public function testWebSearchOnlyWithSupportedProviders(): void
    {
        foreach (['openai', 'google', 'anthropic'] as $p) {
            ConfigService::validateDefinition($this->def(['provider' => $p, 'research' => ['webSearch' => true]]));
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Websuche');
        ConfigService::validateDefinition($this->def(['provider' => 'mock', 'research' => ['webSearch' => true]]));
    }

    public function testProviderProfileHoldsOnlySecretReference(): void
    {
        $this->cfg->saveProvider('tst-prov', 'openai', 'gpt-x', ['https://api.example.com/v1'], 'openai_main', 1.5);
        $c = $this->conn();
        $w = $this->cfg->saveWorkload('tst-d', 'openai', 'D', $this->def(['provider' => 'openai', 'provider_profile' => 'tst-prov']), 'admin');
        $this->cfg->assign($w['id'], $c);
        $pkg = json_decode($this->cfg->current($c)['package'], true);
        $this->assertSame('openai_main', $pkg['providers'][0]['secret_ref']);
        foreach ([['sk-live-abcdef0123456789', 'secret_ref'], ['x'], ] as [$bad]) {
            try {
                $this->cfg->saveProvider('tst-p2', 'openai', null, [], $bad, null);
                $this->fail('Secret-Wert als Referenz akzeptiert');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->cfg->saveProvider('tst-p3', 'openai', null, ['http://insecure.example'], null, null);
    }

    public function testHandoverPreventsDoubleExecution(): void
    {
        $a = $this->conn();
        $b = $this->conn();
        $w = $this->cfg->saveWorkload('tst-e', 'research', 'E', $this->def(), 'admin');
        $this->assertSame('active', $this->cfg->assign($w['id'], $a));
        $this->assertSame('unchanged', $this->cfg->assign($w['id'], $a));
        $this->assertTrue($this->cfg->mayDeliver($a, 'tst-e'));
        $this->assertFalse($this->cfg->mayDeliver($b, 'tst-e'));
        $this->assertSame('pending', $this->cfg->assign($w['id'], $b), 'Übergabe: Ziel wartet');
        $this->assertSame([], json_decode($this->cfg->packageFor($b), true)['workloads'], 'Ziel erhält Workload erst nach Freigabe');
        $this->assertSame([], json_decode($this->cfg->packageFor($a), true)['workloads'], 'Quelle verliert ihn sofort (stoppt nach laufendem Job)');
        $this->assertTrue($this->cfg->mayDeliver($a, 'tst-e'), 'Quelle darf laufenden Job noch abliefern');
        $this->assertFalse($this->cfg->mayDeliver($b, 'tst-e'));
        $this->cfg->markReleased($a, [['key' => 'tst-e', 'epoch' => 1]]);
        $this->assertCount(1, json_decode($this->cfg->packageFor($b), true)['workloads']);
        $this->assertTrue($this->cfg->mayDeliver($b, 'tst-e'));
        $this->assertFalse($this->cfg->mayDeliver($a, 'tst-e'));
        $this->assertSame(2, json_decode($this->cfg->packageFor($b), true)['workloads'][0]['epoch']);
    }

    public function testForcedHandoverAndUnassign(): void
    {
        $a = $this->conn();
        $b = $this->conn();
        $w = $this->cfg->saveWorkload('tst-f', 'research', 'F', $this->def(), 'admin');
        $this->cfg->assign($w['id'], $a);
        $this->assertSame('active', $this->cfg->assign($w['id'], $b, true));
        $this->assertFalse($this->cfg->mayDeliver($a, 'tst-f'));
        $this->cfg->unassign($w['id'], true);
        $this->assertFalse($this->cfg->mayDeliver($b, 'tst-f'));
    }

    public function testRuntimeWithoutFunctionCannotBeAssigned(): void
    {
        $c = $this->conn('author.submit');
        $w = $this->cfg->saveWorkload('tst-g', 'custom', 'G', $this->def(), 'admin');
        $this->expectException(\InvalidArgumentException::class);
        $this->cfg->assign($w['id'], $c);
    }

    public function testStaleRuntimeResultIsRejectedAs409(): void
    {
        $a = $this->conn();
        $b = $this->conn();
        $w = $this->cfg->saveWorkload('tst-h', 'research', 'H', $this->def(), 'admin');
        $this->cfg->assign($w['id'], $a);
        $this->cfg->assign($w['id'], $b, true);
        $raw = "age-encryption.org/v1\n-> X25519 " . str_repeat('A', 43) . "\n" . base64_encode('a') . "\n--- " . str_repeat('B', 43) . "\n" . str_repeat('a', 40);
        [$s, $body] = $this->push->result($a, ['agent_key' => 'tst-h', 'config_version' => 1, 'trigger' => 'schedule', 'window_utc' => '2026-12-20T10:00:00.000Z', 'ciphertext_b64' => base64_encode($raw), 'cipher_sha256' => hash('sha256', $raw), 'finished_at' => '2026-12-20T10:00:05.000Z']);
        $this->assertSame(409, $s);
        $this->assertSame('not_assigned', $body['error']);
        $this->expectException(\BlogSite\Connect\StaleAssignment::class);
        $this->push->events($a, ['events' => [['type' => 'run_started', 'agent_key' => 'tst-h', 'config_version' => 1, 'trigger' => 'schedule', 'window_utc' => '2026-12-20T10:00:00.000Z', 'at' => '2026-12-20T10:00:00.000Z']]]);
    }

    public function testFormBuildsValidDefinitionWithoutJson(): void
    {
        $d = ConfigService::definitionFromForm(['dname' => 'N', 'task' => 'T', 'instructions' => 'I', 'provider' => 'mock', 'skind' => 'weekly', 'stime' => '06:30', 'sweekday' => '2', 'stz' => 'Europe/Berlin',
            'tools' => '', 'recipients' => '', 'cost' => '0.5', 'runtime' => '', 'model' => '']);
        $this->assertArrayNotHasKey('sources', $d, 'direkte Quellen entfallen (ADR-CATALOG-012)');
        $this->assertSame(['kind' => 'weekly', 'timezone' => 'Europe/Berlin', 'time' => '06:30', 'weekday' => 2], $d['schedule']);
        $v = ConfigService::validateDefinition($d);
        $this->assertSame(0.5, $v['maxCostEur']);
        $this->assertTrue($v['review']);
        $this->expectException(\InvalidArgumentException::class);
        ConfigService::validateDefinition(ConfigService::definitionFromForm(['dname' => 'N', 'task' => 'T', 'instructions' => 'I', 'provider' => 'mock', 'skind' => 'interval', 'sminutes' => '1']));
    }

    public function testOnlyRuntimeAuthorAppAndStandaloneTypesCanBeCreated(): void
    {
        $svc = new \BlogSite\Connect\ConnectService($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        foreach (['openai', 'google', 'anthropic', 'foundry', 'research', 'crawler', 'mcp'] as $t) {
            try {
                $svc->begin('test-cfg-' . $t, $t, ['agent.sync'], 'x');
                $this->fail("{$t} darf keine Verbindung mehr sein");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $r = $svc->begin('test-cfg-author', 'author_app', ['agent.sync', 'agent.result'], 'x');
        $this->assertSame('author.submit', $this->pdo->query('SELECT scopes FROM connect_connections WHERE id = ' . (int) $r['id'])->fetchColumn());
        $d = $svc->begin('test-cfg-docker', 'docker', ['agent.sync', 'author.submit'], 'x');
        $this->assertSame('agent.sync', $this->pdo->query('SELECT scopes FROM connect_connections WHERE id = ' . (int) $d['id'])->fetchColumn(), 'author.submit nie bei Runtimes');
    }

    public function testProposalIsStoredValidatedAndAdoptedOnlyByAdmin(): void
    {
        $c = $this->conn();
        $in = ['agent_key' => 'tst-prop', 'config_version' => 3, 'definition' => $this->def()];
        $r = $this->push->propose($c, $in);
        $this->assertTrue($r['stored']);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM workloads WHERE workload_key = 'tst-prop'")->fetchColumn(), 'nie automatisch angelegt');
        foreach ([['publish' => true], ['apiKey' => 'sk-secret'], ['review' => false]] as $bad) {
            try {
                $this->push->propose($c, ['definition' => $this->def($bad)] + $in);
                $this->fail('Vorschlag mit unzulässigem Inhalt akzeptiert');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $list = $this->cfg->proposals($c);
        $this->assertCount(1, $list);
        $key = $this->cfg->adoptProposal((int) $list[0]['id'], $c, 'research', 'admin');
        $this->assertSame('tst-prop', $key);
        $this->assertSame([], $this->cfg->proposals($c));
        $pkg = json_decode($this->cfg->packageFor($c), true);
        $this->assertSame('tst-prop', $pkg['workloads'][0]['key']);
        $this->assertTrue($this->cfg->mayDeliver($c, 'tst-prop'));
    }

    public function testConvertLegacyConnectionCreatesDisabledWorkload(): void
    {
        $runtime = $this->conn();
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES ('test-cfg-Testme', 'openai', 'active', 'agent.sync,agent.result', 'x', NOW())")->execute();
        $old = (int) $this->pdo->lastInsertId();
        $key = $this->cfg->convertConnection($old, $runtime, 'admin');
        $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9-]{1,26}$/', $key);
        $w = $this->cfg->workload($key);
        $this->assertSame(0, (int) $w['w']['enabled']);
        $this->assertSame('openai', $w['w']['kind']);
        $this->assertSame('openai', $w['def']['provider']);
        $this->pdo->exec("DELETE FROM workloads WHERE workload_key = " . $this->pdo->quote($key));
        $this->expectException(\InvalidArgumentException::class);
        $this->cfg->convertConnection($runtime, $runtime, 'admin'); // kein Altyp
    }

    public function testRecipientsAreValidatedUsedAndRotated(): void
    {
        $k1 = 'age1' . str_repeat('q', 58);
        $k2 = 'age1' . str_repeat('p', 58);
        $id = $this->cfg->addRecipient('tst-redaktion', $k1, 'admin');
        foreach ([['tst-x', 'AGE-SECRET-KEY-1ABCDEF'], ['tst-y', 'age1kurz'], ['', $k2]] as [$n, $k]) {
            try {
                $this->cfg->addRecipient($n, $k, 'admin');
                $this->fail('ungültig akzeptiert');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            $this->cfg->addRecipient('tst-doppelt', $k1, 'admin');
            $this->fail('Duplikat akzeptiert');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame([$k1], $this->cfg->recipientKeys([$id]));
        $this->cfg->saveWorkload('tst-rec', 'custom', 'Rec', $this->def(['recipients' => [$k1]]), 'admin');
        $row = array_values(array_filter($this->cfg->recipients(), static fn($r) => $r['name'] === 'tst-redaktion'))[0];
        $this->assertSame(['Rec'], $row['used_by']);
        $this->assertSame(1, $this->cfg->rotateRecipient($id, 'tst-redaktion-neu', $k2, 'admin'));
        $this->assertSame([$k2], $this->cfg->workload('tst-rec')['def']['recipients']);
        $this->assertSame(2, (int) $this->cfg->workload('tst-rec')['w']['current_version']);
        $this->assertSame([], $this->cfg->recipientKeys([$id]), 'stillgelegter Empfänger wird nicht mehr vergeben');
    }

    public function testSecretReferencesAcceptEnvironmentStyleNamesButNeverKeys(): void
    {
        foreach (['GOOGLE_API_KEY', 'OPENAI_API_KEY', 'ANTHROPIC_API_KEY', 'AZURE_AI_API_KEY', 'openai-main', 'gemini_prod'] as $ok) {
            $this->assertTrue(ConfigService::validSecretRef($ok), $ok);
        }
        foreach (['sk-live-abc', 'sk_live_abc', 'AIzaSyA-1234567890abcdef', 'x', 'google api key', 'GOOGLE-API-KEY', '1234567890', 'ghp_abcdefghijkl'] as $bad) {
            $this->assertFalse(ConfigService::validSecretRef($bad), $bad);
        }
        $id = $this->cfg->saveProvider('tst-gp', 'google', 'gemini-x', [], 'GOOGLE_API_KEY', null);
        $this->assertGreaterThan(0, $id);
        $this->pdo->exec("DELETE FROM provider_profiles WHERE name = 'tst-gp'");
    }

    public function testModelDiscoveryCommandCarriesOnlyTheReferenceAndShowsLastResult(): void
    {
        $c = $this->conn();
        $this->cfg->saveProvider('tst-md', 'google', null, [], 'GOOGLE_API_KEY', null);
        $cmd = $this->cfg->requestModelDiscovery('tst-md', $c, 'oid');
        $row = $this->pdo->query("SELECT params FROM connect_commands WHERE id = '$cmd'")->fetch();
        $p = json_decode($row['params'], true);
        $this->assertSame(['profile' => 'tst-md', 'provider' => 'google', 'secret_ref' => 'GOOGLE_API_KEY'], $p);
        $this->push->ack($c, ['acks' => [['id' => $cmd, 'code' => 'ok', 'data' => ['n' => 2, 'm' => ['a', 'b']]]]]);
        $chk = $this->cfg->modelChecks()['tst-md'];
        $this->assertSame(['ok', ['a', 'b'], 2], [$chk['code'], $chk['models'], $chk['count']]);
        $this->expectException(\InvalidArgumentException::class);
        $this->cfg->requestModelDiscovery('tst-md', 999999999, 'oid');
    }

    public function testComponentTypesValidateTypeSpecificFields(): void
    {
        $base = $this->def();
        $mon = ConfigService::validateDefinition($base + ['component' => 'rss', 'monitor' => ['url' => 'https://example.org/feed', 'include' => ['KI'], 'exclude' => []]]);
        $this->assertSame('rss', $mon['component']);
        foreach ([['component' => 'rss'], ['component' => 'rss', 'monitor' => ['url' => 'http://example.org/f']], ['component' => 'web-monitor', 'monitor' => ['url' => 'https://u:p@example.org/']], ['component' => 'mcp-workflow', 'tools' => []], ['component' => 'nope']] as $bad) {
            try {
                ConfigService::validateDefinition($bad + $base);
                $this->fail('erwartet: Ablehnung ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $f = ConfigService::definitionFromForm(['dname' => 'N', 'task' => 'T', 'instructions' => 'I', 'component' => 'rss', 'monitor_url' => 'https://example.org/feed', 'monitor_include' => "KI\nCloud"]);
        $this->assertSame(['KI', 'Cloud'], $f['monitor']['include']);
    }

    public function testRuntimeAccessListsBothOriginsWithReadableNames(): void
    {
        $c = $this->conn();
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $users = new \BlogSite\Identity\AgentUsers($this->pdo, $now, null, '', str_repeat('s', 40), '');
        $r = $users->invite('zugriff@agent-test.invalid', 'Zugriff Test', 'de', [$c => 'viewer'], 'admin');
        $this->cfg->setUser($c, 'd085818d-dc3f-4c0c-8b3d-970ad5477bf6', 'operator', 'admin');
        $rows = $this->cfg->runtimeAccess($c);
        $agent = array_values(array_filter($rows, static fn($x) => $x['origin'] === 'agent'))[0];
        $this->assertSame(['Zugriff Test', 'zugriff@agent-test.invalid', 'viewer', 'invited'], [$agent['name'], $agent['detail'], $agent['role'], $agent['status']], 'Agent-Konto mit Name, E-Mail und Status');
        $entra = array_values(array_filter($rows, static fn($x) => $x['origin'] === 'entra'))[0];
        $this->assertSame('Entra-Benutzer d085818d', $entra['name']);
        $this->assertStringContainsString('d085818d-dc3f-4c0c-8b3d-970ad5477bf6', $entra['detail'], 'Entra: Objekt-ID bleibt nachvollziehbar');
        $this->assertSame('operator', $entra['role']);
        $this->pdo->exec("DELETE FROM agent_users WHERE email LIKE '%@agent-test.invalid'");
    }

    public function testAgentUsersAreShippedInPackageAndWithdrawalBumpsVersion(): void
    {
        $c = $this->conn();
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $users = new \BlogSite\Identity\AgentUsers($this->pdo, $now, null, '', str_repeat('s', 40), '');
        $r = $users->invite('pkg@agent-test.invalid', 'Paket Test', 'de', [$c => 'operator'], 'admin');
        $this->assertSame([], json_decode($this->cfg->packageFor($c), true)['users'], 'Eingeladene ohne Passwort stehen nicht im Paket');
        $this->pdo->exec("UPDATE agent_users SET status = 'active' WHERE id = " . (int) $r['id']);
        $pkg = json_decode($this->cfg->packageFor($c), true)['users'];
        $this->assertSame([['name' => 'Paket Test', 'oid' => 'au-' . $r['id'], 'role' => 'operator', 'sv' => 1]], $pkg);
        $this->assertArrayNotHasKey('email', $pkg[0]);
        $v = $this->cfg->current($c)['version'];
        $users->revokeSessions((int) $r['id']);
        $this->assertSame($v + 1, $this->cfg->current($c)['version'], 'Sitzungswiderruf erhöht die gewünschte Version');
        $users->unassign((int) $r['id'], $c);
        $this->assertSame($v + 2, $this->cfg->current($c)['version'], 'Entzug erhöht die gewünschte Version');
        $this->pdo->exec("DELETE FROM agent_users WHERE email LIKE '%@agent-test.invalid'");
    }

    public function testPackageCarriesMcpWishesOnlyForAssignedWorkloads(): void
    {
        $this->pdo->exec("DELETE FROM mcp_servers WHERE name = 'tst-mcp'");
        $this->pdo->prepare("INSERT INTO mcp_servers (name, url, description, allowed_tools, enabled, created_at, updated_at) VALUES ('tst-mcp', 'https://mcp.example.org/api', 'Test', ?, 1, NOW(), NOW())")->execute([json_encode(['lesen'])]);
        try {
            $c = $this->conn();
            $other = $this->conn();
            $w = $this->cfg->saveWorkload('tst-m', 'mcp_gateway', 'M', $this->def(['tools' => ['tst-mcp/lesen', 'tst-mcp/schreiben']]), 'admin');
            $this->cfg->assign($w['id'], $c);
            $mcp = json_decode($this->cfg->packageFor($c), true)['mcp'];
            $this->assertSame('tst-mcp', $mcp[0]['name']);
            $this->assertSame(['lesen', 'schreiben'], $mcp[0]['tools']);
            $this->assertSame(['lesen'], $mcp[0]['centrally_allowed'], 'zentral freigegeben ist nur, was die Registry erlaubt');
            $this->assertSame([], json_decode($this->cfg->packageFor($other), true)['mcp'], 'andere Runtimes erfahren nichts');
            $this->assertStringNotContainsString('token', strtolower($this->cfg->packageFor($c)));
        } finally {
            $this->pdo->exec("DELETE FROM mcp_servers WHERE name = 'tst-mcp'");
        }
    }

    public function testFormMergesPickedToolsAndModelAndRejectsBadToolFormat(): void
    {
        $d = ConfigService::definitionFromForm(['dname' => 'N', 'task' => 'T', 'instructions' => 'I', 'provider' => 'mock', 'tools_pick' => ['blog/article_search'], 'tools' => "blog/article_search\nrss/fetch", 'model' => '', 'model_pick' => 'gpt-x']);
        self::assertSame(['blog/article_search', 'rss/fetch'], $d['tools']);
        self::assertSame('gpt-x', $d['model']);
        $d['tools'] = ['nurname'];
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('falsche Format');
        ConfigService::validateDefinition($d);
    }

    public function testLegacySourceFieldsAreRejectedOrStripped(): void
    {
        $base = ['name' => 'N', 'task' => 'T', 'instructions' => 'I', 'provider' => 'google', 'review' => true, 'component' => 'custom'];
        foreach ([['sources' => ['https://a.example/feed']], ['webSearch' => true], ['catalogMode' => 'replace']] as $legacy) {
            try {
                ConfigService::validateDefinition($base + $legacy);
                $this->fail('Altfeld akzeptiert');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('ADR-CATALOG-012', $e->getMessage());
            }
        }
        $ok = ConfigService::validateDefinition($base + ['sources' => [], 'webSearch' => false]);
        $this->assertArrayNotHasKey('sources', $ok);
        $this->assertArrayNotHasKey('webSearch', $ok);
        $this->assertSame(['name' => 'N'], array_intersect_key(ConfigService::stripLegacy(['name' => 'N', 'sources' => ['x'], 'webSearch' => true]), ['name' => 1, 'sources' => 1, 'webSearch' => 1]));
        $form = ConfigService::definitionFromForm(['dname' => 'N', 'task' => 'T', 'instructions' => 'I', 'provider' => 'google', 'sources' => 'https://x.example', 'sources_pick' => ['https://y.example'], 'web_search_form' => '1', 'web_search' => '1']);
        $this->assertArrayNotHasKey('sources', $form, 'Formularfelder für Quellen werden ignoriert');
        $this->assertArrayNotHasKey('webSearch', $form);
    }

    public function testResearchNeedsCatalogAndNoToolsAsSource(): void
    {
        $r = ['name' => 'N', 'task' => 'T', 'instructions' => 'I', 'provider' => 'mock', 'review' => true, 'component' => 'research'];
        foreach ([$r, $r + ['catalogs' => ['blogsite.security-radar'], 'tools' => ['a/b']]] as $bad) {
            try {
                ConfigService::validateDefinition($bad);
                $this->fail('akzeptiert');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(['blogsite.security-radar'], ConfigService::validateDefinition($r + ['catalogs' => ['blogsite.security-radar']])['catalogs']);
    }

    public function testDeleteOnlyWhenNoRuntimeHoldsTheComponent(): void
    {
        $c = $this->conn();
        $w = $this->cfg->saveWorkload('tst-del', 'research', 'D', $this->def(), 'admin');
        $this->cfg->assign($w['id'], $c);
        try {
            $this->cfg->delete($w['id']);
            $this->fail('zugewiesene Komponente darf nicht gelöscht werden');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('noch einer Runtime zugewiesen', $e->getMessage());
        }
        $this->cfg->delete($w['id'], true); // erzwungen: löst die Zuweisung sofort
        $this->assertNull($this->cfg->workload('tst-del'));
        $this->assertSame([], $this->cfg->current($c)['workloads'] ?? [], 'nicht mehr im Paket der Runtime');
    }

    public function testDeliveryOptionFromFormAndValidation(): void
    {
        $form = ['dname' => 'N', 'task' => 'T', 'instructions' => 'I', 'provider' => 'mock', 'skind' => 'manual'];
        $this->assertArrayNotHasKey('delivery', ConfigService::definitionFromForm($form), 'Formular ohne Option: unverändert (verschlüsselt)');
        $this->assertSame('plain', ConfigService::definitionFromForm($form + ['delivery_form' => '1'])['delivery'], 'Häkchen aus = Klartext');
        $this->assertSame('encrypted', ConfigService::definitionFromForm($form + ['delivery_form' => '1', 'encrypt_results' => '1'])['delivery']);
        $plain = ConfigService::validateDefinition(ConfigService::definitionFromForm($form + ['delivery_form' => '1']));
        $this->assertSame('plain', $plain['delivery']);
        $this->expectException(\InvalidArgumentException::class);
        ConfigService::validateDefinition(ConfigService::definitionFromForm($form) + ['delivery' => 'bogus']);
    }

    public function testCatalogSelectionFromFormAndValidation(): void
    {
        $form = ['dname' => 'N', 'task' => 'T', 'instructions' => 'I', 'provider' => 'mock', 'skind' => 'manual'];
        $this->assertArrayNotHasKey('catalogs', ConfigService::definitionFromForm($form), 'Formular ohne Auswahl: unverändert');
        $d = ConfigService::definitionFromForm($form + ['catalogs_form' => '1', 'catalogs_pick' => ['blogsite.security-radar', 'Bad Key', 'blogsite.security-radar']]);
        $this->assertSame(['blogsite.security-radar'], $d['catalogs']);
        $this->assertArrayNotHasKey('catalogMode', $d);
        $ok = ConfigService::validateDefinition($d);
        $this->assertSame(['blogsite.security-radar'], $ok['catalogs']);
        foreach ([['catalogs' => ['Bad Key']], ['catalogs' => 'x'], ['catalogs' => array_fill(0, 11, 'abc')]] as $bad) {
            try {
                ConfigService::validateDefinition(ConfigService::definitionFromForm($form) + $bad);
                $this->fail('akzeptiert');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
