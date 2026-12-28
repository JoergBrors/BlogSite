<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Agents\{FileMailer, MailTemplate, Mime};
use PHPUnit\Framework\TestCase;

final class MailTemplateTest extends TestCase
{
    public function testButtonDetailsAndEscaping(): void
    {
        $m = MailTemplate::render('Neue <b>Aufgabe</b>', "Zeile 1\nZeile 2", [['Anzahl', '3'], ['Von', '<script>x</script>']], ['Öffnen', 'https://blog.example.org/workspace/agenten'], 'Fuß');
        $this->assertStringContainsString('href="https://blog.example.org/workspace/agenten"', $m['html']);
        $this->assertStringContainsString('Öffnen</a>', $m['html']);
        $this->assertStringNotContainsString('<script>', $m['html']);
        $this->assertStringNotContainsString('<b>Aufgabe', $m['html']);
        $this->assertStringNotContainsString('<img', $m['html'], 'keine Bilder, keine Tracking-Pixel');
        $this->assertStringContainsString('Anzahl: 3', $m['text']);
        $this->assertStringContainsString('Öffnen: https://blog.example.org/workspace/agenten', $m['text']);
    }

    public function testNonHttpsButtonIsDropped(): void
    {
        $m = MailTemplate::render('T', 'I', [], ['Klick', 'javascript:alert(1)']);
        $this->assertStringNotContainsString('javascript', $m['html'] . $m['text']);
    }

    public function testMimeAlternativeAndFileMailer(): void
    {
        [$ct, $body] = Mime::alternative('Text', '<p>Html</p>');
        $this->assertStringStartsWith('multipart/alternative; boundary="', $ct);
        $this->assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $body);
        $this->assertStringContainsString('Content-Type: text/html; charset=UTF-8', $body);
        $f = tempnam(sys_get_temp_dir(), 'ml');
        $this->assertTrue((new FileMailer($f))->sendHtml(['a@example.org'], 'b@example.org', 'S', 'T', '<p>H</p>'));
        $j = json_decode((string) file_get_contents($f), true);
        $this->assertSame('<p>H</p>', $j['html']);
        unlink($f);
    }
}
