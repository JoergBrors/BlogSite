<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Azure\{AzureConnections, QueueClient};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

final class AzureConnectionsTest extends TestCase
{
    private \PDO $pdo;
    private AzureConnections $az;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM azure_connections LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 025.');
        }
        $this->az = new AzureConnections($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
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
        $this->pdo->exec("DELETE FROM processing_groups WHERE name LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM azure_connections WHERE name LIKE 'tst-%'");
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-az-%'");
    }

    private function conn(): int
    {
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['test-az-' . bin2hex(random_bytes(3))]);
        return (int) $this->pdo->lastInsertId();
    }

    public function testValidationRejectsBadIdentifiers(): void
    {
        foreach ([['tst-a', 'nicht-guid', '', '', 'acct123'], ['tst-a', 'd085818d-dc3f-4c0c-8b3d-970ad5477bf6', '', '', 'Bad_Acct'], ['TST', 'd085818d-dc3f-4c0c-8b3d-970ad5477bf6', '', '', 'acct123'], ['tst-a', 'd085818d-dc3f-4c0c-8b3d-970ad5477bf6', '', 'rg; rm -rf', 'acct123']] as [$n, $t, $s, $r, $a]) {
            try {
                $this->az->save($n, $t, $s, $r, $a, '');
                $this->fail('Ablehnung erwartet');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testGroupsIdentitiesAndSetupSteps(): void
    {
        $tenant = 'd085818d-dc3f-4c0c-8b3d-970ad5477bf6';
        $a = $this->az->save('tst-az', $tenant, '', 'rg-blog', 'blogqueue01', '');
        $g = $this->az->saveGroup('tst-grp', 'Redaktion', $a, 'redaktion-jobs');
        $c = $this->conn();
        $this->assertNull($this->az->queueFor($c), 'ohne Mitgliedschaft keine Queue');
        $this->az->setGroupMember($g, $c, true);
        $this->az->planIdentity($a, $c, '11111111-2222-3333-4444-555555555555');
        $q = $this->az->queueFor($c);
        $this->assertSame(['blogqueue01', 'redaktion-jobs', $tenant, '11111111-2222-3333-4444-555555555555'], [$q['account'], $q['queue'], $q['tenant'], $q['client_id']]);
        $this->assertSame(1, $this->az->reportCertificate($c, str_repeat('ab', 32), '2027-12-01T00:00:00Z'));
        $this->assertSame('cert_reported', $this->az->identities($a)[0]['status']);
        $der = random_bytes(900);
        $this->assertNull($this->az->runtimeCertDer($c));
        $this->assertSame(1, $this->az->reportCertificate($c, hash('sha256', $der), '2027-12-01T00:00:00Z', base64_encode($der)));
        $this->assertSame($der, $this->az->runtimeCertDer($c), 'öffentliches Zertifikat wird gespeichert');
        try {
            $this->az->reportCertificate($c, str_repeat('cd', 32), '2027-12-01T00:00:00Z', base64_encode($der));
            $this->fail('Zertifikat mit falschem Fingerabdruck muss abgelehnt werden');
        } catch (\InvalidArgumentException) {
            $this->assertSame($der, $this->az->runtimeCertDer($c));
        }
        $this->az->revokeIdentity($a, $c);
        $this->assertNull($this->az->queueFor($c)['client_id']);
        $cli = implode("\n", array_column($this->az->setupSteps($a, 'redaktion-jobs'), 'cli'));
        $this->assertStringContainsString('--allow-shared-key-access false', $cli);
        $this->assertStringContainsString('Storage Queue Data Message Processor', $cli);
        $this->assertStringNotContainsString('--account-key', $cli);
    }

    public function testQueueClientSendsBase64WithBearerAndReadsCount(): void
    {
        $seen = [];
        $t = function (string $m, string $url, array $h, string $body) use (&$seen): array {
            $seen[] = [$m, $url, $h, $body];
            return $m === 'POST' ? [201, [], ''] : [200, ['x-ms-approximate-messages-count' => '7'], ''];
        };
        $q = new QueueClient('blogqueue01', fn() => 'TOK', $t);
        $q->put('jobs-a', '{"jobId":"j1"}');
        $this->assertSame('POST', $seen[0][0]);
        $this->assertStringStartsWith('https://blogqueue01.queue.core.windows.net/jobs-a/messages?messagettl=', $seen[0][1]);
        $this->assertSame('Bearer TOK', $seen[0][2]['authorization']);
        $this->assertStringContainsString(base64_encode('{"jobId":"j1"}'), $seen[0][3]);
        $this->assertStringNotContainsString('TOK', $seen[0][1] . $seen[0][3]);
        $this->assertSame(7, $q->approximateCount('jobs-a'));
        foreach (['Bad_Name', 'a'] as $bad) {
            try {
                $q->put($bad, 'x');
                $this->fail();
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\RuntimeException::class);
        (new QueueClient('blogqueue01', fn() => 'T', fn() => [403, [], '']))->put('jobs-a', 'x');
    }

    public function testProbesAreValidatedAndHaveHints(): void
    {
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $pr = new \BlogSite\Connect\Probes($this->pdo, $now);
        $c = $this->conn();
        $cmd = $pr->request($c, 'feed', ['url' => 'https://example.org/'], 'oid');
        $this->assertSame(26, strlen($cmd));
        foreach ([['feed', ['url' => 'http://example.org']], ['secret', ['ref' => 'sk-live-abc']], ['zzz', []], ['mcp', ['server' => 'Bad Name']], ['mcp', ['url' => 'http://mcp.example.org/mcp', 'name' => 'cve']], ['mcp', ['url' => 'https://mcp.example.org/mcp', 'name' => 'Bad Name']], ['schedule', ['kind' => 'x']]] as [$t, $in]) {
            try {
                $pr->request($c, $t, $in, 'oid');
                $this->fail($t);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(26, strlen($pr->request($c, 'mcp', ['url' => 'https://mcp.example.org/mcp', 'name' => 'cve'], 'oid')));
        $this->assertContains('feed', array_column($pr->recent(), 'type'));
        $this->assertStringContainsString('Message Processor', \BlogSite\Connect\Probes::hint('azure', 'queue_forbidden'));
    }
}
