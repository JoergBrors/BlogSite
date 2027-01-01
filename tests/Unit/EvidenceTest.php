<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{EngineeringJobs, EngineeringReadiness, EngineeringStore};
use BlogSite\Mcp\McpServer;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Strukturierte, paginierbare Evidence (engineering_evidence) und gültiges JSON in Befunden. Nur synthetische Daten. */
final class EvidenceTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private int $a;
    private McpServer $srv;
    private const OWNER = 'tst-eng-ev';
    private const AUTH = ['oid' => self::OWNER, 'kind' => 'personal', 'scopes' => ['engineering:propose']];

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT lease_until FROM eng_runs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 065.');
        }
        $this->t = new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC'));
        $this->srv = new McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => $this->t), fn() => true, fn() => null, null, null, static function (...$a): void {
        });
        $this->clean();
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'x', NOW())")->execute(['test-engev-' . bin2hex(random_bytes(3)), ]);
        $this->a = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        foreach ($this->pdo->query("SELECT id FROM eng_runs WHERE owner = '" . self::OWNER . "'")->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $this->pdo->exec("DELETE r FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
        }
        $this->pdo->exec("DELETE FROM eng_runs WHERE owner = '" . self::OWNER . "'");
        $this->pdo->exec("DELETE FROM connect_commands WHERE created_by = '" . self::OWNER . "'");
        $this->pdo->exec("DELETE FROM connect_connections WHERE name LIKE 'test-engev-%'");
    }

    private function jobs(): EngineeringJobs
    {
        return new EngineeringJobs($this->pdo, fn() => $this->t);
    }

    /** @return array{0:string,1:string,2:array<string,mixed>} runId, token, draft */
    private function claimed(): array
    {
        $run = (new EngineeringStore($this->pdo, fn() => $this->t))->startRun(self::OWNER, 'Apple Security Releases', [], 'k-' . bin2hex(random_bytes(3)));
        $this->jobs()->dispatch($run['id'], self::OWNER, $this->a, ['catalogId' => 'tst-eng-qg', 'urls' => ['https://example.org/feed.xml'], 'mode' => 'fixture']);
        $c = $this->jobs()->claim($this->a, $run['id'], 'x');
        $cat = ['schemaVersion' => 1, 'id' => 'tst-eng-qg', 'name' => 'T', 'visibility' => 'public', 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'enabled' => false, 'trust' => 'official']]];
        return [$run['id'], $c['token'], $this->jobs()->draft($this->a, $run['id'], $c['token'], 'tst-eng-qg', $cat)];
    }

    /** @return array<string,mixed> */
    private function tool(string $name, array $args): array
    {
        $r = $this->srv->handle((string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]), self::AUTH)[1] ?? [];
        self::assertFalse($r['result']['isError'] ?? false, json_encode($r));
        return $r['result']['structuredContent'] ?? [];
    }


    private function evidence(): array
    {
        $cls = [];
        foreach (['/rookie/', '/rookie.pdf', '/reglement/', '/kalender/', '/saison/', '/tabelle/', '/x/'] as $k => $p) {
            $cls[] = ['url' => 'https://www.example.org' . $p, 'status' => $k === 6 ? 'conflict' : ($k === 1 ? 'incomplete' : 'ok'), 'docType' => 'standings', 'class' => '600', 'season' => 2026, 'validity' => 'season',
                'fields' => ['season' => ['status' => 'selected', 'required' => true, 'selected' => ['value' => 2026, 'source' => 'url', 'rank' => 0], 'candidates' => [['value' => 2026, 'source' => 'url', 'rank' => 0, 'context' => 'explicit', 'status' => 'selected'], ['value' => 2025, 'source' => 'text', 'rank' => 6, 'context' => 'historical', 'status' => 'ignored', 'reason' => 'Jahr im Kontext „historical“ (keine Saison)']]]],
                'conflicts' => [], 'ignored' => [], 'missing' => [], 'notApplicable' => new \stdClass()];
        }
        $cls[2]['big'] = str_repeat('ä', 20000); // zu groß: gültige Zusammenfassung statt abgeschnittenem Text
        return ['classification' => $cls, 'factSamples' => [['type' => 'championship_standing', 'schemaVersion' => 1, 'naturalKey' => '2026|600|1', 'values' => ['rank' => 1, 'rider' => 'Alex Adler', 'points' => 250.5], 'provenance' => ['url' => 'https://www.example.org/t', 'row' => 1], 'source' => 'gmm', 'url' => 'https://www.example.org/t']]];
    }

    public function testStructuredEvidenceIsStoredValidAndPagedThroughTheMcpTool(): void
    {
        [$id, $tok, $d] = $this->claimed();
        $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], 'dryrun', ['evidence' => $this->evidence(), 'evil' => 'x'], [['id' => 'stage:deeplinks', 'verdict' => 'pass']], false, 'idem-ev-0001');
        $p1 = $this->tool('engineering_evidence', ['runId' => $id, 'section' => 'classification', 'limit' => 3]);
        self::assertSame([true, 7, 3, 3], [$p1['available'], $p1['total'], $p1['returned'], $p1['nextOffset']]);
        self::assertSame(['ok' => 5, 'incomplete' => 1, 'conflict' => 1], $p1['summary']);
        self::assertSame('Jahr im Kontext „historical“ (keine Saison)', $p1['items'][0]['fields']['season']['candidates'][1]['reason'], 'Kandidaten, Herkunft, Rang, Kontext und Begründung vollständig');
        self::assertSame('ignored', $p1['items'][0]['fields']['season']['candidates'][1]['status']);
        $p3 = $this->tool('engineering_evidence', ['runId' => $id, 'section' => 'classification', 'limit' => 3, 'offset' => 6]);
        self::assertSame([1, null], [$p3['returned'], $p3['nextOffset']]);
        $big = $this->tool('engineering_evidence', ['runId' => $id, 'url' => '/reglement/']);
        self::assertTrue($big['items'][0]['_truncated'], 'zu großer Eintrag: gültige strukturierte Zusammenfassung');
        self::assertGreaterThan(16000, $big['items'][0]['originalBytes']);
        $c = $this->tool('engineering_evidence', ['runId' => $id, 'status' => 'conflict']);
        self::assertSame([1, '/x/'], [$c['total'], substr($c['items'][0]['url'], -3)]);
        $f = $this->tool('engineering_evidence', ['runId' => $id, 'section' => 'facts']);
        self::assertSame('Alex Adler', $f['items'][0]['values']['rider']);
        self::assertSame(['url' => 'https://www.example.org/t', 'row' => 1], $f['items'][0]['provenance']);
        $rep = $this->tool('quality_report_get', ['runId' => $id, 'detail' => 'full', 'kind' => 'dryrun']);
        self::assertArrayNotHasKey('evidence', $rep['reports'][0]['metrics'], 'große Evidence nicht im Bericht');
        self::assertSame(7, $rep['reports'][0]['evidenceAvailable']['classification']);
        $row = $this->pdo->query("SELECT metrics FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'")->fetchColumn();
        self::assertNotNull(json_decode((string) $row, true), 'gespeicherte Metriken sind gültiges JSON');
    }

    public function testFindingEvidenceIsNeverCutInTheMiddleOfJson(): void
    {
        [$id, $tok, $d] = $this->claimed();
        $long = ['url' => 'https://www.example.org/a', 'items' => array_fill(0, 200, ['k' => 'wert-wert-wert'])];
        $this->jobs()->report($this->a, $id, $tok, $d['version'], $d['configHash'], 'quality', [], [['id' => 'component:documents_classified', 'verdict' => 'fail', 'evidence' => [['url' => 'https://www.example.org/a', 'missing' => ['season']], $long]]], false, 'idem-ev-0002');
        $f = json_decode((string) $this->pdo->query("SELECT findings FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'")->fetchColumn(), true);
        $e = $f[0]['evidence'];
        self::assertSame(['url' => 'https://www.example.org/a', 'missing' => ['season']], json_decode($e[0], true), 'kurzer Beleg unverändert und gültig');
        $short = json_decode($e[1], true);
        self::assertNotNull($short, 'auch der große Beleg ist gültiges JSON');
        self::assertTrue($short['_truncated']);
        self::assertSame(['url', 'items'], $short['keys']);
    }

    public function testWithoutEvidenceTheToolSaysSoInsteadOfGuessing(): void
    {
        [$id] = $this->claimed();
        $r = $this->tool('engineering_evidence', ['runId' => $id]);
        self::assertSame([false, 0], [$r['available'], $r['total']]);
    }
}
