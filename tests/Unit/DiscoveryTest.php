<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\{Db, Discovery, Env};
use PDO;
use PHPUnit\Framework\TestCase;

/** ADR-PUBLIC-002: Sitemap, Feeds, robots und Metadaten – nur veröffentlichte Nicht-Testdaten, sicher serialisiert. */
final class DiscoveryTest extends TestCase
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
        $ins = $this->pdo->prepare("INSERT INTO articles (slug, lang, kind, title, summary, category, body_md, body_html, body_text, ai_assisted, checked_at, published_at, status, is_test_data, owner_oid) VALUES (?,?,?,?,?,'',?,?,?,0,NULL,UTC_TIMESTAMP(),?,?,'test')");
        $ins->execute(['tst-dis-pub', 'de', 'blog', 'Titel </script><b>x</b> & "q"', 'Kurz', 'm', '<p>Inhalt</p>', 'inhalt', 'published', 0]);
        $ins->execute(['tst-dis-out', 'de', 'outside', 'Persönlich', 'Kartoffelsalat', 'm', '<p>x</p>', 'x', 'published', 0]);
        $ins->execute(['tst-dis-test', 'de', 'blog', 'Testdaten', '', 'm', '<p>x</p>', 'x', 'published', 1]);
        $ins->execute(['tst-dis-draft', 'de', 'blog', 'Entwurf', '', 'm', '<p>x</p>', 'x', 'draft', 0]);
        $ins->execute(['tst-dis-arch', 'de', 'blog', 'Archiviert', '', 'm', '<p>x</p>', 'x', 'archived', 0]);
    }

    protected function tearDown(): void
    {
        $this->pdo?->exec("DELETE FROM articles WHERE slug LIKE 'tst-dis-%'");
    }

    public function testSitemapAndFeedsContainOnlyPublishedNonTestContentIncludingOutside(): void
    {
        $d = new Discovery($this->pdo);
        $sm = $d->sitemap();
        self::assertNotFalse(simplexml_load_string($sm), 'Sitemap ist wohlgeformt');
        self::assertStringContainsString('/blog/tst-dis-pub', $sm);
        self::assertStringContainsString('/outside/tst-dis-out', $sm);
        foreach (['tst-dis-test', 'tst-dis-draft', 'tst-dis-arch'] as $hidden) {
            self::assertStringNotContainsString($hidden, $sm);
        }
        $all = $d->feed('', 'atom', '/feed.atom', 'T');
        self::assertNotFalse(simplexml_load_string($all), 'Atom wohlgeformt trotz </script>, & und Anführungszeichen im Titel');
        self::assertStringContainsString('tst-dis-out', $all, 'Gesamtfeed enthält Outside');
        $blog = $d->feed('blog', 'atom', '/blog/feed.atom', 'T');
        self::assertStringNotContainsString('tst-dis-out', $blog, 'technischer Feed ohne Outside');
        self::assertStringNotContainsString('tst-dis-test', $all);
        self::assertNotFalse(simplexml_load_string($d->feed('outside', 'rss', '/outside/feed.xml', 'T')));
    }

    public function testRobotsPointsToSitemapAndBlocksProtectedAreas(): void
    {
        $r = (new Discovery($this->pdo))->robots();
        self::assertStringContainsString('Disallow: /admin', $r);
        self::assertStringContainsString('Disallow: /mcp', $r);
        self::assertStringNotContainsString('Disallow: /outside', $r);
    }

    public function testArticleMetaHasCanonicalJsonLdThatCannotBreakOutOfTheScriptBlock(): void
    {
        $a = ['kind' => 'blog', 'slug' => 'tst-dis-pub', 'lang' => 'de', 'title' => 'Titel </script><script>alert(1)</script>', 'summary' => 'Kurz', 'body_text' => '', 'published_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-02 10:00:00', 'topics' => ['PHP']];
        $m = Discovery::meta('/blog/tst-dis-pub', $a, 'blog', [], false, 'T');
        if (Discovery::base() === '') {
            self::assertSame('', $m['canonical'], 'ohne gültige APP_URL keine absolute Canonical-Adresse');
            return;
        }
        self::assertStringEndsWith('/blog/tst-dis-pub', $m['canonical']);
        self::assertCount(2, $m['ld']);
        foreach ($m['ld'] as $json) {
            self::assertStringNotContainsString('</script>', $json);
            self::assertIsArray(json_decode($json, true), 'JSON-LD ist parsebar');
        }
        self::assertSame('BlogPosting', json_decode($m['ld'][0], true)['@type']);
        self::assertTrue(Discovery::meta('/suche', null, '', [], true, 'S')['noindex']);
    }

    public function testSeoImageAuthorLocaleAndSettingsValidation(): void
    {
        $sha = str_repeat('a', 64);
        self::assertStringEndsWith("/media/$sha.png", Discovery::articleImage("<p>x</p><img alt=\"b\" src=\"/media/$sha.png\">"));
        self::assertStringEndsWith('/assets/img/og-default.png', Discovery::articleImage('<p>kein Bild</p><img src="https://fremd.example/x.png">'));
        self::assertFileExists(dirname(__DIR__, 2) . '/public/assets/img/og-default.png');
        $au = Discovery::author();
        self::assertSame('Person', $au['@type']);
        self::assertArrayNotHasKey('email', $au);
        $a = ['kind' => 'blog', 'slug' => 'tst-dis-pub', 'lang' => 'en', 'title' => 'T', 'summary' => 'S', 'body_text' => '', 'body_html' => '', 'published_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-02 10:00:00', 'topics' => []];
        $m = Discovery::meta('/blog/tst-dis-pub', $a, 'blog', [], false, 'T');
        self::assertSame('en_US', $m['og']['og:locale'], 'Sprache des Artikels, nicht der Oberfläche');
        self::assertSame('summary_large_image', $m['twitter_card']);
        self::assertArrayHasKey('og:image', $m['og']);
        $v = static fn(string $x) => \BlogSite\Admin\Settings::validate(['AUTHOR_SAMEAS' => $x], [])['errors'];
        self::assertSame([], $v('https://github.com/JoergBrors, https://www.linkedin.com/in/x'));
        foreach (['http://github.com/x', 'https://a.example/x, https://a.example/x', 'javascript:alert(1)', 'https://x.example/"><script>', 'https://1.example,https://2.example,https://3.example,https://4.example,https://5.example,https://6.example'] as $bad) {
            self::assertNotSame([], $v($bad), $bad);
        }
    }
}
