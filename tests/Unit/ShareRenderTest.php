<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Env;
use BlogSite\View;
use PHPUnit\Framework\TestCase;

/** Teilen (ADR-PUBLIC-005): der Artikel trägt Adresse und Titel; die Adresse kommt aus APP_URL, nie aus dem Host-Header. */
final class ShareRenderTest extends TestCase
{
    private function render(string $title): string
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        $_SERVER['HTTP_HOST'] = 'evil.example';
        $a = ['kind' => 'blog', 'category' => 'Technik', 'title' => $title, 'summary' => 'Kurz', 'published_at' => '2026-12-01 10:00:00', 'ai_assisted' => 0, 'checked_at' => null, 'is_test_data' => 0, 'topics' => [], 'sources' => [], 'body_html' => '<p>Text</p>', 'lang' => 'de', 'slug' => 'mein-artikel', 'alternates' => []];
        return View::render('shell', ['title' => $title, 'area' => 'blog', 'section' => 'blog', 'current' => '', 'ctx' => ['thema' => '', 'q' => '', 'bereich' => '', 'in' => ''], 'items' => [], 'article' => $a, 'topics' => [], 'identity' => null]);
    }

    public function testArticleCarriesShareUrlAndTitleAndBar(): void
    {
        $html = $this->render('Titel "mit" <b>Zeichen</b>');
        self::assertMatchesRegularExpression('#data-share-url="(https?://[A-Za-z0-9.:-]+)?/blog/mein-artikel"#', $html);
        self::assertStringNotContainsString('evil.example', $html);
        self::assertStringContainsString('data-share-title="Titel &quot;mit&quot; &lt;b&gt;Zeichen&lt;/b&gt;"', $html);
        self::assertStringContainsString('data-share-bar', $html);
        self::assertStringContainsString('data-share-open', $html);
        self::assertStringContainsString('data-share-act="quote"', $html);
    }
}
