<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\{ArticleRepository, Db, Env, View};
use BlogSite\Editorial\{Areas, DraftRejected, Frontmatter};
use PDO;
use PHPUnit\Framework\TestCase;

/** Outside (ADR-PUBLIC-001): Zuordnung, Validierung und Trennung von der technischen Suche. */
final class OutsideTest extends TestCase
{
    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query("SELECT 1 FROM articles WHERE kind = 'outside' LIMIT 1");
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 047.');
        }
    }

    protected function tearDown(): void
    {
        $this->pdo?->exec("DELETE FROM articles WHERE slug LIKE 'tst-out-%'");
    }

    public function testAreaMappingIsCentralAndStrict(): void
    {
        self::assertSame('outside', Areas::kind('outside'));
        self::assertSame('research', Areas::kind('recherche'));
        self::assertSame('outside', Areas::area('outside'));
        self::assertSame('recherche', Areas::area('research'));
        self::assertSame('blog', Areas::normalize('unbekannt'));
        $this->expectException(\InvalidArgumentException::class);
        Areas::kind('sonstiges');
    }

    public function testFrontmatterAcceptsOutsideAndRejectsUnknownArea(): void
    {
        $meta = static fn(string $a) => Frontmatter::validatePublic(['title' => 'Kartoffelsalat', 'slug' => 'tst-out-x', 'lang' => 'de', 'translation' => '', 'area' => $a, 'summary' => '', 'topics' => [], 'sources' => [], 'ai_generated' => false]);
        self::assertSame('outside', $meta('outside')['kind']);
        self::assertSame('research', $meta('recherche')['kind']);
        $this->expectException(DraftRejected::class);
        $meta('sonstiges');
    }

    public function testMainSearchTopicsAndListsNeverContainOutsideUnlessAskedFor(): void
    {
        $ins = $this->pdo->prepare("INSERT INTO articles (slug, lang, kind, title, summary, category, body_md, body_html, body_text, ai_assisted, checked_at, published_at, status, is_test_data, owner_oid) VALUES (?,?,?,?,?,?,?,?,?,0,NULL,UTC_TIMESTAMP(),'published',1,'test')");
        $ins->execute(['tst-out-blog', 'de', 'blog', 'Kartoffelsalat Technik', 'x', '', 'm', '<p>x</p>', 'kartoffelsalat']);
        $ins->execute(['tst-out-priv', 'de', 'outside', 'Kartoffelsalat privat', 'x', '', 'm', '<p>x</p>', 'kartoffelsalat']);
        $repo = new ArticleRepository($this->pdo);
        $slugs = static fn(array $rows) => array_column($rows, 'slug');
        $all = $slugs($repo->search(['q' => 'Kartoffelsalat'], 200));
        self::assertContains('tst-out-blog', $all);
        self::assertNotContains('tst-out-priv', $all, 'Hauptsuche enthält kein Outside');
        self::assertSame(['tst-out-priv'], array_values(array_intersect($slugs($repo->search(['q' => 'Kartoffelsalat', 'kind' => 'outside'], 200)), ['tst-out-blog', 'tst-out-priv'])), 'Outside-Kontext enthält nur Outside');
        self::assertContains('tst-out-priv', $slugs($repo->search(['q' => 'Kartoffelsalat', 'all' => true], 200)), 'öffentliche Auslieferung (Discovery) enthält alles');
        self::assertSame('outside', View::section('outside'));
        self::assertSame('recherche', View::section('research'));
    }
}
