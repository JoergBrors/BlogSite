<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Pricing\CostMatrix;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Kostenmatrix (ADR-AI-007): Validierung, Versionen, Aktivierung, Auslieferung an Agents. */
final class CostMatrixTest extends TestCase
{
    private \PDO $pdo;
    private int $t;
    private string $good;
    private ?string $oldActive = null;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        $this->good = (string) file_get_contents(dirname(__DIR__, 2) . '/agent/pricing/cost-matrix.json');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM cost_matrix_versions LIMIT 1');
        } catch (\Throwable) {
            unset($this->pdo); // nur die reinen Validierungstests laufen ohne Datenbank
        }
        $this->t = 1_800_000_000;
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec('DELETE FROM cost_matrix_versions');
        $this->pdo->exec('DELETE FROM cost_matrix_state');
        $this->pdo->exec('DELETE FROM cost_matrix_seen WHERE connection_id >= 900000');
    }

    private function cm(): CostMatrix
    {
        if (!isset($this->pdo)) {
            self::markTestSkipped('Keine Datenbank mit Migration 060.');
        }
        return new CostMatrix($this->pdo, fn() => new \DateTimeImmutable('@' . $this->t));
    }

    /** @return array<string,mixed> */
    private function doc(): array
    {
        return json_decode($this->good, true);
    }

    public function testShippedMatrixIsValid(): void
    {
        $v = CostMatrix::validate($this->good);
        self::assertSame([], $v['errors']);
        self::assertGreaterThan(100, $v['models']);
    }

    public function testValidationRejectsBrokenInput(): void
    {
        $cases = [];
        $d = $this->doc(); $d['schemaVersion'] = 2; $cases['schemaVersion'] = $d;
        $d = $this->doc(); $d['retrievedAt'] = '2026-13-40'; $cases['retrievedAt'] = $d;
        $d = $this->doc(); $d['sources'][0]['url'] = 'http://example.org/x'; $cases['https'] = $d;
        $d = $this->doc(); $d['providers']['openai']['models'][0]['source'] = 'gibts-nicht'; $cases['source verweist'] = $d;
        $d = $this->doc(); $d['providers']['openai']['models'][0]['confidence'] = 'geraten'; $cases['confidence'] = $d;
        $d = $this->doc(); $d['providers']['openai']['models'][0]['prices']['standard']['input'] = -1; $cases['Zahl 0'] = $d;
        $d = $this->doc(); $d['providers']['openai']['models'][0]['prices']['standard']['output'] = 'viel'; $cases['Text im Preisfeld'] = $d;
        $d = $this->doc(); $d['providers']['openai']['models'][0]['prices']['standard']['input'] = 1e9; $cases['zu groß'] = $d;
        $d = $this->doc(); $d['providers']['openai']['models'][1]['id'] = $d['providers']['openai']['models'][0]['id']; $cases['doppelt'] = $d;
        $d = $this->doc(); $d['providers'] = []; $cases['providers'] = $d;
        $d = $this->doc(); unset($d['providers']['openai']['models'][0]['prices']); $cases['prices oder priceText'] = $d;
        foreach ($cases as $needle => $doc) {
            $v = CostMatrix::validate(json_encode($doc));
            self::assertNotSame([], $v['errors'], $needle);
            self::assertNull($v['doc'], $needle);
            self::assertNotSame('', implode(' ', $v['errors']), $needle);
        }
        foreach (['', 'kein json', '[]', '"x"', str_repeat('a', CostMatrix::MAX_BYTES + 1)] as $raw) {
            self::assertNotSame([], CostMatrix::validate($raw)['errors']);
        }
    }

    public function testPlausibilityProducesWarningsNotErrors(): void
    {
        $d = $this->doc();
        $d['providers']['openai']['models'][0]['prices']['standard'] = ['input' => 5, 'output' => 1];
        $d['providers']['openai']['models'][0]['prices']['batch'] = ['input' => 9, 'output' => 1];
        $v = CostMatrix::validate(json_encode($d));
        self::assertSame([], $v['errors']);
        self::assertGreaterThanOrEqual(2, count($v['warnings']));
    }

    public function testSaveActivateRollbackAndDuplicate(): void
    {
        $cm = $this->cm();
        self::assertNull($cm->current());
        $a = $cm->save($this->good, 'admin');
        self::assertGreaterThan(0, $a['version']);
        self::assertFalse($a['duplicate']);
        self::assertSame(hash('sha256', trim($this->good)), $cm->current()['checksum']);
        self::assertTrue($cm->save($this->good, 'admin')['duplicate'], 'gleiche Datei: keine neue Version');
        $d = $this->doc(); $d['retrievedAt'] = '2027-01-15';
        $b = $cm->save(json_encode($d, JSON_UNESCAPED_UNICODE), 'admin');
        self::assertSame($a['version'] + 1, $b['version']);
        self::assertSame($b['version'], $cm->current()['version']);
        $cm->activate($a['version'], 'admin');
        self::assertSame($a['version'], $cm->current()['version'], 'Rollback');
        $act = array_column($cm->versions(), 'active', 'version');
        self::assertTrue($act[$a['version']]);
        self::assertFalse($act[$b['version']]);
        try {
            $cm->activate(99, 'admin');
            self::fail('unbekannte Version');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        try {
            $cm->save('{"schemaVersion":1}', 'admin');
            self::fail('ungültig');
        } catch (\InvalidArgumentException $e) {
            self::assertSame($a['version'], $cm->current()['version'], 'ungültige Datei ändert nichts');
        }
    }

    public function testAgentGetsMatrixOnlyWhenChangedAndSeenIsRecorded(): void
    {
        $cm = $this->cm();
        self::assertSame(['pricing' => null], $cm->forAgent(900001, ''), 'nichts eingespielt: Agent behält die mitgelieferte');
        $r = $cm->save($this->good, 'admin');
        $full = $cm->forAgent(900001, '')['pricing'];
        self::assertSame($r['checksum'], $full['checksum']);
        self::assertSame(hash('sha256', $full['json']), $full['checksum'], 'Prüfsumme gilt für genau den gelieferten Text');
        self::assertSame(['unchanged' => true, 'checksum' => $r['checksum'], 'version' => $r['version']], $cm->forAgent(900001, $r['checksum'])['pricing']);
        $cm->forAgent(900002, 'kaputt');
        $row = $this->pdo->query('SELECT checksum FROM cost_matrix_seen WHERE connection_id = 900002')->fetchColumn();
        self::assertSame('', $row, 'ungültige Prüfsumme wird nicht gespeichert');
    }
}
