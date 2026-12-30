<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Agents\ReviewTasks;
use BlogSite\Auth\Authorization as A;
use BlogSite\Db;
use BlogSite\Editorial\DraftRepository;
use BlogSite\Editorial\PlainReview;
use BlogSite\Editorial\Publishing;
use BlogSite\Editorial\Workflow;
use BlogSite\Env;
use BlogSite\Mcp\McpMedia;
use PHPUnit\Framework\TestCase;

final class McpMediaTest extends TestCase
{
    private \PDO $pdo;
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM mcp_media LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 035.');
        }
        $this->pdo->exec("DELETE FROM mcp_media WHERE alt LIKE 'test-mm-%'");
        $this->pdo->exec("DELETE FROM articles WHERE slug LIKE 'test-mm-%'");
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec("DELETE FROM mcp_media WHERE alt LIKE 'test-mm-%'");
            $this->pdo->exec("DELETE FROM articles WHERE slug LIKE 'test-mm-%'");
        }
    }

    public function testUploadValidatesAndIsOwnerScoped(): void
    {
        $m = new McpMedia($this->pdo);
        $r = $m->upload('tst-a', ['dataBase64' => self::PNG, 'alt' => 'test-mm-Bild', 'creator' => 'Ich', 'license' => 'CC0']);
        $this->assertSame(1, $r['width']);
        $this->assertSame($r['mediaId'], $m->upload('tst-a', ['dataBase64' => self::PNG, 'alt' => 'test-mm-Bild', 'creator' => 'Ich', 'license' => 'CC0'])['mediaId'], 'gleiches Bild wird nicht doppelt abgelegt');
        $this->assertCount(1, array_filter($m->list('tst-a'), fn($x) => str_starts_with((string) $x['alt'], 'test-mm-')));
        $this->assertSame([], $m->list('tst-b'), 'fremde Bilder sind unsichtbar');
        foreach ([['dataBase64' => 'keinbild!!'], ['dataBase64' => base64_encode(str_repeat('x', 100))], ['dataBase64' => self::PNG, 'alt' => 'test-mm-x', 'creator' => '', 'license' => 'CC0']] as $bad) {
            try {
                $m->upload('tst-a', $bad + ['alt' => 'test-mm-x', 'creator' => 'c', 'license' => 'l']);
                $this->fail('ungültig');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            $m->assign('tst-b', $r['mediaId'], 'test-mm-slug', 'cover');
            $this->fail('fremd');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testPublishingTakesApprovedMcpImagesAsCoverAndInline(): void
    {
        $m = new McpMedia($this->pdo);
        $r = $m->upload('tst-a', ['dataBase64' => self::PNG, 'alt' => 'test-mm-Titel', 'creator' => 'Ich', 'license' => 'CC0']);
        $m->assign('tst-a', $r['mediaId'], 'test-mm-artikel', 'cover');
        $b = $m->bundleFor('test-mm-artikel', [$r['mediaId']]);
        $this->assertCount(1, $b['media']);
        $this->assertStringStartsWith('![test-mm-Titel](media/', $b['front']);
        $pub = new Publishing($this->pdo, new Workflow());
        $md = "---\ntitle: \"T\"\nslug: test-mm-artikel\nlang: de\nkind: blog\nsummary: \"s\"\ntopics: []\nai_generated: true\n---\n" . $b['front'] . "Ein ausreichend langer Text für den Test.\n";
        $res = $pub->publishPlain(new \BlogSite\Auth\Identity('t', 'test-mm-pub', 'P', [A::PUBLISHER]), $md, null, $b['media']);
        $this->assertSame('test-mm-artikel', $res['slug']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM media m JOIN articles a ON a.id = m.article_id WHERE a.slug = 'test-mm-artikel'")->fetchColumn());
        $this->assertStringContainsString('<img', (string) $this->pdo->query("SELECT body_html FROM articles WHERE slug = 'test-mm-artikel'")->fetchColumn());
        try { // Bild im Text ohne freigegebenen Upload bleibt verboten
            $pub->publishPlain(new \BlogSite\Auth\Identity('t', 'test-mm-pub', 'P', [A::PUBLISHER]), str_replace('test-mm-artikel', 'test-mm-zwei', $md), null, []);
            $this->fail('Bild ohne Upload');
        } catch (\BlogSite\Editorial\DraftRejected) {
            $this->addToAssertionCount(1);
        }
    }

    public function testProbeAppliesTheSameUrlRulesAsUpload(): void
    {
        $m = new McpMedia($this->pdo, fn() => $this->fail('darf nicht geladen werden'));
        $h = McpMedia::allowedHosts()[0];
        foreach (["https://$h:8443/x.png", "https://user:pw@$h/x.png", "http://$h/x.png", 'https://evil.example/x.png'] as $url) {
            $r = $m->probeFile(['file' => ['download_url' => $url]]);
            $this->assertFalse($r['download_successful'], $url);
            $this->assertSame('FILE_URL_NOT_ALLOWED', $r['code'] ?? $r['error_code'] ?? 'FILE_URL_NOT_ALLOWED', $url);
        }
    }

    public function testManualDraftWithPoolImageBecomesApprovablePackage(): void
    {
        $m = new McpMedia($this->pdo);
        $r = $m->uploadUser('tst-ed', ['dataBase64' => self::PNG, 'alt' => 'test-mm-Editor', 'creator' => 'Ich', 'license' => 'CC0']);
        $path = 'media/' . $r['sha256'] . '.png';
        $dm = new \BlogSite\Editorial\DraftMedia($this->pdo);
        $md = "---\ntitle: \"T\"\nslug: test-mm-manuell\nlang: de\nkind: blog\nsummary: \"s\"\ntopics: []\n---\n![test-mm-Editor]({$path})\n\nEin ausreichend langer Text.\n";
        $stored = $dm->compose($md, [], 'tst-ed');
        $this->assertTrue(\BlogSite\Editorial\Bundle::isBundle($stored), 'mit Bild wird ein Paket gespeichert');
        $hash = Publishing::packageHash($stored);
        $again = \BlogSite\Editorial\DraftMedia::split($stored);
        $this->assertSame($md, $again['markdown']);
        $this->assertArrayHasKey($path, $again['media']);
        $this->assertSame($stored, $dm->compose($again['markdown'], $again['media']), 'erneutes Speichern ändert das Paket nicht');
        $this->assertSame($hash, Publishing::packageHash($dm->compose($again['markdown'], $again['media'])));
        $this->assertSame('image/png', $dm->serve($r['sha256'], $stored)['mime']);
        $this->assertNull($dm->serve($r['sha256'], null, 'tst-fremd'), 'Pool-Bild eines anderen Benutzers wird nicht ausgeliefert');
        $this->assertNull($dm->serve($r['sha256'], null), 'ohne Besitzerangabe nie');
        $this->assertSame('image/png', $dm->serve($r['sha256'], null, 'tst-ed')['mime']);
        $this->assertStringContainsString('data-md="' . $path . '"', \BlogSite\Editorial\DraftMedia::rewriteHtml('<p><img src="' . $path . '" alt="x" /></p>', 'ABC'));
        try {
            $dm->compose("![x](media/" . str_repeat('0', 64) . ".png)\n");
            $this->fail('unbekanntes Bild');
        } catch (\BlogSite\Editorial\DraftRejected) {
            $this->addToAssertionCount(1);
        }
        try {
            $dm->compose("![x](https://example.org/a.png)\n");
            $this->fail('externes Bild');
        } catch (\BlogSite\Editorial\DraftRejected) {
            $this->addToAssertionCount(1);
        }
        $this->pdo->exec("DELETE FROM mcp_media WHERE owner LIKE 'user:%' AND alt LIKE 'test-mm-%'");
    }

    public function testChatGptFileHandoffIsAnnouncedValidatedAndSsrfSafe(): void
    {
        $srv = new \BlogSite\Mcp\McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))), fn() => true, fn() => null, new McpMedia($this->pdo, fn(string $u) => base64_decode(self::PNG)));
        $auth = ['oid' => 'tst-fh', 'scopes' => ['articles:read', 'drafts:write'], 'id' => 1];
        $call = fn(array $m) => $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1] + $m), $auth)[1];
        $tool = array_values(array_filter($call(['method' => 'tools/list'])['result']['tools'], fn($t) => $t['name'] === 'media_upload_file'))[0];
        $this->assertSame(['file'], $tool['_meta']['openai/fileParams']);
        $args = fn(array $f) => ['method' => 'tools/call', 'params' => ['name' => 'media_upload_file', 'arguments' => ['file' => $f, 'alt' => 'test-mm-fh', 'creator' => 'Ich', 'license' => 'CC0']]];
        $ok = $call($args(['download_url' => 'https://files.oaiusercontent.com/x/abc', 'file_id' => 'file_1']));
        $this->assertFalse($ok['result']['isError'] ?? false, json_encode($ok));
        $this->assertSame(1, $ok['result']['structuredContent']['width']);
        foreach (['http://files.oaiusercontent.com/a', 'https://evil.example/a', 'https://127.0.0.1/a', 'https://oaiusercontent.com.evil.example/a', 'https://user@files.oaiusercontent.com/a', 'ftp://files.oaiusercontent.com/a'] as $bad) {
            $r = $call($args(['download_url' => $bad, 'file_id' => 'f']));
            $this->assertTrue($r['result']['isError'] ?? false, $bad);
        }
        $this->assertArrayHasKey('error', $call($args(['download_url' => 'https://files.oaiusercontent.com/a'])), 'file_id fehlt');
    }

    public function testProbeReportsStagesWithoutStoringOrEchoingTheUrl(): void
    {
        $m = new McpMedia($this->pdo, fn(string $u) => base64_decode(self::PNG));
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_media')->fetchColumn();
        $ok = $m->probeFile(['file' => ['download_url' => 'https://files.oaiusercontent.com/secret-token', 'file_id' => 'f', 'file_name' => 'a.png']]);
        $this->assertSame('ok', $ok['status']);
        $this->assertSame('image/png', $ok['detected_mime_type']);
        $this->assertStringNotContainsString('secret-token', json_encode($ok));
        $this->assertSame($before, (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_media')->fetchColumn(), 'Diagnose speichert nichts');
        $this->assertSame('handoff', $m->probeFile(['file' => []])['stage']);
        $bad = $m->probeFile(['file' => ['download_url' => 'https://evil.example/x', 'file_id' => 'f']]);
        $this->assertSame(['download', 'error'], [$bad['stage'], $bad['status']]);
        $junk = (new McpMedia($this->pdo, fn() => str_repeat('x', 100)))->probeFile(['file' => ['download_url' => 'https://files.oaiusercontent.com/x', 'file_id' => 'f']]);
        $this->assertSame(['validation', true], [$junk['stage'], $junk['download_successful']]);
    }

    public function testWidgetToolsResourceAndErrorCodes(): void
    {
        $srv = new \BlogSite\Mcp\McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))), fn() => true, fn() => null, new McpMedia($this->pdo, fn(string $u) => str_contains($u, 'expired') ? throw new \BlogSite\Mcp\MediaError('FILE_URL_EXPIRED', 'abgelaufen') : base64_decode(self::PNG)));
        $auth = ['oid' => 'tst-wd', 'scopes' => ['articles:read', 'drafts:write'], 'id' => 1];
        $call = fn(array $m) => $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1] + $m), $auth)[1];
        $tools = array_column($call(['method' => 'tools/list'])['result']['tools'], null, 'name');
        $this->assertSame(\BlogSite\Mcp\McpServer::WIDGET_URI, $tools['media_select']['_meta']['ui']['resourceUri']);
        $this->assertTrue($tools['media_select']['annotations']['readOnlyHint']);
        $this->assertSame(['app'], $tools['media_upload_widget']['_meta']['ui']['visibility']);
        $this->assertSame(['app'], $tools['media_probe_widget']['_meta']['ui']['visibility']);
        $this->assertArrayNotHasKey('_meta', $tools['media_list']);
        $this->assertArrayHasKey('upload_file', array_flip(array_map(fn($n) => str_replace('media_', '', $n), array_keys($tools))), 'bestehende Werkzeuge bleiben');
        $list = $call(['method' => 'resources/list'])['result']['resources'];
        $this->assertSame(['text/html;profile=mcp-app'], array_column($list, 'mimeType'));
        $res = $call(['method' => 'resources/read', 'params' => ['uri' => \BlogSite\Mcp\McpServer::WIDGET_URI]])['result']['contents'][0];
        $this->assertStringContainsString('getFileDownloadUrl', $res['text']);

        $this->assertStringContainsString("method: 'ui/initialize'", $res['text']);
        $this->assertStringContainsString('ui/notifications/initialized', $res['text']);
        $this->assertStringNotContainsString('if (!oa.callTool) { rpc(', $res['text'], 'Handshake nie überspringen');
        $this->assertArrayHasKey('error', $call(['method' => 'resources/read', 'params' => ['uri' => 'ui://anderes']]));
        $t = fn(string $n, array $a) => $call(['method' => 'tools/call', 'params' => ['name' => $n, 'arguments' => $a]])['result'];
        $sel = $t('media_select', ['slug' => 'test-mm-sel', 'placement' => 'cover']);
        $this->assertSame('test-mm-sel', $sel['structuredContent']['slug']);
        $base = ['fileId' => 'f1', 'downloadUrl' => 'https://files.oaiusercontent.com/ok?token=geheim', 'fileName' => 'a.png', 'mimeType' => 'image/png'];
        $p = $t('media_probe_widget', $base)['structuredContent'];
        $this->assertTrue($p['ok']);
        $this->assertStringNotContainsString('geheim', json_encode($p));
        $u = $base + ['creator' => 'Ich', 'license' => 'CC0', 'alt' => 'test-mm-widget', 'idempotencyKey' => 'k1'];
        $one = $t('media_upload_widget', $u)['structuredContent'];
        $two = $t('media_upload_widget', $u)['structuredContent'];
        $this->assertTrue($one['ok']);
        $this->assertSame($one['mediaId'], $two['mediaId'], 'Wiederholung erzeugt keinen zweiten Upload');
        $this->assertTrue($two['duplicate']);
        $this->assertSame('FILE_URL_EXPIRED', $t('media_upload_widget', ['downloadUrl' => 'https://files.oaiusercontent.com/expired'] + $u)['structuredContent']['code']);
        $this->assertSame('FILE_URL_NOT_ALLOWED', $t('media_upload_widget', ['downloadUrl' => 'https://evil.example/x'] + $u)['structuredContent']['code']);
        $this->assertSame('MISSING_ATTRIBUTION', $t('media_upload_widget', ['alt' => '  '] + $u)['structuredContent']['code'] ?? $t('media_upload_widget', ['alt' => 'x', 'creator' => ' '] + $u)['structuredContent']['code']);
        $this->assertSame('UNSUPPORTED_MIME_TYPE', (new McpMedia($this->pdo, fn() => str_repeat('x', 100)))->uploadWidget('tst-wd', $u)['code']);
        $this->assertStringNotContainsString('geheim', json_encode($t('media_upload_widget', ['downloadUrl' => 'https://evil.example/x?token=geheim'] + $u)));
        // fehlende Freigabe: ohne media_select keine Ressource
        $off = new \BlogSite\Mcp\McpServer(new \BlogSite\ArticleRepository($this->pdo), new \BlogSite\Mcp\Jobs($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))), fn($n) => $n !== 'media_select', fn() => null, new McpMedia($this->pdo));
        $r = $off->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/list']), $auth)[1];
        $this->assertSame([], $r['result']['resources']);
    }
}
