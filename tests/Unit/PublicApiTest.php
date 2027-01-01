<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\{Db, Env, PublicApi, PublicCatalog, PublicMcp};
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
        self::assertSame(['title', 'slug', 'area', 'lang', 'summary', 'category', 'published_at', 'updated_at', 'ai_assisted', 'url'], array_keys($r['items'][0]));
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

    public function testPostHasMetadataAndIncrementalFeed(): void
    {
        $a = new PublicApi($this->pdo);
        $p = $a->post('blog', 'tst-dis-pub', '', true);
        foreach (['canonical_url', 'content_language', 'author', 'content_hash', 'topics', 'sources', 'content_truncated', 'content_url', 'text'] as $k) {
            self::assertArrayHasKey($k, $p);
        }
        self::assertSame(hash('sha256', 'm'), $p['content_hash']);
        $r = $a->posts('', '', '', 50, 0, gmdate('Y-m-d\\TH:i:s\\Z', time() - 120));
        self::assertContains('tst-dis-pub', array_column($r['items'], 'slug'));
        self::assertArrayHasKey('withdrawn', $r);
        self::assertNotContains('tst-dis-draft', array_column($r['items'], 'slug'));
    }

    public function testMcpStrictValidationAndCatalogToolsOnlyWhenEnabled(): void
    {
        $m = new PublicMcp(new PublicApi($this->pdo));
        [, $o] = $m->handle('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"search_posts","arguments":{"q":"x","evil":1}}}');
        self::assertSame(-32602, $o['error']['code']);
        [, $o] = $m->handle('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"list_posts","arguments":{"limit":"abc"}}}');
        self::assertSame(-32602, $o['error']['code']);
        [, $o] = $m->handle('{"jsonrpc":"2.0","id":3,"method":"tools/list"}');
        self::assertNotContains('list_catalogs', array_column($o['result']['tools'], 'name'));
        $m2 = new PublicMcp(new PublicApi($this->pdo), new PublicCatalog($this->pdo));
        [, $o] = $m2->handle('{"jsonrpc":"2.0","id":4,"method":"tools/list"}');
        $names = array_column($o['result']['tools'], 'name');
        foreach (['list_catalogs', 'search_catalog_items', 'get_catalog_item'] as $n) {
            self::assertContains($n, $names);
        }
    }

    public function testCatalogProjectionIsAllowlistAndPublicOnly(): void
    {
        try {
            $this->pdo->query('SELECT 1 FROM catalog_records LIMIT 1');
        } catch (\Throwable) {
            self::markTestSkipped('Keine Catalog-Tabellen.');
        }
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-pc-%'");
        $ins = $this->pdo->prepare("INSERT INTO catalogs (catalog_key, name, visibility, enabled, is_template, created_at, updated_at) VALUES (?,?,?,?,0,UTC_TIMESTAMP(),UTC_TIMESTAMP())");
        $ins->execute(['tst-pc-pub', 'Pub', 'public', 1]);
        $ins->execute(['tst-pc-priv', 'Priv', 'private', 1]);
        $ins->execute(['tst-pc-off', 'Off', 'public', 0]);
        $ids = [];
        foreach (['tst-pc-pub', 'tst-pc-priv', 'tst-pc-off'] as $k) {
            $ids[$k] = (int) $this->pdo->query("SELECT id FROM catalogs WHERE catalog_key = '$k'")->fetchColumn();
            $this->pdo->prepare("INSERT INTO catalog_records (catalog_id, source_id, catalog_version, content_hash, retrieved_at, first_seen_at, title, summary, canonical_url, evidence, attributes, external_id) VALUES (?,'geheim-src',1,'x',UTC_TIMESTAMP(),UTC_TIMESTAMP(),?,?,?,?,?,?)")
                ->execute([$ids[$k], 'Meldung', 'Kurz', 'https://example.org/x', 'GEHEIM-EVIDENZ', '{"x":"GEHEIM-ATTR"}', 'GEHEIM-EXT']);
        }
        try {
            $c = new PublicCatalog($this->pdo);
            self::assertContains('tst-pc-pub', array_column($c->catalogs(), 'key'));
            self::assertNotContains('tst-pc-priv', array_column($c->catalogs(), 'key'));
            self::assertNotContains('tst-pc-off', array_column($c->catalogs(), 'key'));
            self::assertNull($c->items('tst-pc-priv', '', '', '', '', 10));
            self::assertNull($c->items('tst-pc-off', '', '', '', '', 10));
            $json = json_encode($c->items('tst-pc-pub', '', '', '', '', 10));
            self::assertStringContainsString('Meldung', $json);
            foreach (['GEHEIM', 'evidence', 'attributes', 'external_id', 'source_id', 'provenance'] as $bad) {
                self::assertStringNotContainsString($bad, $json);
            }
        } finally {
            $this->pdo->exec("DELETE FROM catalog_records WHERE catalog_id IN (" . implode(',', $ids) . ")");
            $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-pc-%'");
        }
    }

    public function testAdminRestrictionsOnToolsAreasAndLimit(): void
    {
        $call = static fn(PublicMcp $m, string $json) => $m->handle($json)[1];
        $m = new PublicMcp(new PublicApi($this->pdo), null, ['tools' => 'search_posts, get_post', 'areas' => 'blog', 'max_limit' => '5']);
        $o = $call($m, '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        self::assertSame(['search_posts', 'get_post'], array_column($o['result']['tools'], 'name'));
        self::assertSame(['blog'], $o['result']['tools'][0]['inputSchema']['properties']['area']['enum']);
        self::assertSame(5, $o['result']['tools'][0]['inputSchema']['properties']['limit']['maximum']);
        $o = $call($m, '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"list_posts","arguments":{}}}');
        self::assertSame(-32602, $o['error']['code']);
        $o = $call($m, '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"search_posts","arguments":{"q":"x"}}}');
        self::assertSame(-32602, $o['error']['code']);
        $o = $call($m, '{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"search_posts","arguments":{"q":"Persönlich","area":"outside"}}}');
        self::assertSame(-32602, $o['error']['code']);
        $o = $call($m, '{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"search_posts","arguments":{"q":"Pubtitel","area":"blog","limit":6}}}');
        self::assertSame(-32602, $o['error']['code']);
        $o = $call($m, '{"jsonrpc":"2.0","id":6,"method":"tools/call","params":{"name":"search_posts","arguments":{"q":"Pubtitel","area":"blog","limit":5}}}');
        self::assertSame('tst-dis-pub', $o['result']['structuredContent']['items'][0]['slug']);
        $all = new PublicMcp(new PublicApi($this->pdo), null, ['areas' => 'blog,recherche']);
        self::assertNotContains('list_tags', array_column($call($all, '{"jsonrpc":"2.0","id":7,"method":"tools/list"}')['result']['tools'], 'name'));
        $v = static fn(array $post, array $cur = []) => \BlogSite\Admin\Settings::validate($post, $cur);
        self::assertSame([], $v(['PUBLIC_MCP_TOOLS' => ['get_post', 'list_posts'], 'PUBLIC_MCP_TOOLS__sent' => '1', 'PUBLIC_MCP_AREAS' => ['blog'], 'PUBLIC_MCP_AREAS__sent' => '1'])['errors']);
        self::assertSame('list_posts,get_post', $v(['PUBLIC_MCP_TOOLS' => ['get_post', 'list_posts'], 'PUBLIC_MCP_TOOLS__sent' => '1'])['values']['PUBLIC_MCP_TOOLS']);
        self::assertNotSame([], $v(['PUBLIC_MCP_TOOLS' => ['delete_all'], 'PUBLIC_MCP_TOOLS__sent' => '1'])['errors']);
        self::assertSame('none', $v(['PUBLIC_MCP_TOOLS__sent' => '1'])['values']['PUBLIC_MCP_TOOLS']);
        self::assertArrayHasKey('PUBLIC_MCP_AREAS', $v(['PUBLIC_MCP_AREAS__sent' => '1'])['errors']);
        self::assertSame('', $v(['PUBLIC_MCP_AREAS' => ['blog', 'recherche', 'outside'], 'PUBLIC_MCP_AREAS__sent' => '1'], ['PUBLIC_MCP_AREAS' => 'blog'])['values']['PUBLIC_MCP_AREAS']);
        self::assertSame([], $v(['PUBLIC_MCP_TOOLS' => ['get_post']])['values']); // nicht gesendet: unverändert
        self::assertArrayHasKey('PUBLIC_MCP_RATE', $v(['PUBLIC_MCP_RATE' => '601'])['errors']);
        self::assertArrayHasKey('PUBLIC_MCP_MAX_LIMIT', $v(['PUBLIC_MCP_MAX_LIMIT' => '0'])['errors']);
        self::assertArrayHasKey('PUBLIC_MCP_RATE', $v(['PUBLIC_MCP_RATE' => '5; DROP'])['errors']);
        self::assertSame([], $v(['PUBLIC_MCP_RATE' => '120', 'PUBLIC_MCP_MAX_LIMIT' => '10'])['errors']);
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
        self::assertSame(['list_posts', 'search_posts', 'get_post', 'list_tags', 'get_site_info', 'article_get_content', 'article_get_outline', 'article_get_section', 'article_get_sources', 'article_get_media', 'article_get_version'], $names);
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
