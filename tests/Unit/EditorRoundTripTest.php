<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Markdown;
use PHPUnit\Framework\TestCase;

/**
 * WYSIWYG-Editor (ADR-UX-008): Markdown -> HTML (Server) -> Markdown (Editor-Wandler, Node) -> HTML muss dasselbe HTML ergeben,
 * der Editor darf beim Speichern also nichts verändern, was der Server rendert.
 */
final class EditorRoundTripTest extends TestCase
{
    /** @return array<string,array{string}> */
    public static function samples(): array
    {
        return [
            'Überschriften und Absätze' => ["## Titel\n\nEin Absatz mit **fett**, *kursiv* und `code`.\n\n### Unter\n\nNoch einer.\n"],
            'Listen verschachtelt' => ["- eins\n- zwei\n  - zwei a\n  - zwei b\n- drei\n\n1. a\n2. b\n"],
            'Links und Zeilenumbruch' => ["Ein [Link](https://example.org/a_b) und ein  \nUmbruch.\n"],
            'Zitat und Codeblock' => ["> Zitat\n> zweite Zeile\n\n```js\nconst a = 1;\nif (a < 2) { run(); }\n```\n"],
            'Tabelle' => ["| A | B |\n| --- | --- |\n| 1 | 2 |\n| x | y |\n"],
            'Sonderzeichen' => ["Preis: 5 * 3 = 15 und a_b_c sowie \\*kein Stern\\* und <spitz>.\n"],
            'Trennlinie' => ["Oben\n\n---\n\nUnten\n"],
            'durchgestrichen' => ["Das ist ~~falsch~~ richtig.\n"],
        ];
    }

    /** @dataProvider samples */
    #[\PHPUnit\Framework\Attributes\DataProvider('samples')]
    public function testRoundTrip(string $md): void
    {
        $node = trim((string) @shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node'));
        if ($node === '') {
            $this->markTestSkipped('Node.js nicht verfügbar.');
        }
        $node = strtok($node, "\r\n");
        $html1 = Markdown::toHtml($md);
        $proc = proc_open([$node, __DIR__ . '/../js/roundtrip.mjs'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        fwrite($pipes[0], json_encode([$html1]));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($proc);
        $this->assertSame('', trim($err), $err);
        $md2 = json_decode($out, true)[0] ?? null;
        $this->assertIsString($md2);
        $this->assertSame(self::norm($html1), self::norm(Markdown::toHtml($md2)), "Markdown nach Editor:\n" . $md2);
    }

    public function testEditorRoutesAreAllowedPostRoutes(): void
    {
        foreach (['/workspace/entwuerfe/neu', '/workspace/entwuerfe/0123456789ABCDEFGHJKMNPQRS/bearbeiten', '/workspace/vorschau', '/workspace/artikel/12/bearbeiten', '/workspace/freigabe/12/entwurf', '/admin/verschluesselung'] as $path) {
            $this->assertTrue(\BlogSite\ProtectedRoutes::allowsPost($path), $path);
        }
    }

    /** Weiche Zeilenumbrüche im Fließtext sind im Browser Leerzeichen; Codeblöcke bleiben unverändert. */
    private static function norm(string $html): string
    {
        return implode('', array_map(static fn($part, $i) => $i % 2 === 1 ? $part : preg_replace('/\s+/', ' ', $part), $p = preg_split('#(<pre.*?</pre>)#s', $html, -1, PREG_SPLIT_DELIM_CAPTURE), array_keys($p)));
    }
}
