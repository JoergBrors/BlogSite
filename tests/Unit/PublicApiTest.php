<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\{Db, Env, PublicApi, PublicMcp};
use PDO;
use PHPUnit\Framework\TestCase;

/** ADR-PUBLIC-003: öffentliche Lese-API und read-only MCP – nur veröffentlichte Nicht-Testdaten, Allowlist, Grenzen. */
final class PublicApiTest extends TestCase
{
    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query("SELECT 1 FROM articles WHERE kind = 'outside' LIMIT 1");
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 047.');
        }
        $ins = $this->pdo->prepare("INSERT INTO articles (slug, lang, kind, title, summary, category, body_md, body_html, body_text, ai_assisted, checked_at, published_at, status, is_test_data, owner_oid) VALUES (?,?,?,?,?,'',?,?,?,0,NULL,UTC_TIMESTAMP(),?,?,'test')");
        $ins->execute(['tst-dis-pub', 'de', 'blog', 'Pubtitel', 'Kurz', 'm', '<p>Inhalt <b>fett</b></p>', 'inhalt', 'published', 0]);
        $ins->execute(['tst-dis-out', 'de', 'outside', 'Persönlich', 'Kartoffelsalat', 'm', '<p>x</p>', 'x', 'published', 0]);
        $ins->execute(['tst-dis-test', 'de', 'blog', 'Testdaten', '', 'm', '<p>x</p>', 'x', 'published', 1]);
        $ins->execute(['tst-dis-draft', 'de', 'blog', 'Entwurf', '', 'm', '<p>x</p>', 'x', 'draft', 0]);
    }

    protected function tearDown(): void
    {
        $this->pdo?->exec("DELETE FROM articles WHERE slug LIKE 'tst-dis-%'");
    }

    public function testPostsOnlyPublishedNonTestAndAllowlistFields(): void
    {
        $api = new PublicApi($this->pdo);
        $r = $api->posts('', '', 'Pubtitel', 50, 0);
        self::assertSame(['tst-dis-pub'], array_column($r['items'], 'slug'));
        self::assertSame(['title', 'slug', 'area', 'lang', 'summary', 'category', 'published_at', 'ai_assisted', 'url'], array_keys($r['items'][0]));
        self::assertSame(['tst-dis-out'], array_column($api->posts('outside', '', 'Kartoffelsalat', 5, 0)['items'], 'slug'));
        self::assertNotContains('tst-dis-test', array_column($api->posts('', '', 'Testdaten', 50, 0)['items'], 'slug'));
        self::assertNotContains('tst-dis-draft', array_column($api->posts('', '', 'Entwurf', 50, 0)['items'], 'slug'));
        self::assertLessThanOrEqual(PublicApi::MAX_LIMIT, count((new PublicApi($this->pdo))->posts('', '', '', 9999, 0)['items']));
    }

    public function testGetPostReturnsTextAndHidesDraft(): void
    {
        $a = new PublicApi($this->pdo);
        self::assertNull($a->post('blog', 'tst-dis-draft'));
        self::assertNull($a->post('blog', 'tst-dis-test'));
        self::assertNull($a->post('blog', '../etc'));
        $p = $a->post('blog', 'tst-dis-pub');
        self::assertSame('Inhalt fett', $p['text']);
        self::assertFalse($p['truncated']);
    }

    public function testMcpProtocolAndReadOnlyTools(): void
    {
        $m = new PublicMcp(new PublicApi($this->pdo));
        [$s, $o] = $m->handle('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26"}}');
        self::assertSame(200, $s);
        self::assertSame('2025-03-26', $o['result']['protocolVersion']);
        self::assertSame([202, null], $m->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}'));
        [, $o] = $m->handle('{"jsonrpc":"2.0","id":2,"method":"tools/list"}');
        $names = array_column($o['result']['tools'], 'name');
        self::assertSame(['list_posts', 'search_posts', 'get_post', 'list_tags', 'get_site_info'], $names);
        foreach ($o['result']['tools'] as $t) {
            self::assertTrue($t['annotations']['readOnlyHint']);
        }
        [, $o] = $m->handle('{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"get_post","arguments":{"area":"blog","slug":"tst-dis-draft"}}}');
        self::assertTrue($o['result']['isError']);
        [, $o] = $m->handle('{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"delete_post","arguments":{}}}');
        self::assertSame(-32602, $o['error']['code']);
        [, $o] = $m->handle('{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"search_posts","arguments":{"q":"Pubtitel"}}}');
        self::assertSame('tst-dis-pub', $o['result']['structuredContent']['items'][0]['slug']);
        self::assertSame(400, $m->handle('[{"jsonrpc":"2.0","id":1,"method":"ping"}]')[0]);
        self::assertSame(413, $m->handle(str_repeat('x', PublicMcp::MAX_BODY + 1))[0]);
    }
}
