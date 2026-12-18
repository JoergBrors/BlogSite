<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Parser\MarkdownParser;

/**
 * Veröffentlichungspaket mit Medien: JSON {"v":1,"markdown":"…","media":[{path,mime,sha256,data(base64),alt,caption,creator,license,source}]}.
 * Bewusst ohne Archivformat (kein ZIP-Parser, keine Pfadtraversal- oder Zip-Bomb-Fläche); alle Grenzen sind hier fest.
 */
final class Bundle
{
    public const MAX_MEDIA = 20;
    public const MAX_TOTAL = 8 * 1024 * 1024;
    private const PATH = '#^media/([0-9a-f]{64})\.(jpg|png|webp)$#';

    public static function isBundle(string $text): bool
    {
        return str_starts_with(ltrim($text, "\xEF\xBB\xBF \t\r\n"), '{');
    }

    /**
     * @return array{markdown:string,media:list<array{path:string,sha256:string,ext:string,mime:string,width:int,height:int,bytes:string,alt:string,caption:string,creator:string,license:string,source:string}>}
     * @throws DraftRejected
     */
    public static function parse(string $text): array
    {
        $d = json_decode($text, true, 8);
        if (!is_array($d) || ($d['v'] ?? null) !== 1 || !is_string($d['markdown'] ?? null) || !is_array($d['media'] ?? null) || !array_is_list($d['media'])) {
            throw new DraftRejected('Paketformat ungültig.');
        }
        if (count($d['media']) > self::MAX_MEDIA) {
            throw new DraftRejected('Höchstens ' . self::MAX_MEDIA . ' Bilder je Artikel.');
        }
        $media = [];
        $total = 0;
        foreach ($d['media'] as $m) {
            if (!is_array($m)) {
                throw new DraftRejected('Paketformat ungültig.');
            }
            $path = (string) ($m['path'] ?? '');
            if (!preg_match(self::PATH, $path, $pm) || isset($media[$path])) {
                throw new DraftRejected('Medienpfad ungültig oder doppelt.');
            }
            $bytes = base64_decode((string) ($m['data'] ?? ''), true);
            if ($bytes === false || $bytes === '') {
                throw new DraftRejected('Mediendaten ungültig.');
            }
            $total += strlen($bytes);
            if ($total > self::MAX_TOTAL) {
                throw new DraftRejected('Medien insgesamt zu groß.');
            }
            if (!hash_equals($pm[1], hash('sha256', $bytes)) || !hash_equals($pm[1], strtolower((string) ($m['sha256'] ?? '')))) {
                throw new DraftRejected('Prüfsumme eines Bildes stimmt nicht.');
            }
            $info = MediaValidator::inspect($bytes);
            if ($info['ext'] !== $pm[2] || ($m['mime'] ?? '') !== $info['mime']) {
                throw new DraftRejected('Bildtyp passt nicht zur Dateiendung.');
            }
            $f = [];
            foreach (['alt' => [1, 200, true], 'caption' => [0, 300, false], 'creator' => [1, 120, true], 'license' => [1, 120, true], 'source' => [0, 300, false]] as $k => [$min, $max, $req]) {
                $v = (string) ($m[$k] ?? '');
                if ($v !== trim($v) || mb_strlen($v) < $min || mb_strlen($v) > $max || preg_match('/[\x00-\x1F\x7F]/u', $v) || !mb_check_encoding($v, 'UTF-8')) {
                    throw new DraftRejected(match ($k) { 'alt' => 'Alternativtext fehlt oder ist ungültig.', 'creator' => 'Urheber fehlt.', 'license' => 'Lizenz fehlt.', default => "Angabe „{$k}“ ungültig." });
                }
                $f[$k] = $v;
            }
            $media[$path] = ['path' => $path, 'sha256' => $pm[1], 'ext' => $info['ext'], 'mime' => $info['mime'], 'width' => $info['width'], 'height' => $info['height'], 'bytes' => $bytes] + $f;
        }
        $used = self::imagePaths($d['markdown']);
        foreach ($used as $u) {
            if (!isset($media[$u])) {
                throw new DraftRejected('Der Text verweist auf ein Bild, das nicht im Paket liegt oder nicht lokal ist (nur media/…).');
            }
        }
        foreach (array_keys($media) as $p) {
            if (!in_array($p, $used, true)) {
                throw new DraftRejected('Das Paket enthält ein Bild, das im Text nicht verwendet wird.');
            }
        }
        ksort($media);
        return ['markdown' => $d['markdown'], 'media' => array_values($media)];
    }

    /** Alle Bildziele des Markdown; externe Bilder werden dadurch automatisch abgewiesen (kein Nachladen von Drittseiten). @return list<string> */
    public static function imagePaths(string $markdown): array
    {
        $env = new Environment([]);
        $env->addExtension(new CommonMarkCoreExtension());
        $env->addExtension(new GithubFlavoredMarkdownExtension());
        $doc = (new MarkdownParser($env))->parse($markdown);
        $out = [];
        foreach ($doc->iterator() as $node) {
            if ($node instanceof Image) {
                // Bilder stehen in einem eigenen Absatz, damit Bildunterschrift, Urheber und Lizenz immer angezeigt werden können.
                $p = $node->parent();
                if (!$p instanceof Paragraph || count($p->children()) !== 1 || !$p->parent() instanceof Document) {
                    throw new DraftRejected('Bilder müssen in einem eigenen Absatz stehen (nicht in Überschriften, Listen oder Fließtext).');
                }
                $out[$node->getUrl()] = true;
            }
        }
        return array_keys($out);
    }
}
