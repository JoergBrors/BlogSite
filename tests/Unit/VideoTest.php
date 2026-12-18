<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Editorial\{VideoLink, VideoRenderer};
use BlogSite\Markdown;
use PHPUnit\Framework\TestCase;

final class VideoTest extends TestCase
{
    /** Gemeinsame Vektoren mit author-app/test/core.test.js */
    public const VALID = [
        'https://www.youtube.com/watch?v=dQw4w9WgXcQ' => ['youtube', 'dQw4w9WgXcQ', 0],
        'https://youtube.com/watch?v=dQw4w9WgXcQ&t=90s' => ['youtube', 'dQw4w9WgXcQ', 90],
        'https://youtu.be/dQw4w9WgXcQ?start=12' => ['youtube', 'dQw4w9WgXcQ', 12],
        'https://www.youtube.com/embed/dQw4w9WgXcQ' => ['youtube', 'dQw4w9WgXcQ', 0],
        'https://www.youtube.com/shorts/dQw4w9WgXcQ' => ['youtube', 'dQw4w9WgXcQ', 0],
        'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ' => ['youtube', 'dQw4w9WgXcQ', 0],
        'https://vimeo.com/76979871' => ['vimeo', '76979871', 0],
        'https://player.vimeo.com/video/76979871' => ['vimeo', '76979871', 0],
    ];
    public const INVALID = [
        'http://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'javascript:alert(1)',
        'https://www.youtube.com.evil.example/watch?v=dQw4w9WgXcQ',
        'https://evil.example/https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'https://user:pw@www.youtube.com/watch?v=dQw4w9WgXcQ',
        'https://www.youtube.com:8443/watch?v=dQw4w9WgXcQ',
        'https://www.youtube.com/watch?v=kurz',
        'https://www.youtube.com/watch?v="><script>',
        'https://www.youtube.com/watch?v[]=dQw4w9WgXcQ',
        'https://youtu.be/dQw4w9WgXcQ/extra',
        'https://vimeo.com/abc',
        'https://vimeo.com/123',
        'https://web.microsoftstream.com/video/11111111-2222-3333-4444-555555555555',
        'https://example.com/video.mp4',
        '',
    ];

    public function testValidUrlsParse(): void
    {
        foreach (self::VALID as $url => [$provider, $id, $start]) {
            $this->assertSame(['provider' => $provider, 'id' => $id, 'start' => $start], VideoLink::parse($url), $url);
        }
    }

    public function testInvalidUrlsAreRejected(): void
    {
        foreach (self::INVALID as $url) {
            $this->assertNull(VideoLink::parse($url), $url);
        }
    }

    public function testSoleLinkBecomesTwoClickEmbedWithoutIframeOrThumbnail(): void
    {
        $html = VideoRenderer::apply(Markdown::toHtml("[Mein \"Video\" <b>](https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=5)\n"));
        $this->assertStringContainsString('<figure class="video-embed" data-provider="youtube" data-id="dQw4w9WgXcQ" data-start="5"', $html);
        $this->assertStringContainsString('class="video-load', $html);
        $this->assertStringContainsString('Beim Laden werden Daten an YouTube übertragen', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('ytimg', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertSame(1, substr_count($html, 'href='), 'nur der Anbieterlink');
    }

    public function testOtherLinksStayLinksAndInlineLinksAreNotEmbedded(): void
    {
        foreach (['[Stream](https://web.microsoftstream.com/video/11111111-2222-3333-4444-555555555555)', '[x](https://example.com/a.mp4)', 'Siehe [Video](https://youtu.be/dQw4w9WgXcQ) im Text', '- [Video](https://youtu.be/dQw4w9WgXcQ)'] as $md) {
            $html = VideoRenderer::apply(Markdown::toHtml($md . "\n"));
            $this->assertStringNotContainsString('video-embed', $html, $md);
            $this->assertStringContainsString('<a href=', $html);
        }
    }

    public function testEmbedAddressNeverComesFromTextAndVimeoRenders(): void
    {
        $html = VideoRenderer::apply(Markdown::toHtml("[V](https://vimeo.com/76979871)\n"));
        $this->assertStringContainsString('data-provider="vimeo" data-id="76979871"', $html);
        $this->assertStringContainsString('https://vimeo.com/76979871', $html);
        $this->assertStringNotContainsString('player.vimeo.com', $html, 'die Player-Adresse entsteht erst im Skript nach dem Klick');
    }
}
