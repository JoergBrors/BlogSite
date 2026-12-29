<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\EnrichmentProgress;
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Live-Status der Anreicherung (ADR-CATALOG-028): nur Zähler, begrenzt, verfällt. */
final class EnrichmentProgressTest extends TestCase
{
    private const ID = 999999;
    private \PDO $pdo;
    private int $t;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM catalog_enrich_progress LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 059.');
        }
        $this->t = time();
        $this->pdo->exec('DELETE FROM catalog_enrich_progress WHERE catalog_id = ' . self::ID);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec('DELETE FROM catalog_enrich_progress WHERE catalog_id = ' . self::ID);
        }
    }

    private function sut(): EnrichmentProgress
    {
        return new EnrichmentProgress($this->pdo, fn() => new \DateTimeImmutable('@' . $this->t));
    }

    public function testReportReadAndEnd(): void
    {
        $p = $this->sut();
        $p->report(self::ID, 'strato-srv', ['rule' => 'heise-article', 'ruleType' => 'article_url', 'ruleIndex' => 1, 'ruleCount' => 3, 'done' => 4, 'total' => 20, 'ok' => 3, 'failed' => 1, 'requests' => 5, 'cacheHits' => 2]);
        $c = $p->current()[self::ID];
        self::assertSame(['strato-srv', 'heise-article', 4, 20, 3, 1, 3], [$c['runtime'], $c['rule'], $c['done'], $c['total'], $c['ok'], $c['failed'], $c['ruleCount']]);
        $p->report(self::ID, 'strato-srv', ['rule' => 'heise-article', 'done' => 5, 'total' => 20]); // zweite Meldung aktualisiert dieselbe Zeile
        self::assertSame(5, $p->current()[self::ID]['done']);
        $p->report(self::ID, 'strato-srv', ['state' => 'end']);
        self::assertArrayNotHasKey(self::ID, $p->current());
    }

    public function testExpiresAfterTtl(): void
    {
        $p = $this->sut();
        $p->report(self::ID, 'r', ['rule' => 'a', 'done' => 1, 'total' => 2]);
        $this->t += EnrichmentProgress::TTL + 1;
        self::assertArrayNotHasKey(self::ID, $p->current(), 'abgestürzter Agent: Meldung verfällt');
    }

    public function testSanitizesAndBounds(): void
    {
        $p = $this->sut();
        $p->report(self::ID, str_repeat('x', 200), ['rule' => '<b>evil</b>/../rule', 'ruleType' => 'Art;DROP', 'done' => -5, 'total' => 99999999999, 'ok' => 'abc']);
        $c = $p->current()[self::ID];
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_.-]+$/', $c['rule']);
        self::assertMatchesRegularExpression('/^[a-z0-9_]*$/', $c['type']);
        self::assertSame(0, $c['done']);
        self::assertSame(1_000_000, $c['total']);
        self::assertSame(0, $c['ok']);
        self::assertSame(80, strlen($c['runtime']));
    }

    public function testRuleRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->sut()->report(self::ID, 'r', ['done' => 1]);
    }
}
