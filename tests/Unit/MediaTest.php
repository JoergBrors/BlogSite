<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Editorial\{Bundle, DraftRejected, Manifest, MediaRenderer, MediaValidator};
use PHPUnit\Framework\TestCase;

final class MediaTest extends TestCase
{
    public static function png(int $w = 8, int $h = 6, int $seed = 1): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 10 * $seed % 255, 120, 200));
        ob_start();
        imagepng($im);
        return (string) ob_get_clean();
    }

    public static function jpeg(): string
    {
        $im = imagecreatetruecolor(16, 16);
        ob_start();
        imagejpeg($im, null, 80);
        $b = (string) ob_get_clean();
        // GD schreibt einen COM-Kommentar; echte Browser-Ausgabe (Canvas) hat keinen. Für den Test entfernen.
        return (string) preg_replace('/\xFF\xFE[\x00-\xFF]{2}[^\xFF]*?(?=\xFF)/s', '', $b, 1);
    }

    public static function item(string $bytes, string $ext = 'png', array $over = []): array
    {
        $sha = hash('sha256', $bytes);
        return $over + ['path' => "media/$sha.$ext", 'mime' => $ext === 'jpg' ? 'image/jpeg' : "image/$ext", 'sha256' => $sha, 'data' => base64_encode($bytes), 'alt' => 'Ein Testbild', 'caption' => 'Unterschrift', 'creator' => 'Erika Muster', 'license' => 'CC BY 4.0', 'source' => 'https://example.com/bild'];
    }

    public static function bundle(string $md, array $items): string
    {
        return json_encode(['v' => 1, 'markdown' => $md, 'media' => $items]);
    }

    public function testValidatorAcceptsCleanImages(): void
    {
        $this->assertSame('png', MediaValidator::inspect(self::png())['ext']);
        $this->assertSame('jpg', MediaValidator::inspect(self::jpeg())['ext']);
        $webp = function_exists('imagewebp') ? (function () {
            $im = imagecreatetruecolor(8, 8);
            ob_start();
            imagewebp($im);
            return (string) ob_get_clean();
        })() : null;
        if ($webp) {
            $this->assertSame('webp', MediaValidator::inspect($webp)['ext']);
        }
    }

    public function testValidatorRejectsMetadataSvgGifAndGarbage(): void
    {
        $jpeg = self::jpeg();
        $withExif = substr($jpeg, 0, 2) . "\xFF\xE1\x00\x10Exif\0\0IIAAAAAAAA" . substr($jpeg, 2);
        $png = self::png();
        $iend = strlen($png) - 12;
        $text = pack('N', 4) . 'tEXt' . 'a' . "\0" . 'bc' . pack('N', crc32('tEXt' . 'a' . "\0" . 'bc')) ;
        $withText = substr($png, 0, $iend) . pack('N', 5) . 'tEXt' . "k\0val" . pack('N', crc32("tEXtk\0val")) . substr($png, $iend);
        $cases = ['EXIF in JPEG' => $withExif, 'tEXt in PNG' => $withText, 'SVG' => '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>', 'GIF' => "GIF89a" . str_repeat("\0", 40), 'Skript' => '<?php echo 1; ?>' . str_repeat('A', 40), 'zu klein' => 'x', 'PNG-Kopf, kaputt' => "\x89PNG\r\n\x1A\n" . str_repeat("\0", 40)];
        foreach ($cases as $name => $bytes) {
            try {
                MediaValidator::inspect($bytes);
                $this->fail("$name muss abgelehnt werden");
            } catch (DraftRejected) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(DraftRejected::class);
        MediaValidator::inspect(str_repeat('A', MediaValidator::MAX_BYTES + 1));
    }

    public function testBundleHappyPathAndRules(): void
    {
        $png = self::png();
        $it = self::item($png);
        $md = "---\ntitle: \"T\"\nslug: t\n---\nText\n\n![Ein Testbild]({$it['path']})\n";
        $b = Bundle::parse(self::bundle($md, [$it]));
        $this->assertCount(1, $b['media']);
        $this->assertSame(8, $b['media'][0]['width']);
        $bad = [
            'falscher Hash' => [$md, [self::item($png, 'png', ['sha256' => str_repeat('a', 64)])]],
            'Typ/Endung' => [str_replace('.png', '.jpg', $md), [self::item($png, 'png', ['path' => 'media/' . hash('sha256', $png) . '.jpg'])]],
            'ohne Alt' => [$md, [self::item($png, 'png', ['alt' => ''])]],
            'ohne Urheber' => [$md, [self::item($png, 'png', ['creator' => ''])]],
            'ohne Lizenz' => [$md, [self::item($png, 'png', ['license' => ''])]],
            'Steuerzeichen' => [$md, [self::item($png, 'png', ['caption' => "a\nb"])]],
            'untrimmed' => [$md, [self::item($png, 'png', ['alt' => ' x'])]],
            'externes Bild' => ["---\ntitle: \"T\"\nslug: t\n---\n![x](https://evil.example/a.png)\n", []],
            'Bild fehlt im Paket' => [$md, []],
            'unbenutztes Bild' => ["---\ntitle: \"T\"\nslug: t\n---\nText\n", [$it]],
            'Pfadtraversal' => ["---\ntitle: \"T\"\nslug: t\n---\n![x](../../etc/passwd)\n", [self::item($png, 'png', ['path' => '../../etc/passwd'])]],
            'doppelt' => [$md, [$it, $it]],
            'Bild in Überschrift' => ["---\ntitle: \"T\"\nslug: t\n---\n## Kopf ![a]({$it['path']})\n", [$it]],
            'Bild im Fließtext' => ["---\ntitle: \"T\"\nslug: t\n---\nText ![a]({$it['path']}) weiter\n", [$it]],
            'Bild in Liste' => ["---\ntitle: \"T\"\nslug: t\n---\n- ![a]({$it['path']})\n", [$it]],
        ];
        foreach ($bad as $name => [$m, $items]) {
            try {
                Bundle::parse(self::bundle($m, $items));
                $this->fail("$name muss abgelehnt werden");
            } catch (DraftRejected) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['{"v":2}', '{"v":1,"markdown":1,"media":[]}', '[]', '{"v":1,"markdown":"x","media":{"a":1}}'] as $junk) {
            try {
                Bundle::parse($junk);
                $this->fail('Format');
            } catch (DraftRejected) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testBundleLimitsCount(): void
    {
        $items = [];
        $md = "---\ntitle: \"T\"\nslug: t\n---\n";
        for ($i = 0; $i <= Bundle::MAX_MEDIA; $i++) {
            $it = self::item(self::png(8 + $i, 6));
            $items[] = $it;
            $md .= "![a]({$it['path']})\n";
        }
        $this->expectException(DraftRejected::class);
        Bundle::parse(self::bundle($md, $items));
    }

    public function testManifestWithMediaBindsMetadataAndMatchesAuthorAppVector(): void
    {
        $this->assertSame(Manifest::hash("Text\n"), Manifest::hashWithMedia("Text\r\n", []));
        $m = ['path' => 'media/' . str_repeat('a', 64) . '.png', 'sha256' => str_repeat('a', 64), 'alt' => 'Größe "x" / ü', 'caption' => '', 'creator' => 'A', 'license' => 'CC0', 'source' => ''];
        $h = Manifest::hashWithMedia("Text\n", [$m]);
        $this->assertNotSame(Manifest::hash("Text\n"), $h);
        foreach (['alt', 'caption', 'creator', 'license', 'source', 'sha256'] as $k) {
            $this->assertNotSame($h, Manifest::hashWithMedia("Text\n", [[$k => $k === 'sha256' ? str_repeat('b', 64) : 'geändert'] + $m]), "$k ist im Manifest gebunden");
        }
        $this->assertNotSame($h, Manifest::hashWithMedia("Text2\n", [$m]));
        // Gemeinsamer Vektor mit author-app/test/core.test.js
        $this->assertSame(self::VECTOR, $h);
    }

    private const VECTOR = '60ea64a5c1f6f16f7d1872f675cd63ae0776b09aa4c60396527d265ecd94f3cb';

    public function testRendererBuildsFigureAndEscapes(): void
    {
        $png = self::png();
        $b = Bundle::parse(self::bundle("---\ntitle: \"T\"\nslug: t\n---\n![Ein \"Testbild\" <b>]({$this->p($png)})\n\n", [self::item($png, 'png', ['alt' => 'Ein "Testbild" <b>', 'caption' => '<i>x</i>', 'source' => 'javascript:alert(1)'])]));
        $html = MediaRenderer::apply(\BlogSite\Markdown::toHtml($b['markdown']), $b['media']);
        $this->assertStringContainsString('<figure class="media"><img src="/media/' . hash('sha256', $png) . '.png"', $html);
        $this->assertStringContainsString('width="8" height="6" loading="lazy"', $html);
        $this->assertStringContainsString('&lt;i&gt;x&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('<a href="javascript', $html);
        $this->assertStringNotContainsString('src="media/', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    private function p(string $png): string
    {
        return 'media/' . hash('sha256', $png) . '.png';
    }
}
