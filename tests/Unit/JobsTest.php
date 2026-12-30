<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Azure\{AzureConnections, QueueClient};
use BlogSite\Mcp\Jobs;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

final class JobsTest extends TestCase
{
    private \PDO $pdo;
    private Jobs $jobs;
    private AzureConnections $az;
    private int $group;
    private int $member;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM mcp_jobs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 026.');
        }
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->jobs = new Jobs($this->pdo, $now);
        $this->az = new AzureConnections($this->pdo, $now);
        $this->clean();
        $a = $this->az->save('tst-jobs-az', 'd085818d-dc3f-4c0c-8b3d-970ad5477bf6', '', '', 'blogqueue01', '');
        $this->group = $this->az->saveGroup('tst-jobs-grp', '', $a, 'jobs-a');
        $this->member = $this->conn();
        $this->az->setGroupMember($this->group, $this->member, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM articles WHERE slug LIKE 'tst-jobs-%'");
        $this->pdo->exec("DELETE FROM processing_groups WHERE name LIKE 'tst-jobs-%'");
        $this->pdo->exec("DELETE FROM azure_connections WHERE name LIKE 'tst-jobs-%'");
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-job-%'");
    }

    private function conn(): int
    {
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['test-job-' . bin2hex(random_bytes(3))]);
        return (int) $this->pdo->lastInsertId();
    }

    public function testRegisterIsIdempotentAndValidates(): void
    {
        $a = $this->jobs->register($this->group, 'probe.ping', ['n' => 1], null, 'idem-key-0001', 'tester');
        $b = $this->jobs->register($this->group, 'probe.ping', ['n' => 1], null, 'idem-key-0001', 'tester');
        $this->assertTrue($a['created']);
        $this->assertFalse($b['created']);
        $this->assertSame($a['id'], $b['id']);
        try {
            $this->jobs->register($this->group, 'probe.ping', ['n' => 2], null, 'idem-key-0001', 'tester');
            $this->fail('Konflikt erwartet (ADR-CONNECT-019)');
        } catch (\BlogSite\Mcp\McpError $e) {
            $this->assertSame('idempotency_conflict', $e->errorCode);
        }
        foreach ([['evil.exec', []], ['probe.ping', ['x' => str_repeat('a', 64001)]]] as [$op, $pl]) {
            try {
                $this->jobs->register($this->group, $op, $pl, null, null, 't');
                $this->fail();
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDispatchSendsOnlyMetadataAndFailureStaysVisibleThenRetries(): void
    {
        $id = $this->jobs->register($this->group, 'article.draft.request', ['topic' => 'Geheimwort-XYZ'], 'redaktion', null, 'tester')['id'];
        $fail = new QueueClient('blogqueue01', fn() => 'T', fn() => [503, [], '']);
        $this->assertFalse($this->jobs->dispatch($id, $fail, 'jobs-a'));
        $j = $this->jobs->get($id);
        $this->assertSame(['registered', 'send_pending', 1], [$j['state'], $j['code'], (int) $j['send_attempts']]);
        $this->assertSame(0, $this->jobs->retryDue(fn() => [$fail, 'jobs-a']), 'Backoff: noch nicht fällig');
        $this->pdo->exec("UPDATE mcp_jobs SET next_send_at = '2000-01-01 00:00:00' WHERE id = '$id'");
        $sent = [];
        $ok = new QueueClient('blogqueue01', fn() => 'T', function ($m, $u, $h, $body) use (&$sent) {
            $sent[] = $body;
            return [201, [], ''];
        });
        $this->assertSame(1, $this->jobs->retryDue(fn() => [$ok, 'jobs-a']));
        $this->assertSame('enqueued', $this->jobs->get($id)['state']);
        $text = base64_decode((string) preg_replace('/.*<MessageText>(.*)<\/MessageText>.*/', '$1', $sent[0]));
        $this->assertStringContainsString($id, $text);
        $this->assertStringNotContainsString('Geheimwort', $text, 'Nutzdaten gehören nicht in die Queue');
    }

    public function testClaimOnlyForGroupMembersAndStateMachine(): void
    {
        $id = $this->jobs->register($this->group, 'probe.ping', ['a' => 1], null, null, 'tester')['id'];
        $this->jobs->dispatch($id, new QueueClient('blogqueue01', fn() => 'T', fn() => [201, [], '']), 'jobs-a');
        $outsider = $this->conn();
        $this->assertNull($this->jobs->claim($outsider, $id));
        $c = $this->jobs->claim($this->member, $id);
        $this->assertSame(['probe.ping', ['a' => 1]], [$c['op'], $c['payload']]);
        $this->assertSame('claimed', $this->jobs->get($id)['state']);
        $this->assertFalse($this->jobs->report($outsider, $id, 'done', null), 'fremde Runtime darf nichts melden');
        $this->assertTrue($this->jobs->report($this->member, $id, 'running', null));
        $this->assertFalse($this->jobs->report($this->member, $id, 'enqueued', null), 'kein Rückschritt');
        $this->assertTrue($this->jobs->report($this->member, $id, 'result_received', null));
        $this->assertTrue($this->jobs->report($this->member, $id, 'done', null));
        $this->assertTrue($this->jobs->report($this->member, $id, 'done', null), 'idempotent');
        $this->assertNull($this->jobs->claim($this->member, $id), 'abgeschlossen');
        $this->assertGreaterThanOrEqual(1, $this->jobs->counts()['done'] ?? 0); // global: die Dev-DB kann weitere erledigte Aufträge enthalten
    }

    public function testClaimOfReviewAndRevisionCarriesOnlyPublicArticleText(): void
    {
        $ins = $this->pdo->prepare("INSERT INTO articles (slug, lang, translation_group, kind, title, summary, category, body_md, body_html, body_text, ai_assisted, published_at, status, is_test_data) VALUES (?,?,?,'blog',?,'Kurz','','x','<p>x</p>',?,0,NOW(),?,1)");
        $ins->execute(['tst-jobs-pub', 'de', 'tst-jobs-pub', 'Öffentlicher Titel', 'Öffentlicher Text', 'published']);
        $ins->execute(['tst-jobs-draft', 'de', 'tst-jobs-draft', 'Entwurf', 'GEHEIMER ENTWURF', 'draft']);
        $rev = $this->jobs->register($this->group, 'article.revise.request', ['slug' => 'tst-jobs-pub', 'kind' => 'blog', 'language' => 'de', 'instruction' => 'kürzer'], 'redaktion', null, 'tester')['id'];
        $c = $this->jobs->claim($this->member, $rev);
        $this->assertSame(['Öffentlicher Titel', 'Öffentlicher Text'], [$c['payload']['article']['title'], $c['payload']['article']['text']]);
        $this->assertSame('kürzer', $c['payload']['instruction']);
        $rv = $this->jobs->register($this->group, 'article.review.request', ['slug' => 'tst-jobs-draft', 'kind' => 'blog', 'language' => 'de', 'focus' => 'all'], 'redaktion', null, 'tester')['id'];
        $d = $this->jobs->claim($this->member, $rv);
        $this->assertSame(['missing' => true], $d['payload']['article'], 'unveröffentlichte Inhalte werden nie geliefert');
        $this->assertStringNotContainsString('GEHEIM', json_encode($d));
    }

    public function testExpiredJobFailsAndPackageCarriesQueueForMembersOnly(): void
    {
        $id = $this->jobs->register($this->group, 'probe.ping', [], null, null, 't', 60)['id'];
        $this->pdo->exec("UPDATE mcp_jobs SET expires_at = '2000-01-01 00:00:00' WHERE id = '$id'");
        $this->assertNull($this->jobs->claim($this->member, $id));
        $this->assertSame(['failed', 'expired'], [$this->jobs->get($id)['state'], $this->jobs->get($id)['code']]);
        $cfg = new \BlogSite\Connect\ConfigService($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $pkg = json_decode($cfg->packageFor($this->member), true);
        $this->assertEquals(['account' => 'blogqueue01', 'queue' => 'jobs-a', 'tenant' => 'd085818d-dc3f-4c0c-8b3d-970ad5477bf6', 'client_id' => null], $pkg['azure']);
        $this->assertArrayNotHasKey('azure', json_decode($cfg->packageFor($this->conn()), true));
    }

    public function testFailedJobCanBeRetriedAsNewJobWithCurrentComponent(): void
    {
        $r = $this->jobs->register($this->group, 'article.draft.request', ['topic' => 'x'], 'alt-komp', null, 'admin');
        $this->jobs->finish($r['id'], 'failed', 'unknown_component');
        try {
            $this->jobs->retryAsNew($r['id'], 'admin');
            $this->fail('ohne Komponente der Gruppe darf nichts angelegt werden');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('keine Komponente', $e->getMessage());
        }
        $this->pdo->prepare('UPDATE processing_groups SET mcp_component = ? WHERE id = ?')->execute(['schufter', $this->group]);
        $new = $this->jobs->retryAsNew($r['id'], 'admin');
        $this->assertNotSame($r['id'], $new);
        $j = $this->jobs->get($new);
        $this->assertSame('registered', $j['state']);
        $this->assertSame('schufter', $j['component']);
        $this->assertSame('article.draft.request', $j['operation']);
        $this->assertSame(['topic' => 'x'], json_decode((string) $j['payload'], true));
        $this->assertSame('failed', $this->jobs->get($r['id'])['state'], 'der alte Auftrag bleibt als Historie');
        $ok = $this->jobs->register($this->group, 'article.draft.request', [], 'schufter', null, 'admin');
        $this->expectException(\InvalidArgumentException::class);
        $this->jobs->retryAsNew($ok['id'], 'admin'); // nicht fehlgeschlagen
    }
}
