<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\{ArticleRepository, Db, Env, PublicApi, PublicMcp};
use BlogSite\Content\ArticleContentService;
use BlogSite\Mcp\{Jobs, McpServer};
use PDO;
use PHPUnit\Framework\TestCase;

/** ADR-PUBLIC-013: verlustfreier, seitenweiser Artikelabruf – gemeinsame Implementierung für Public MCP, REST und geschützten MCP. */
final class ArticleContentServiceTest extends TestCase
{
    private ?PDO $pdo = null;
    private ArticleContentService $svc;
    private string $md;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query("SELECT 1 FROM articles WHERE kind = 'outside' LIMIT 1");
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        $this->pdo->exec("DELETE FROM articles WHERE slug LIKE 'tst-acs-%'");
        // Unicode-Grenzfälle: Umlaute, Emoji (4 Byte), kombinierendes Zeichen, CRLF, Codeblock mit „#“, doppelte Überschrift
        $intro = "Vorspann 🚀 mit e\u{0301} und ÄÖÜ ß.\r\n\r\n";
        $sec = static fn(string $t, string $x): string => "## $t\r\n" . str_repeat($x . " Größe ☃ 日本語 🚀. ", 60) . "\r\n\r\n";
        $this->md = $intro . "# Titel\r\n\r\n" . $sec('Einleitung', 'a') . "```\r\n# kein Abschnitt\r\n```\r\n\r\n### Detail\r\nText.\r\n\r\n" . $sec('Einleitung', 'b') . $sec('Ende', 'c') . "Schluss ohne Zeilenumbruch";
        $ins = $this->pdo->prepare("INSERT INTO articles (slug, lang, kind, title, summary, category, body_md, body_html, body_text, ai_assisted, checked_at, published_at, status, is_test_data, owner_oid) VALUES (?,?,?,?,?,'',?,?,?,0,NULL,UTC_TIMESTAMP(),?,?,'tst')");
        $ins->execute(['tst-acs-pub', 'de', 'blog', 'Inhaltstest', 'Kurz', $this->md, '<p>Inhalt <b>fett</b> 🚀</p>', 'inhalt', 'published', 0]);
        $ins->execute(['tst-acs-draft', 'de', 'blog', 'Entwurf', '', 'geheim', '<p>geheim</p>', 'geheim', 'draft', 0]);
        $ins->execute(['tst-acs-test', 'de', 'blog', 'Testdaten', '', 'x', '<p>x</p>', 'x', 'published', 1]);
        $id = (int) $this->pdo->query("SELECT id FROM articles WHERE slug = 'tst-acs-pub'")->fetchColumn();
        $this->pdo->prepare("INSERT INTO article_sources (article_id, position, title, url) VALUES (?,1,'Quelle A','https://example.org/a')")->execute([$id]);
        $this->svc = new ArticleContentService($this->pdo, 'tst-secret');
    }

    protected function tearDown(): void
    {
        $this->pdo?->exec("DELETE FROM articles WHERE slug LIKE 'tst-acs-%'");
    }

    /** @return array<string,mixed> */
    private function row(string $slug = 'tst-acs-pub'): array
    {
        $r = $this->svc->resolve('blog', $slug);
        self::assertNotNull($r);
        return $r;
    }

    public function testPagedMarkdownReconstructsBytesExactlyAndHashesAgreeAcrossInterfaces(): void
    {
        $r = $this->row();
        $all = '';
        $cursor = '';
        $pages = 0;
        do {
            $p = $this->svc->content($r, 'markdown', $cursor, 1000);
            $all .= $p['content'];
            $cursor = (string) $p['nextCursor'];
            $pages++;
            self::assertLessThanOrEqual(1000, $p['returned']);
        } while ($cursor !== '');
        self::assertGreaterThan(3, $pages);
        self::assertSame($this->md, $all, 'Konkatenation ergibt exakt die Darstellung (CRLF, Emoji, kombinierendes Zeichen)');
        self::assertSame(hash('sha256', $this->md), $p['contentHash']);
        self::assertSame(strlen($this->md), $p['totalBytes']);
        self::assertSame(mb_strlen($this->md, 'UTF-8'), $p['totalChars']);
        self::assertGreaterThan($p['totalChars'], $p['totalBytes'], 'Bytes und Codepoints sind getrennte Maße');
        $v = $this->svc->version($r);
        self::assertSame($p['contentHash'], $v['hashes']['markdownHash']);
        $api = (new PublicApi($this->pdo))->post('blog', 'tst-acs-pub', '', true);
        self::assertSame($v['hashes']['markdownHash'], $api['content_hash'], 'REST-Altfeld content_hash bleibt der Markdown-Hash');
        self::assertSame('crlf', $v['markdownInfo']['lineEndings']);
        self::assertFalse($v['markdownInfo']['endsWithNewline']);
        foreach (['text', 'html'] as $f) {
            $q = $this->svc->content($r, $f, '', 40000);
            self::assertSame(hash('sha256', $q['content']), $q['contentHash'], $f);
        }
    }

    public function testOutlineSectionsAreStableLosslessAndIgnoreCodeFences(): void
    {
        $r = $this->row();
        $o = $this->svc->outline($r);
        $ids = array_column($o['sections'], 'id');
        self::assertSame(['einleitung-vorspann', 'titel', 'einleitung', 'detail', 'einleitung-2', 'ende'], $ids);
        self::assertNotContains('kein-abschnitt', $ids, 'Überschriften im Codeblock zählen nicht');
        $titel = $o['sections'][1];
        self::assertSame(1, $titel['level']);
        self::assertSame($o['totalChars'], $titel['end'], 'Abschnitt schließt Unterabschnitte ein');
        $einl = $o['sections'][2];
        self::assertSame('titel', $einl['parentId']);
        $s = $this->svc->content($r, 'markdown', '', 40000, 'einleitung');
        self::assertSame($einl['sectionHash'], $s['sectionHash']);
        self::assertSame(hash('sha256', $s['content']), $s['sectionHash']);
        self::assertSame(mb_substr($this->md, $einl['start'], $einl['chars'], 'UTF-8'), $s['content']);
        self::assertSame($ids, array_column($this->svc->outline($r)['sections'], 'id'), 'stabil bei wiederholtem Aufruf');
        $this->expectExceptionMessage('section_not_found');
        $this->svc->content($r, 'markdown', '', 1000, 'gibt-es-nicht');
    }

    public function testSectionIdsWithUmlautsAreValidUtf8AndStable(): void
    {
        $long = 'Änderungen und Prüfergebnisse für Behörden, Größenordnungen und Qualitätssicherung im Überblick';
        $md = "# Titel\n\n## Änderungen seit dem letzten Stand\nText A.\n\n## $long\nText B.\n\n## Änderungen seit dem letzten Stand\nText C.\n";
        $ids = array_column($this->svc->sections($md), 'id');
        self::assertContains('änderungen-seit-dem-letzten-stand', $ids);
        self::assertContains('änderungen-seit-dem-letzten-stand-2', $ids, 'Duplikate werden nummeriert');
        foreach ($ids as $id) {
            self::assertTrue(mb_check_encoding($id, 'UTF-8'), 'gültiges UTF-8: ' . bin2hex($id));
            self::assertMatchesRegularExpression('/^[\p{L}\p{N}_-]{1,80}$/u', $id);
            self::assertLessThanOrEqual(62, mb_strlen($id, 'UTF-8'));
        }
        self::assertSame($ids, array_column($this->svc->sections($md), 'id'), 'stabil');
    }

    public function testCursorIsSignedBoundAndRejectedOnChangeOrWithdrawal(): void
    {
        $r = $this->row();
        $c = (string) $this->svc->content($r, 'markdown', '', 1000)['nextCursor'];
        foreach ([$c . 'x', substr($c, 0, -1) . (substr($c, -1) === '0' ? '1' : '0'), 'abc.def', str_replace('.', 'X', $c)] as $bad) {
            try {
                $this->svc->content($r, 'markdown', $bad, 1000);
                self::fail('manipulierter Cursor');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('cursor_invalid', $e->getMessage());
            }
        }
        $other = new ArticleContentService($this->pdo, 'anderes-secret');
        try {
            $other->content($r, 'markdown', $c, 1000);
            self::fail('Cursor eines anderen Geheimnisses');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('cursor_invalid', $e->getMessage());
        }
        try {
            $this->svc->content($r, 'html', $c, 1000); // an das Format gebunden
            self::fail('falsches Format');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('cursor_invalid', $e->getMessage());
        }
        $this->pdo->prepare("UPDATE articles SET body_md = CONCAT(body_md, ' neu') WHERE slug = 'tst-acs-pub'")->execute();
        try {
            $this->svc->content($this->row(), 'markdown', $c, 1000);
            self::fail('Versionswechsel');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('cursor_stale', $e->getMessage(), 'geänderter Inhalt macht den Cursor ungültig');
        }
        $this->pdo->exec("UPDATE articles SET status = 'archived' WHERE slug = 'tst-acs-pub'");
        self::assertNull($this->svc->resolve('blog', 'tst-acs-pub'), 'zurückgezogene Artikel sind auch mit altem Cursor nicht mehr abrufbar');
    }

    public function testOnlyPublishedNonTestArticlesAndSourcesAndMedia(): void
    {
        self::assertNull($this->svc->resolve('blog', 'tst-acs-draft'));
        self::assertNull($this->svc->resolve('blog', 'tst-acs-test'));
        self::assertNull($this->svc->resolve('blog', '../etc'));
        $r = $this->row();
        self::assertSame([['title' => 'Quelle A', 'url' => 'https://example.org/a']], $this->svc->sources($r));
        self::assertSame([], $this->svc->media($r));
        $v = $this->svc->version($r);
        self::assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $v['etag']);
        self::assertSame($v['etag'], $this->svc->version($this->row())['etag'], 'ETag stabil bei unverändertem Stand');
    }

    public function testPublicMcpOffersReadOnlyContentToolsWithSameHashes(): void
    {
        $m = new PublicMcp(new PublicApi($this->pdo));
        [, $o] = $m->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        $names = array_column($o['result']['tools'], 'name');
        foreach (['article_get_content', 'article_get_outline', 'article_get_section', 'article_get_sources', 'article_get_media', 'article_get_version'] as $n) {
            self::assertContains($n, $names);
        }
        foreach ($o['result']['tools'] as $t) {
            self::assertTrue($t['annotations']['readOnlyHint'], $t['name']);
            self::assertDoesNotMatchRegularExpression('/create|revision|request|publish|write|draft/', $t['name'], 'Public MCP registriert keine Schreibwerkzeuge');
        }
        $call = fn(string $n, array $a) => $m->handle(json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $n, 'arguments' => $a]]))[1]['result'];
        $ver = $call('article_get_version', ['area' => 'blog', 'slug' => 'tst-acs-pub'])['structuredContent'];
        $c = $call('article_get_content', ['area' => 'blog', 'slug' => 'tst-acs-pub', 'limit' => 40000])['structuredContent'];
        self::assertSame($ver['hashes']['markdownHash'], $c['contentHash']);
        self::assertSame($this->md, $c['content']);
        $sec = $call('article_get_section', ['area' => 'blog', 'slug' => 'tst-acs-pub', 'id' => 'ende'])['structuredContent'];
        self::assertSame(hash('sha256', $sec['content']), $sec['sectionHash']);
        self::assertTrue($call('article_get_content', ['area' => 'blog', 'slug' => 'tst-acs-draft'])['isError'], 'Entwurf nicht abrufbar');
        $bad = $call('article_get_content', ['area' => 'blog', 'slug' => 'tst-acs-pub', 'cursor' => 'x.y'])['structuredContent'];
        self::assertSame('cursor_invalid', $bad['error']);
        [, $e] = $m->handle('{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"article_get_content","arguments":{"area":"blog","slug":"tst-acs-pub","limit":999999}}}');
        self::assertSame(-32602, $e['error']['code'], 'Größenlimit im Schema');
    }

    public function testAuthenticatedMcpSharesContentAndProtectsRevisions(): void
    {
        $now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $srv = new McpServer(new ArticleRepository($this->pdo), new Jobs($this->pdo, $now), fn(string $t) => true, fn() => ['id' => 1, 'queue' => null, 'name' => 'x', 'component' => null]);
        $auth = ['oid' => 'tst-w', 'scopes' => ['articles:read', 'drafts:write'], 'id' => 2];
        $call = fn(string $n, array $a) => $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $n, 'arguments' => $a]]), $auth)[1]['result'] ?? null;
        $ver = $call('article_get_version', ['slug' => 'tst-acs-pub', 'kind' => 'blog'])['structuredContent'];
        $pub = (new PublicApi($this->pdo))->post('blog', 'tst-acs-pub', '', true);
        self::assertSame($pub['content_hash'], $ver['hashes']['markdownHash'], 'gleiche Hashes in beiden Schnittstellen');
        $md = str_repeat('Neue Fassung des Artikels. ', 5);
        $noBase = $call('article_request_revision', ['slug' => 'tst-acs-pub', 'kind' => 'blog', 'instruction' => 'kürzen bitte', 'markdown' => $md]);
        self::assertTrue($noBase['isError']);
        self::assertStringContainsString('revision_base_required', json_encode($noBase));
        $half = $call('article_request_revision', ['slug' => 'tst-acs-pub', 'kind' => 'blog', 'instruction' => 'kürzen bitte', 'markdown' => $md, 'expectedVersion' => 1]);
        self::assertStringContainsString('revision_base_incomplete', json_encode($half));
        $stale = $call('article_request_revision', ['slug' => 'tst-acs-pub', 'kind' => 'blog', 'instruction' => 'kürzen bitte', 'markdown' => $md, 'expectedVersion' => 1, 'expectedContentHash' => str_repeat('a', 64), 'idempotencyKey' => 'tst-acs-key-1']);
        self::assertTrue($stale['isError']);
        self::assertStringContainsString('version_conflict', json_encode($stale), 'abweichender Hash wird abgelehnt, nichts überschrieben');
    }
}
