<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{ArticleRepository, Db, Env, I18n};
use BlogSite\Editorial\{DraftRejected, Frontmatter};
use PHPUnit\Framework\TestCase;

/** Mehrsprachigkeit (ADR-I18N-001): Erkennung, Wörterbücher, Sprachfassungen. */
final class I18nTest extends TestCase
{
    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        I18n::set('de');
    }

    public function testExplicitChoiceBeatsCookieAndBrowser(): void
    {
        $this->assertSame('en', I18n::detect(['HTTP_ACCEPT_LANGUAGE' => 'de'], ['lang' => 'en'], ['bs_lang' => 'de']));
    }

    public function testCookieBeatsBrowser(): void
    {
        $this->assertSame('en', I18n::detect(['HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9'], [], ['bs_lang' => 'en']));
    }

    public function testBrowserLanguageUsesQualityAndIgnoresUnsupported(): void
    {
        $this->assertSame('en', I18n::detect(['HTTP_ACCEPT_LANGUAGE' => 'fr-FR,en-GB;q=0.8,de;q=0.5'], [], []));
        $this->assertSame('de', I18n::detect(['HTTP_ACCEPT_LANGUAGE' => 'de;q=0.4,en;q=0.2'], [], []));
    }

    public function testInvalidValuesFallBackToAdminDefault(): void
    {
        $this->assertSame(I18n::default(), I18n::detect(['HTTP_ACCEPT_LANGUAGE' => 'fr,es;q=0.5,*;q=0.1'], ['lang' => 'xx<script>'], ['bs_lang' => '../etc']));
    }

    public function testDictionariesHaveIdenticalKeys(): void
    {
        $de = array_keys(I18n::dict('de'));
        $en = array_keys(I18n::dict('en'));
        sort($de);
        sort($en);
        $this->assertSame($de, $en, 'de und en müssen dieselben Schlüssel haben');
        foreach (I18n::dict('en') as $k => $v) {
            $this->assertNotSame('', $v, $k);
        }
    }

    public function testPlaceholdersMatchBetweenLanguages(): void
    {
        foreach (I18n::dict('de') as $k => $v) {
            preg_match_all('/\{(\w+)\}/', $v, $a);
            preg_match_all('/\{(\w+)\}/', I18n::dict('en')[$k], $b);
            $this->assertSame($a[1], $b[1], $k);
        }
    }

    public function testTranslateWithVariablesAndUnknownKey(): void
    {
        I18n::set('en');
        $this->assertSame('Published: 2026-01-02', I18n::t('doc.published', ['d' => '2026-01-02']));
        $this->assertSame('no.such.key', I18n::t('no.such.key'));
        I18n::set('de');
        $this->assertSame('Veröffentlicht: 02.01.2026', I18n::t('doc.published', ['d' => '02.01.2026']));
    }

    public function testSwitchUrlKeepsPathAndQuery(): void
    {
        $this->assertSame('/suche?q=azure&lang=en', I18n::switchUrl('en', '/suche?q=azure&lang=de'));
        $this->assertSame('/?lang=de', I18n::switchUrl('de', '/'));
    }

    public function testJsDictionaryContainsOnlyPublicUiTexts(): void
    {
        $js = I18n::forJs();
        $this->assertArrayHasKey('theme.system', $js);
        $this->assertArrayNotHasKey('home.headline', $js);
    }

    public function testFrontmatterLanguageIsValidated(): void
    {
        $meta = ['title' => 'T', 'slug' => 'a-b', 'area' => 'blog', 'summary' => '', 'topics' => [], 'sources' => [], 'ai_generated' => false];
        $this->assertSame('de', Frontmatter::validatePublic($meta)['lang']);
        $this->assertSame('en', Frontmatter::validatePublic($meta + ['lang' => 'EN', 'translation' => 'greeting'])['lang']);
        $this->expectException(DraftRejected::class);
        Frontmatter::validatePublic(['lang' => 'fr'] + $meta);
    }

    public function testFrontmatterParsesLanguage(): void
    {
        $p = Frontmatter::parse("---\ntitle: T\nslug: a-b\nlang: en\ntranslation: greet\n---\nBody\n");
        $this->assertSame('en', $p['meta']['lang']);
        $this->assertSame('greet', $p['meta']['translation']);
    }

    public function testFallbackShowsUntranslatedArticlesOnly(): void
    {
        try {
            $pdo = Db::pdo();
            $pdo->query('SELECT translation_group FROM articles LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 012.');
        }
        $tag = 'test-i18n-' . bin2hex(random_bytes(3));
        $ins = $pdo->prepare("INSERT INTO articles (slug, lang, translation_group, kind, title, summary, category, body_md, body_html, body_text, ai_assisted, published_at, status, is_test_data) VALUES (?,?,?,'blog',?,'','','x','<p>x</p>','x',0,UTC_TIMESTAMP(),'published',1)");
        try {
            $ins->execute([$tag . '-de', 'de', $tag, 'Zwei Fassungen DE']);
            $ins->execute([$tag . '-en', 'en', $tag, 'Two versions EN']);
            $ins->execute([$tag . '-solo', 'de', null, 'Nur Deutsch']);
            $repo = new ArticleRepository($pdo);
            $slugs = static fn(string $l) => array_column($repo->search(['q' => '', 'lang' => $l], 500), 'slug');
            $en = $slugs('en');
            $this->assertContains($tag . '-en', $en);
            $this->assertNotContains($tag . '-de', $en, 'Übersetzung vorhanden: deutsche Fassung nicht doppelt');
            $this->assertContains($tag . '-solo', $en, 'ohne Übersetzung: Rückgriff auf die andere Sprache');
            $de = $slugs('de');
            $this->assertContains($tag . '-de', $de);
            $this->assertNotContains($tag . '-en', $de);
            $a = $repo->find('blog', $tag . '-de', 'en');
            $this->assertSame('de', $a['lang']);
            $this->assertSame([['lang' => 'en', 'kind' => 'blog', 'slug' => $tag . '-en']], $a['alternates']);
            $this->assertSame($tag . '-en', $repo->find('blog', $tag . '-en', 'de')['slug']);
        } finally {
            $pdo->prepare("DELETE FROM articles WHERE slug LIKE ?")->execute([$tag . '%']);
        }
    }
}
