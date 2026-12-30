<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\View;
use PHPUnit\Framework\TestCase;

/** UI-005: genau eine H1 je Seite – doppelte führende H1 entfällt beim Rendern, weitere H1 werden H2. */
final class ProseHtmlTest extends TestCase
{
    public function testLeadingH1EqualToTitleIsDropped(): void
    {
        self::assertSame('<p>Text</p>', View::proseHtml("<h1 id=\"x\">Data &amp; Matrix</h1>\n<p>Text</p>", 'Data & Matrix'));
        self::assertSame('<p>Text</p>', View::proseHtml('<h1>  Ein   Titel </h1><p>Text</p>', 'ein titel'));
    }

    public function testDifferentH1BecomesH2AndNoH1Remains(): void
    {
        $out = View::proseHtml('<h1>Anderer Titel</h1><p>a</p><h1 class="k">Noch einer</h1>', 'Titel');
        self::assertSame('<h2>Anderer Titel</h2><p>a</p><h2 class="k">Noch einer</h2>', $out);
        self::assertStringNotContainsString('<h1', $out);
    }

    public function testOtherHeadingsAndTextStayUntouched(): void
    {
        $html = '<p>vorab</p><h2>Kapitel</h2><p>x</p>';
        self::assertSame($html, View::proseHtml($html, 'Titel'));
        self::assertSame('', View::proseHtml('', 'Titel'));
    }
}
