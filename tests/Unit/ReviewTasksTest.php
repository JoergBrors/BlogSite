<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Agents\{JobQueue, Registry, ReviewTasks};
use BlogSite\Auth\{Authorization as A, Identity};
use BlogSite\Editorial\{DraftRejected, DraftRepository, WorkflowDenied};
use PHPUnit\Framework\TestCase;

final class ReviewTasksTest extends TestCase
{
    private ?\PDO $pdo = null;
    private \Closure $now;
    private Identity $ed;
    private Identity $ed2;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM review_tasks LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema (Migration 007) verfügbar.');
        }
        $this->now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->ed = new Identity('t', 'test-rt-ed1', 'E1', [A::EDITOR]);
        $this->ed2 = new Identity('t', 'test-rt-ed2', 'E2', [A::EDITOR]);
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
        $this->pdo->exec("DELETE FROM drafts WHERE author_oid LIKE 'test-rt-%'");
    }

    private function age(string $t): string
    {
        return "age-encryption.org/v1\n" . str_repeat('A', 40) . $t;
    }

    /** @return array{0:ReviewTasks,1:int,2:string} Aufgaben-Service, Aufgaben-ID, Chiffrat */
    private function task(string $tail = 'x'): array
    {
        $def = json_encode(['provider' => 'mock', 'model' => 'm', 'instructions_ref' => 'a.md', 'recipients' => ['age1' . str_repeat('q', 58)], 'schedule' => ['kind' => 'manual']]);
        $r = (new Registry($this->pdo, $this->now))->save('test-rt-agent', $def, null);
        $q = new JobQueue($this->pdo, $this->now);
        $job = $q->enqueue($r['id'], $r['version'], 'manual', null, 3);
        $c = $q->claim('test-rt-worker');
        $cipher = $this->age($tail);
        $this->assertSame('ok', $q->complete($job, $c['fence'], $cipher, null, null));
        $tid = (int) $this->pdo->query("SELECT id FROM review_tasks WHERE result_id = (SELECT id FROM agent_results WHERE job_id = {$job})")->fetchColumn();
        return [new ReviewTasks($this->pdo, new DraftRepository($this->pdo), $this->now), $tid, $cipher];
    }

    public function testResultCreatesExactlyOneOpenTask(): void
    {
        [$svc, $tid] = $this->task();
        $this->assertGreaterThan(0, $tid);
        $row = $this->pdo->query("SELECT state, draft_id FROM review_tasks WHERE id = {$tid}")->fetch();
        $this->assertSame(['open', null], [$row['state'], $row['draft_id']]);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM review_tasks t JOIN agent_results r ON r.id = t.result_id JOIN agents a ON a.id = r.agent_id WHERE a.agent_key = 'test-rt-agent'")->fetchColumn());
        $this->assertGreaterThanOrEqual(1, $svc->openCount());
    }

    public function testAdoptCopiesCiphertextAsEditorsDraftExactlyOnce(): void
    {
        [$svc, $tid, $cipher] = $this->task('adopt');
        $draftId = $svc->adopt($this->ed, $tid);
        $d = $this->pdo->query("SELECT author_oid, status, ciphertext, version_no FROM drafts WHERE id = " . $this->pdo->quote($draftId))->fetch();
        $this->assertSame(['test-rt-ed1', 'DRAFT', 1], [$d['author_oid'], $d['status'], (int) $d['version_no']]);
        $this->assertSame($cipher, $d['ciphertext']);
        $t = $this->pdo->query("SELECT state, draft_id, resolved_by FROM review_tasks WHERE id = {$tid}")->fetch();
        $this->assertSame(['adopted', $draftId, 'test-rt-ed1'], [$t['state'], $t['draft_id'], $t['resolved_by']]);
        foreach ([$this->ed, $this->ed2] as $who) {
            try {
                $svc->adopt($who, $tid);
                $this->fail('doppelt übernommen');
            } catch (DraftRejected) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            $svc->dismiss($this->ed2, $tid, 'duplikat');
            $this->fail('erledigte Aufgabe verwerfbar');
        } catch (DraftRejected) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM drafts WHERE author_oid LIKE 'test-rt-%'")->fetchColumn());
    }

    public function testDismissNeedsFixedCodeAndRolesAreEnforced(): void
    {
        [$svc, $tid] = $this->task('dismiss');
        foreach ([new Identity('t', 'test-rt-a', 'A', [A::AUTHOR]), new Identity('t', 'test-rt-r', 'R', [A::REVIEWER]), new Identity('t', 'test-rt-p', 'P', [A::PUBLISHER]), new Identity('t', 'test-rt-m', 'M', [A::ADMIN]), new Identity('t', 'test-rt-g', 'G', [A::AGENT]), new Identity('t', 'test-rt-ge', 'G', [A::EDITOR, A::AGENT])] as $who) {
            foreach ([fn() => $svc->adopt($who, $tid), fn() => $svc->dismiss($who, $tid, 'duplikat'), fn() => $svc->list($who)] as $call) {
                try {
                    $call();
                    $this->fail('Rolle ' . implode(',', $who->roles));
                } catch (WorkflowDenied) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        try {
            $svc->dismiss($this->ed, $tid, 'Freitext <b>');
            $this->fail('Freitext');
        } catch (DraftRejected) {
            $this->addToAssertionCount(1);
        }
        $svc->dismiss($this->ed, $tid, 'ungenau');
        $this->assertSame('dismissed', $this->pdo->query("SELECT state FROM review_tasks WHERE id = {$tid}")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM drafts WHERE author_oid LIKE 'test-rt-%'")->fetchColumn(), 'Verwerfen legt keinen Entwurf an');
    }

    public function testFailedAdoptionReopensTask(): void
    {
        [$svc, $tid] = $this->task('limit');
        $ins = $this->pdo->prepare("INSERT INTO drafts (id, author_oid, ciphertext, cipher_sha256) VALUES (?,?,?,?)");
        for ($i = 0; $i < 200; $i++) {
            $ins->execute([sprintf('%026d', $i + 1), 'test-rt-ed1', $this->age('f' . $i), hash('sha256', (string) $i)]);
        }
        try {
            $svc->adopt($this->ed, $tid);
            $this->fail('Entwurfsgrenze');
        } catch (DraftRejected) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('open', $this->pdo->query("SELECT state FROM review_tasks WHERE id = {$tid}")->fetchColumn(), 'Aufgabe bleibt offen, wenn die Übernahme scheitert');
        $this->pdo->exec("DELETE FROM drafts WHERE author_oid = 'test-rt-ed1'");
        $this->assertNotSame('', $svc->adopt($this->ed2, $tid));
    }

    public function testAdminSummaryCountsOpenTasksAndWarnsWhenOld(): void
    {
        [$svc, $tid] = $this->task();
        $mon = new \BlogSite\Agents\Monitor($this->pdo, $this->now, new \DateTimeZone('Europe/Berlin'));
        $before = $mon->reviewSummary();
        $this->assertGreaterThanOrEqual(1, $before['open']);
        $this->pdo->exec("UPDATE review_tasks SET created_at = '2000-01-01 00:00:00' WHERE id = {$tid}");
        $s = $mon->reviewSummary();
        $this->assertTrue($s['overdue']);
        $this->assertSame('2000-01-01 00:00:00', $s['oldest']);
        $this->pdo->exec("UPDATE review_tasks SET state = 'dismissed' WHERE id = {$tid}");
        $this->assertSame($before['open'] - 1, $mon->reviewSummary()['open']);
    }

    public function testAssignmentIsExclusiveExpiresAndOnlyAssigneeCanReleaseOrResolve(): void
    {
        [$svc, $tid] = $this->task('assign');
        $svc->assign($this->ed, $tid);
        $svc->assign($this->ed, $tid); // erneut zuweisen an sich selbst ist harmlos
        foreach ([fn() => $svc->assign($this->ed2, $tid), fn() => $svc->adopt($this->ed2, $tid), fn() => $svc->dismiss($this->ed2, $tid, 'duplikat'), fn() => $svc->release($this->ed2, $tid)] as $call) {
            try {
                $call();
                $this->fail('fremde Zuweisung umgangen');
            } catch (DraftRejected) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('test-rt-ed1', $this->pdo->query("SELECT assigned_to FROM review_tasks WHERE id = {$tid}")->fetchColumn());
        $svc->release($this->ed, $tid);
        $this->assertNull($this->pdo->query("SELECT assigned_to FROM review_tasks WHERE id = {$tid}")->fetchColumn());
        $svc->assign($this->ed2, $tid);
        // abgelaufene Zuweisung: andere Person darf übernehmen
        $this->pdo->exec("UPDATE review_tasks SET assigned_at = '2000-01-01 00:00:00' WHERE id = {$tid}");
        $this->assertNotSame('', $svc->adopt($this->ed, $tid));
    }

    public function testAssignmentNeedsEditorRoleAndOpenTask(): void
    {
        [$svc, $tid] = $this->task('assign2');
        foreach ([new Identity('t', 'test-rt-a', 'A', [A::AUTHOR]), new Identity('t', 'test-rt-m', 'M', [A::ADMIN]), new Identity('t', 'test-rt-g', 'G', [A::EDITOR, A::AGENT])] as $who) {
            try {
                $svc->assign($who, $tid);
                $this->fail('Rolle ' . implode(',', $who->roles));
            } catch (WorkflowDenied) {
                $this->addToAssertionCount(1);
            }
        }
        $svc->dismiss($this->ed, $tid, 'ungenau');
        $this->expectException(DraftRejected::class);
        $svc->assign($this->ed2, $tid); // erledigte Aufgabe
    }
}
