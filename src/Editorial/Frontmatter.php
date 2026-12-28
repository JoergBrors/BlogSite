<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

/** Strikter Parser derselben YAML-Teilmenge wie die Autoren-App. Gibt es etwas Unerwartetes, wird abgelehnt statt geraten. */
final class Frontmatter
{
    /** @return array{meta:array<string,mixed>,body:string} @throws DraftRejected */
    public static function parse(string $text): array
    {
        $src = Manifest::canonical($text);
        if (!str_starts_with($src, "---\n")) {
            throw new DraftRejected('Das Paket enthält kein Frontmatter.');
        }
        $end = strpos($src, "\n---\n", 3);
        if ($end === false) {
            throw new DraftRejected('Frontmatter nicht abgeschlossen.');
        }
        $lines = explode("\n", substr($src, 4, $end - 4));
        $body = substr($src, $end + 5);
        $meta = ['title' => '', 'slug' => '', 'lang' => 'de', 'translation' => '', 'area' => 'blog', 'summary' => '', 'topics' => [], 'sources' => [], 'ai_generated' => false];
        for ($i = 0; $i < count($lines); $i++) {
            if (!preg_match('/^([A-Za-z_][\w-]*):(?:\s+(.*))?$/', $lines[$i], $m)) {
                continue; // Fortsetzungs- und unbekannte Zeilen: für die Veröffentlichung ohne Bedeutung
            }
            $key = $m[1];
            $raw = $m[2] ?? '';
            $block = [];
            while (isset($lines[$i + 1]) && preg_match('/^(\s+|-\s)/', $lines[$i + 1])) {
                $block[] = $lines[++$i];
            }
            if (!array_key_exists($key, $meta)) {
                continue;
            }
            if (is_array($meta[$key])) {
                $meta[$key] = str_starts_with($raw, '[') ? self::flow($raw) : array_map(static function ($b) {
                    if (!preg_match('/^\s*-\s+(.*)$/', $b, $t)) {
                        throw new DraftRejected('Ungültiger Listeneintrag im Frontmatter.');
                    }
                    return self::scalar($t[1]);
                }, $block);
            } elseif ($key === 'ai_generated') {
                $meta[$key] = strtolower(trim($raw)) === 'true';
            } else {
                $meta[$key] = self::scalar($raw);
            }
        }
        return ['meta' => $meta, 'body' => $body];
    }

    private static function scalar(string $v): string
    {
        $v = trim($v);
        if (str_starts_with($v, '"')) {
            $d = json_decode($v, true);
            if (!is_string($d)) {
                throw new DraftRejected('Ungültiger Text in Anführungszeichen im Frontmatter.');
            }
            return $d;
        }
        return $v;
    }

    /** @return list<string> */
    private static function flow(string $raw): array
    {
        $inner = trim(trim($raw), '[]');
        return $inner === '' ? [] : array_map([self::class, 'scalar'], explode(',', $inner));
    }

    /**
     * Validiert Metadaten für die Veröffentlichung.
     * @param array<string,mixed> $m
     * @return array{slug:string,lang:string,translation:string,kind:string,title:string,summary:string,topics:list<string>,sources:list<array{title:string,url:string}>,ai:bool}
     */
    public static function validatePublic(array $m): array
    {
        $title = trim((string) $m['title']);
        if ($title === '' || mb_strlen($title) > 200 || preg_match('/[\x00-\x1F\x7F]/u', $title)) {
            throw new DraftRejected('Titel fehlt oder ist ungültig (1 bis 200 Zeichen).');
        }
        $lang = strtolower(trim((string) ($m['lang'] ?? 'de')));
        if (!in_array($lang, \BlogSite\I18n::ALL, true)) {
            throw new DraftRejected('Sprache ungültig (erlaubt: ' . implode(', ', \BlogSite\I18n::ALL) . ').');
        }
        $translation = trim((string) ($m['translation'] ?? ''));
        if ($translation !== '' && (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $translation) || strlen($translation) > 120)) {
            throw new DraftRejected('Übersetzungsschlüssel ungültig (Kleinbuchstaben, Ziffern, Bindestriche).');
        }
        $slug = (string) $m['slug'];
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || strlen($slug) > 120) {
            throw new DraftRejected('Slug ungültig (Kleinbuchstaben, Ziffern, Bindestriche).');
        }
        $summary = trim((string) $m['summary']);
        if (mb_strlen($summary) > 500) {
            throw new DraftRejected('Zusammenfassung zu lang (max. 500 Zeichen).');
        }
        $topics = [];
        foreach ((array) $m['topics'] as $t) {
            $t = trim((string) $t);
            if ($t === '' || mb_strlen($t) > 80 || preg_match('/[\x00-\x1F\x7F]/u', $t)) {
                throw new DraftRejected('Ungültiges Thema.');
            }
            $topics[$t] = true;
        }
        if (count($topics) > 10) {
            throw new DraftRejected('Höchstens 10 Themen.');
        }
        $sources = [];
        foreach ((array) $m['sources'] as $s) {
            $pos = strrpos((string) $s, ' | ');
            $st = $pos === false ? '' : trim(substr((string) $s, 0, $pos));
            $url = $pos === false ? '' : trim(substr((string) $s, $pos + 3));
            $p = parse_url($url);
            if ($st === '' || mb_strlen($st) > 200 || strlen($url) > 500 || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user'])) {
                throw new DraftRejected('Quellen: je Eintrag „Titel | https://…“ (nur HTTPS).');
            }
            $sources[] = ['title' => $st, 'url' => $url];
        }
        if (count($sources) > 30) {
            throw new DraftRejected('Höchstens 30 Quellen.');
        }
        if (!Areas::valid((string) $m['area'])) {
            throw new DraftRejected('Bereich unbekannt (erlaubt: blog, recherche, outside).');
        }
        return ['slug' => $slug, 'lang' => $lang, 'translation' => $translation, 'kind' => Areas::kind((string) $m['area']), 'title' => $title, 'summary' => $summary, 'topics' => array_map('strval', array_keys($topics)), 'sources' => $sources, 'ai' => (bool) $m['ai_generated']];
    }
}
