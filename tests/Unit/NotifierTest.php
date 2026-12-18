<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Agents\{JobQueue, Mailer, Notifier, PhpMailer, Registry};
use PHPUnit\Framework\TestCase;

final class NotifierTest extends TestCase
{
    private ?\PDO $pdo = null;
    private \Closure $now;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM notification_log LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema (Migration 010) verfügbar.');
        }
        $this->now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->clean();
    }

    protected function tearDown(): void
    {
        if ($this->pdo) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM agents WHERE agent_key LIKE 'test-%'");
        $this->pdo->exec('DELETE FROM notification_log WHERE ref NOT IN (SELECT id FROM review_tasks)');
    }

    private function task(): int
    {
        $def = json_encode(['provider' => 'mock', 'model' => 'm', 'instructions_ref' => 'a.md', 'recipients' => ['age1' . str_repeat('q', 58)], 'schedule' => ['kind' => 'manual']]);
        $r = (new Registry($this->pdo, $this->now))->save('test-nt-agent', $def, null);
        $q = new JobQueue($this->pdo, $this->now);
        $job = $q->enqueue($r['id'], $r['version'], 'manual', null, 3);
        $c = $q->claim('test-nt');
        $q->complete($job, $c['fence'], "age-encryption.org/v1\n" . str_repeat('A', 40) . uniqid(), null, null);
        return (int) $this->pdo->query("SELECT id FROM review_tasks WHERE result_id = (SELECT id FROM agent_results WHERE job_id = {$job})")->fetchColumn();
    }

    private function fake(bool $ok = true): Mailer
    {
        return new class($ok) implements Mailer {
            public array $sent = [];
            public function __construct(private bool $ok) {}
            public function send(array $to, string $from, string $subject, string $body): bool { $this->sent[] = compact('to', 'from', 'subject', 'body'); return $this->ok; }
        };
    }

    public function testRecipientParsing(): void
    {
        $this->assertSame(['a@example.org', 'b@example.org'], Notifier::parseRecipients(' a@example.org, b@example.org ,a@example.org'));
        foreach ([null, '', 'kein-mail', 'a@example.org, x', "a@example.org\nBcc: evil@example.org", 'a@example.org,b@e.org,c@e.org,d@e.org,e@e.org,f@e.org', 'Name <a@example.org>'] as $bad) {
            $this->assertSame([], Notifier::parseRecipients($bad), (string) json_encode($bad));
        }
    }

    public function testOneMailPerTaskNoContentAndRetryAfterFailure(): void
    {
        $tid = $this->task();
        $m = $this->fake(false);
        $n = new Notifier($this->pdo, $m, ['team@example.org'], 'noreply@example.org', 'https://blog.example.org/', $this->now);
        $this->assertSame(0, $n->notifyNew(), 'Versandfehler meldet nichts als gesendet');
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM notification_log WHERE kind = 'task_new' AND ref = {$tid}")->fetchColumn(), 'nach Fehler erneuter Versuch möglich');
        $ok = $this->fake(true);
        $n = new Notifier($this->pdo, $ok, ['team@example.org'], 'noreply@example.org', 'https://blog.example.org/', $this->now);
        $this->assertGreaterThanOrEqual(1, $n->notifyNew());
        $this->assertCount(1, $ok->sent);
        $mail = $ok->sent[0];
        $this->assertSame('[BlogSite] Neue Prüfaufgabe', $mail['subject']);
        $this->assertStringContainsString('https://blog.example.org/workspace/agenten', $mail['body']);
        $this->assertStringNotContainsString('test-nt-agent', $mail['subject'] . $mail['body'], 'keine Agentennamen');
        $this->assertSame(0, $n->notifyNew(), 'zweiter Lauf sendet nichts erneut');
        $this->assertCount(1, $ok->sent);
    }

    public function testOverdueOnlyOnceAndNotWithoutRecipients(): void
    {
        $tid = $this->task();
        $this->pdo->exec("UPDATE review_tasks SET created_at = '2000-01-01 00:00:00' WHERE id = {$tid}");
        $this->assertSame(0, (new Notifier($this->pdo, $this->fake(), [], 'a@example.org', 'https://x.example', $this->now))->notifyOverdue(), 'ohne Empfänger kein Versand');
        $ok = $this->fake();
        $n = new Notifier($this->pdo, $ok, ['team@example.org'], 'noreply@example.org', 'https://blog.example.org', $this->now);
        $this->assertGreaterThanOrEqual(1, $n->notifyOverdue(3));
        $this->assertSame('[BlogSite] Prüfaufgabe überfällig', $ok->sent[0]['subject']);
        $this->assertSame(0, $n->notifyOverdue(3));
        $this->assertSame(1, count($ok->sent));
    }

    public function testPhpMailerRejectsHeaderInjection(): void
    {
        $m = new PhpMailer();
        $this->assertFalse($m->send(["a@example.org\r\nBcc: x@example.org"], 'f@example.org', 's', 'b'));
        $this->assertFalse($m->send(['a@example.org'], "f@example.org\nX: y", 's', 'b'));
        $this->assertFalse($m->send(['a@example.org'], 'f@example.org', "Betreff\r\nBcc: x@example.org", 'b'));
        $this->assertFalse($m->send([], 'f@example.org', 's', 'b'));
    }

    public function testCertificateExpiryOncePerStageAndNoSecrets(): void
    {
        $ref = random_int(1, 1 << 40);
        $this->pdo->exec('DELETE FROM notification_log WHERE ref = ' . $ref);
        $ok = $this->fake();
        $n = new Notifier($this->pdo, $ok, ['team@example.org'], 'noreply@example.org', 'https://blog.example.org', $this->now);
        $item = fn(string $st, int $days) => [['name' => 'Entra-Anmeldezertifikat', 'status' => $st, 'days' => $days, 'ref' => $ref, 'detail' => '/geheim/pfad/key.pem SHA-1 ABC']];
        $this->assertSame(0, $n->notifySecrets($item('ok', 200)), 'gesunde Zertifikate lösen nichts aus');
        $this->assertSame(1, $n->notifySecrets($item('warn', 50)));
        $this->assertSame(0, $n->notifySecrets($item('warn', 49)), 'gleiche Stufe nur einmal');
        $this->assertSame(1, $n->notifySecrets($item('critical', 10)));
        $this->assertSame(1, $n->notifySecrets($item('critical', -2)), 'abgelaufen ist eine eigene Stufe');
        $this->assertSame(0, $n->notifySecrets($item('critical', -3)));
        $this->assertCount(3, $ok->sent);
        $this->assertStringContainsString('läuft in 50 Tagen ab', $ok->sent[0]['body']);
        $this->assertStringContainsString('ABGELAUFEN seit 2 Tagen', $ok->sent[2]['body']);
        foreach ($ok->sent as $m) {
            $this->assertStringNotContainsString('geheim', $m['body'] . $m['subject']);
            $this->assertStringNotContainsString('SHA-1', $m['body']);
        }
        // Erneuertes Zertifikat (neue ref) meldet wieder
        $ref2 = $ref + 1;
        $this->pdo->exec('DELETE FROM notification_log WHERE ref = ' . $ref2);
        $this->assertSame(1, $n->notifySecrets([['name' => 'Entra-Anmeldezertifikat', 'status' => 'warn', 'days' => 55, 'ref' => $ref2]]));
        // Versandfehler: erneuter Versuch bleibt möglich
        $ref3 = $ref + 2;
        $bad = new Notifier($this->pdo, $this->fake(false), ['team@example.org'], 'noreply@example.org', 'https://x.example', $this->now);
        $this->assertSame(0, $bad->notifySecrets([['name' => 'X', 'status' => 'warn', 'days' => 30, 'ref' => $ref3]]));
        $this->assertSame(1, $n->notifySecrets([['name' => 'X', 'status' => 'warn', 'days' => 30, 'ref' => $ref3]]));
        $this->pdo->exec("DELETE FROM notification_log WHERE ref IN ({$ref}, {$ref2}, {$ref3})");
    }
}
