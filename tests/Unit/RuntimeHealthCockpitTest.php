<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env, View};
use BlogSite\Connect\{AgentPush, Cockpit};
use BlogSite\Mcp\Diagnostics;
use PHPUnit\Framework\TestCase;

/** Cockpit, MCP-Diagnose und Export zeigen dieselbe Bewertung (ADR-CONNECT-021). Synthetische Testverbindungen „0test-rth-*“, Aufräumen im tearDown. */
final class RuntimeHealthCockpitTest extends TestCase
{
    private ?\PDO $pdo = null;
    private \Closure $now;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT runtime_caps FROM connect_runtime LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 070.');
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
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE '0test-rth-%'");
    }

    private function runtime(string $name, string $reportedAgo, string $caps, string $state = 'running', int $failed = 0, ?int $skew = null): int
    {
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['0test-rth-' . $name]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO connect_runtime (connection_id, reported_at, agent_version, commands_supported, scheduler_state, outbox_pending, outbox_failed, clock_skew_s) VALUES (?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL $reportedAgo SECOND), '0.2.7', ?, ?, 0, ?, ?)")
            ->execute([$id, $caps, $state, $failed, $skew]);
        return $id;
    }

    /** @return array<string,mixed> */
    private function mine(string $name): array
    {
        foreach ((new Cockpit($this->pdo, $this->now))->data('24h')['runtimes'] as $r) {
            if ($r['name'] === '0test-rth-' . $name) {
                return $r;
            }
        }
        self::fail('Runtime nicht im Cockpit');
    }

    public function testCockpitAndDiagnosisShareOneAssessmentWithConcreteReasons(): void
    {
        $this->runtime('ok', '5', 'run_now,engineering.run,catalog.probe');
        $this->runtime('stale', '400', 'run_now,engineering.run');
        $this->runtime('nocap', '5', 'run_now');
        $this->runtime('outbox', '5', 'run_now,engineering.run', 'running', 2);
        $this->runtime('skew', '5', 'run_now,engineering.run', 'running', 0, 1000);
        self::assertTrue($this->mine('ok')['assessment']['ready']);
        self::assertContains('HEARTBEAT_STALE', $this->mine('stale')['assessment']['reasonCodes']);
        self::assertContains('MISSING_CAPABILITY', $this->mine('nocap')['assessment']['reasonCodes']);
        self::assertContains('OUTBOX_FAILED', $this->mine('outbox')['assessment']['reasonCodes']);
        self::assertContains('CLOCK_SKEW', $this->mine('skew')['assessment']['reasonCodes']);
        self::assertFalse($this->mine('skew')['assessment']['ready']);
        // Die MCP-Diagnose enthält Zähler und Gründe derselben Bewertung (Gesamtsicht über alle aktiven Runtimes, auch echte).
        $c = array_values(array_filter((new Diagnostics($this->pdo, $this->now, 'https://blog.example'))->engineering(), static fn($x) => $x['id'] === 'eng.runtime'))[0];
        self::assertStringContainsString('gekoppelt', $c['detail']);
        self::assertStringContainsString('ausführungsbereit', $c['detail']);
        self::assertSame('READY', $c['state'], 'Mindestens eine Runtime ist bereit.');
    }

    public function testCockpitPageShowsReadinessSectionWithoutSecretsAndAsTextNotMarkup(): void
    {
        $this->runtime('page', '5', 'run_now');
        $d = (new Cockpit($this->pdo, $this->now))->data('24h');
        $d['enrichment'] = null;
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            $html = View::render('cockpit', ['identity' => null, 'csrf' => 'x', 'd' => $d, 'message' => null, 'ok' => true, 'canReset' => false]);
        } finally {
            restore_error_handler();
        }
        self::assertStringContainsString('Bereitschaft und Gesundheit', $html);
        self::assertStringContainsString('0test-rth-page', $html);
        self::assertStringContainsString('MISSING_CAPABILITY', $html);
        self::assertStringContainsString('/admin/cockpit/diagnose.json', $html);
        self::assertStringNotContainsString('style="', substr($html, (int) strpos($html, 'Bereitschaft und Gesundheit')), 'keine Inline-Styles');
        self::assertStringNotContainsString('BEGIN', $html);
    }

    public function testExportFieldsContainOnlyAssessmentNoCredentials(): void
    {
        $this->runtime('export', '5', 'run_now,engineering.run');
        $a = $this->mine('export')['assessment'];
        $json = json_encode($a, JSON_THROW_ON_ERROR);
        foreach (['secret', 'password', 'private', 'token', 'APP_SECRET'] as $bad) {
            self::assertStringNotContainsStringIgnoringCase($bad, $json);
        }
        self::assertSame(['connectivity', 'health', 'readiness', 'compatibility', 'capabilities', 'authorization', 'assignment', 'capacity'], array_keys($a['dimensions']));
    }
}
