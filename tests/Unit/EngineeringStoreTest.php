<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\EngineeringStore;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** ADR-CATALOG-030, AP2: Läufe, Budgets, Idempotenz, Entwürfe, Berichte, hash-gebundene Freigabe. Nur synthetische Daten (Eigentümer tst-eng). */
final class EngineeringStoreTest extends TestCase
{
    private \PDO $pdo;
    private EngineeringStore $s;
    private const OWNER = 'tst-eng';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM eng_runs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 064.');
        }
        $this->s = new EngineeringStore($this->pdo, fn() => new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC')));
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
        $ids = $this->pdo->query("SELECT id FROM eng_runs WHERE owner = 'tst-eng'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $this->pdo->exec("DELETE a FROM eng_approvals a JOIN eng_drafts d ON d.id = a.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE r FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_steps WHERE run_id = '$id'");
        }
        $this->pdo->exec("DELETE FROM eng_runs WHERE owner = 'tst-eng'");
    }

    /** @return array<string,mixed> */
    private function cat(string $title = 'T'): array
    {
        return ['schemaVersion' => 1, 'id' => 'tst-eng-cat', 'name' => $title, 'visibility' => 'public', 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'enabled' => false, 'trust' => 'official']]];
    }

    public function testRunIsIdempotentAndBudgetIsCappedServerSide(): void
    {
        $a = $this->s->startRun(self::OWNER, 'Apple Security Releases', ['maxRequests' => 999999], 'k1');
        $b = $this->s->startRun(self::OWNER, 'Apple Security Releases', [], 'k1');
        self::assertSame($a['id'], $b['id']);
        self::assertTrue($b['reused']);
        self::assertSame(EngineeringStore::LIMITS['maxRequests'], $a['budget']['maxRequests']);
        $this->expectException(\InvalidArgumentException::class);
        $this->s->run($a['id'], 'anderer-besitzer');
    }

    public function testBudgetExhaustionEndsWithFindingAndRecommendation(): void
    {
        $r = $this->s->startRun(self::OWNER, 'Ziel', ['maxRequests' => 5], 'k2');
        $r = $this->s->consume($r['id'], self::OWNER, 6, 1);
        self::assertSame('exhausted', $r['state']);
        self::assertStringContainsString('budget_exhausted', (string) $r['finding']);
        $this->expectException(\InvalidArgumentException::class);
        $this->s->setState($r['id'], self::OWNER, 'running');
    }

    public function testStatesPauseResumeCancelAndIllegalTransition(): void
    {
        $r = $this->s->startRun(self::OWNER, 'Ziel', [], 'k3');
        $this->s->setState($r['id'], self::OWNER, 'running');
        self::assertSame('paused', $this->s->setState($r['id'], self::OWNER, 'paused')['state']);
        self::assertSame('running', $this->s->setState($r['id'], self::OWNER, 'running')['state']);
        self::assertSame('cancelled', $this->s->setState($r['id'], self::OWNER, 'cancelled')['state']);
        $this->expectException(\InvalidArgumentException::class);
        $this->s->setState($r['id'], self::OWNER, 'running');
    }

    public function testCompletedStepIsNotRepeatedButChangedInputIs(): void
    {
        $r = $this->s->startRun(self::OWNER, 'Ziel', [], 'k4');
        $this->s->addStep($r['id'], 'probe', 0, 'ok', ['url' => 'https://example.org/a']);
        self::assertTrue($this->s->stepDone($r['id'], 'probe', ['url' => 'https://example.org/a']));
        self::assertFalse($this->s->stepDone($r['id'], 'probe', ['url' => 'https://example.org/b']));
    }

    public function testDraftValidationVersioningAndUnsupportedConfigRejected(): void
    {
        $r = $this->s->startRun(self::OWNER, 'Ziel', [], 'k5');
        $d1 = $this->s->saveDraft($r['id'], self::OWNER, 'catalog', 'tst-eng-cat', $this->cat());
        $same = $this->s->saveDraft($r['id'], self::OWNER, 'catalog', 'tst-eng-cat', $this->cat());
        self::assertSame($d1['config_hash'], $same['config_hash']);
        self::assertSame(1, (int) $same['version']);
        $d2 = $this->s->saveDraft($r['id'], self::OWNER, 'catalog', 'tst-eng-cat', $this->cat('Anders'));
        self::assertSame(2, (int) $d2['version']);
        self::assertSame($d1['config_hash'], $d2['parent_hash']);
        $bad = $this->cat();
        $bad['sources'][0]['type'] = 'html'; // nicht laufzeitfähig
        try {
            $this->s->saveDraft($r['id'], self::OWNER, 'catalog', 'tst-eng-cat', $bad);
            self::fail('nicht unterstützte Konfiguration muss abgelehnt werden');
        } catch (\InvalidArgumentException) {
            self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM eng_drafts WHERE run_id = '{$r['id']}'")->fetchColumn());
        }
    }

    public function testSubmitNeedsReportAndCriticalFindingBlocksDespiteGoodAverage(): void
    {
        $r = $this->s->startRun(self::OWNER, 'Ziel', [], 'k6');
        $d = $this->s->saveDraft($r['id'], self::OWNER, 'catalog', 'tst-eng-cat', $this->cat());
        try {
            $this->s->submit((int) $d['id']);
            self::fail('ohne Bericht darf nicht eingereicht werden');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('missing_report', $e->getMessage());
        }
        $good = array_fill(0, 9, ['id' => 'q', 'verdict' => 'pass']);
        $rep = $this->s->saveReport((int) $d['id'], 'source', ['score' => 0.95], [...$good, ['id' => 'ssrf', 'verdict' => 'pass', 'critical' => true]]);
        self::assertSame('fail', $rep['verdict']);
        $this->expectException(\InvalidArgumentException::class);
        $this->s->submit((int) $d['id']);
    }

    public function testUnknownStaysUnknownAndApprovalIsBoundToHash(): void
    {
        $r = $this->s->startRun(self::OWNER, 'Ziel', [], 'k7');
        $d = $this->s->saveDraft($r['id'], self::OWNER, 'catalog', 'tst-eng-cat', $this->cat());
        self::assertSame('unknown', $this->s->saveReport((int) $d['id'], 'source', [], [['id' => 'a', 'verdict' => 'pass'], ['id' => 'b', 'verdict' => 'unknown']])['verdict']);
        $sub = $this->s->submit((int) $d['id']);
        try {
            $this->s->decide((int) $d['id'], 'approved', 'admin', str_repeat('0', 64));
            self::fail('falscher Hash');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('hash_mismatch', $e->getMessage());
        }
        self::assertSame('approved', $this->s->decide((int) $d['id'], 'approved', 'admin', $sub['configHash'])['status']);
        $this->expectException(\InvalidArgumentException::class); // zweite Entscheidung: nicht mehr eingereicht
        $this->s->decide((int) $d['id'], 'rejected', 'admin', $sub['configHash']);
    }

    public function testCanonicalHashIgnoresKeyOrder(): void
    {
        self::assertSame(EngineeringStore::hash(['a' => 1, 'b' => ['x' => 1, 'y' => 2]]), EngineeringStore::hash(['b' => ['y' => 2, 'x' => 1], 'a' => 1]));
    }
}
