<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use PDO;

/**
 * Gemeinsames Artikelformular für alle Redaktionswege (Klartext-Entwurf, KI-Text, veröffentlichter Artikel): Angaben + Text,
 * umgewandelt von und nach Frontmatter-Markdown. Geprüft wird später ohnehin streng über Frontmatter::validatePublic / Publishing::packageHash.
 */
final class ArticleForm
{
    /** @return array{title:string,slug:string,lang:string,summary:string,topics:list<string>,sources:list<string>,area:string,ai:bool,body:string} */
    public static function empty(): array
    {
        return ['title' => '', 'slug' => '', 'lang' => 'de', 'summary' => '', 'topics' => [], 'sources' => [], 'area' => 'blog', 'ai' => false, 'body' => ''];
    }

    /** Zerlegt gespeicherten Text (Frontmatter + Markdown). Ohne gültiges Frontmatter: leere Angaben, Text unverändert. */
    public static function fromMarkdown(string $text): array
    {
        $f = self::empty();
        try {
            $p = Frontmatter::parse($text);
        } catch (DraftRejected) {
            $f['body'] = ltrim(Manifest::canonical($text), "\n");
            return $f;
        }
        $m = $p['meta'];
        return ['title' => (string) $m['title'], 'slug' => (string) $m['slug'], 'lang' => (string) $m['lang'], 'summary' => (string) $m['summary'],
            'topics' => array_map('strval', (array) $m['topics']), 'sources' => array_map('strval', (array) $m['sources']), 'area' => (string) $m['area'] === 'recherche' ? 'recherche' : 'blog',
            'ai' => (bool) $m['ai_generated'], 'body' => ltrim($p['body'], "\n")];
    }

    /** @param array<string,mixed> $in POST-Daten (title, slug, lang, summary, topics[], new_topic, sources, area, ai, body) */
    public static function fromPost(array $in): array
    {
        $topics = array_values(array_unique(array_filter(array_map('trim', array_merge((array) ($in['topics'] ?? []), [(string) ($in['new_topic'] ?? '')])), static fn($t) => $t !== '')));
        $sources = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($in['sources'] ?? '')) ?: []), static fn($l) => $l !== ''));
        $title = trim((string) ($in['title'] ?? ''));
        $slug = trim((string) ($in['slug'] ?? ''));
        return ['title' => $title, 'slug' => $slug !== '' ? $slug : PlainReview::slugify($title), 'lang' => strtolower(trim((string) ($in['lang'] ?? 'de'))), 'summary' => trim((string) ($in['summary'] ?? '')),
            'topics' => $topics, 'sources' => $sources, 'area' => ($in['area'] ?? 'blog') === 'recherche' ? 'recherche' : 'blog', 'ai' => ($in['ai'] ?? '') === '1', 'body' => str_replace(["\r\n", "\r"], "\n", (string) ($in['body'] ?? ''))];
    }

    /** Frontmatter + Text. @param array<string,mixed> $m */
    public static function compose(array $m): string
    {
        $q = static fn(string $s): string => (string) json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $lines = ['---', 'title: ' . $q((string) $m['title']), 'slug: ' . $m['slug'], 'lang: ' . $m['lang'], 'area: ' . ($m['area'] === 'recherche' ? 'recherche' : 'blog'), 'summary: ' . $q((string) $m['summary']), 'topics:'];
        foreach ((array) $m['topics'] as $t) {
            $lines[] = '  - ' . $q((string) $t);
        }
        $lines[] = 'sources:';
        foreach ((array) $m['sources'] as $s) {
            $lines[] = '  - ' . $q((string) $s);
        }
        $lines[] = 'ai_generated: ' . (!empty($m['ai']) ? 'true' : 'false');
        $lines[] = '---';
        $body = (string) $m['body'];
        return implode("\n", $lines) . "\n" . $body . (str_ends_with($body, "\n") ? '' : "\n");
    }

    /** Angaben und Text eines veröffentlichten Artikels als Formular (für „Bearbeiten“). @return array<string,mixed>|null */
    public static function fromArticle(PDO $pdo, int $articleId): ?array
    {
        $s = $pdo->prepare("SELECT id, slug, lang, kind, title, summary, body_md, ai_assisted FROM articles WHERE id = ? AND status = 'published'");
        $s->execute([$articleId]);
        $a = $s->fetch();
        if (!$a) {
            return null;
        }
        $t = $pdo->prepare('SELECT t.name FROM article_topics x JOIN topics t ON t.id = x.topic_id WHERE x.article_id = ? ORDER BY t.name');
        $t->execute([$articleId]);
        $src = $pdo->prepare('SELECT title, url FROM article_sources WHERE article_id = ? ORDER BY position');
        $src->execute([$articleId]);
        return ['title' => (string) $a['title'], 'slug' => (string) $a['slug'], 'lang' => (string) $a['lang'], 'summary' => (string) $a['summary'], 'topics' => array_map('strval', $t->fetchAll(PDO::FETCH_COLUMN)),
            'sources' => array_map(static fn($r) => $r['title'] . ' | ' . $r['url'], $src->fetchAll()), 'area' => (string) $a['kind'] === 'research' ? 'recherche' : 'blog', 'ai' => (int) $a['ai_assisted'] === 1, 'body' => ltrim((string) $a['body_md'], "\n")];
    }
}
