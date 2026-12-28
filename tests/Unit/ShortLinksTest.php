<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\ShortLinks\{HttpShortLinks, LocalShortLinks, ShortLinkApi};
use PHPUnit\Framework\TestCase;

final class ShortLinksTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite fehlt.');
        }
        $this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
        $this->pdo->exec('CREATE TABLE short_link_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT, key_hash TEXT UNIQUE, max_per_day INT, created_at TEXT, last_used_at TEXT NULL, revoked_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE short_links (code TEXT PRIMARY KEY, target TEXT, target_sha TEXT, key_id INT DEFAULT 0, created_at TEXT, expires_at TEXT NULL, hits INT DEFAULT 0, active INT DEFAULT 1, UNIQUE (key_id, target_sha))');
        $this->t = new \DateTimeImmutable('2026-12-28 10:00:00', new \DateTimeZone('UTC'));
    }

    private function svc(int $key = 0): LocalShortLinks
    {
        return new LocalShortLinks($this->pdo, 'https://brors.org', $key, fn() => $this->t);
    }

    public function testCreateYieldsRoutableEightCharCodeAndIsIdempotent(): void
    {
        $a = $this->svc()->create('https://example.org/a?b=1');
        $this->assertTrue($a['created']);
        $this->assertTrue(LocalShortLinks::routable($a['code']));
        $this->assertSame('https://brors.org/' . $a['code'], $a['short']);
        $b = $this->svc()->create('https://example.org/a?b=1');
        $this->assertFalse($b['created']);
        $this->assertSame($a['code'], $b['code']);
        $this->assertSame('https://example.org/a?b=1', $this->svc()->resolve($a['code']));
    }

    /** @dataProvider badTargets */
    public function testRejectsUnsafeTargets(string $u): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->svc()->create($u);
    }

    /** @return iterable<string,array{string}> */
    public static function badTargets(): iterable
    {
        yield 'http' => ['http://example.org/'];
        yield 'js' => ['javascript:alert(1)'];
        yield 'user' => ['https://u:p@example.org/'];
        yield 'ip' => ['https://127.0.0.1/x'];
        yield 'localhost' => ['https://localhost/x'];
        yield 'blank' => ['https://example.org/a b'];
        yield 'lang' => ['https://example.org/' . str_repeat('a', 2000)];
    }

    public function testCustomCodeAndCollision(): void
    {
        $this->svc()->create('https://example.org/x', ['code' => 'mylink01']);
        $this->expectException(\InvalidArgumentException::class);
        $this->svc(1)->create('https://example.org/y', ['code' => 'mylink01']);
    }

    public function testExpiryAndDeactivate(): void
    {
        $r = $this->svc(7)->create('https://example.org/e', ['expiresAt' => '2026-12-29T00:00:00Z']);
        $this->assertSame('https://example.org/e', $this->svc(7)->resolve($r['code']));
        $this->t = $this->t->modify('+2 days');
        $this->assertNull($this->svc(7)->resolve($r['code']));
        $r2 = $this->svc(7)->create('https://example.org/f');
        $this->assertFalse($this->svc(8)->deactivate($r2['code']), 'fremder Schlüssel darf nichts ändern');
        $this->assertTrue($this->svc(7)->deactivate($r2['code']));
        $this->assertNull($this->svc()->resolve($r2['code']));
    }

    public function testRoutableNeedsDigit(): void
    {
        $this->assertTrue(LocalShortLinks::routable('au38we8f'));
        $this->assertFalse(LocalShortLinks::routable('download'));
        $this->assertFalse(LocalShortLinks::routable('au38we8'));
    }

    public function testApiAuthCreateInfoDeleteAndLimit(): void
    {
        $api = new ShortLinkApi($this->pdo, 'https://brors.org', fn() => $this->t);
        $this->assertSame(401, $api->handle('POST', '/api/shortlinks', '', '{}')[0]);
        $this->assertSame(401, $api->handle('POST', '/api/shortlinks', 'Bearer slk_' . str_repeat('0', 48), '{}')[0]);
        $k = ShortLinkApi::createKey($this->pdo, 'Test', 2, $this->t);
        $auth = 'Bearer ' . $k['key'];
        $this->assertNotSame($k['key'], $this->pdo->query('SELECT key_hash FROM short_link_keys')->fetchColumn(), 'nur der Hash wird gespeichert');
        [$st, $o] = $api->handle('POST', '/api/shortlinks', $auth, json_encode(['url' => 'https://example.org/1']));
        $this->assertSame(201, $st);
        $this->assertSame(200, $api->handle('POST', '/api/shortlinks', $auth, json_encode(['url' => 'https://example.org/1']))[0]);
        $this->assertSame(422, $api->handle('POST', '/api/shortlinks', $auth, json_encode(['url' => 'http://example.org/2']))[0]);
        $this->assertSame(400, $api->handle('POST', '/api/shortlinks', $auth, 'kein json')[0]);
        $this->assertSame(201, $api->handle('POST', '/api/shortlinks', $auth, json_encode(['url' => 'https://example.org/3']))[0]);
        $this->assertSame(429, $api->handle('POST', '/api/shortlinks', $auth, json_encode(['url' => 'https://example.org/4']))[0]);
        $this->assertSame(200, $api->handle('GET', '/api/shortlinks/' . $o['code'], $auth, '')[0]);
        $this->assertSame(200, $api->handle('DELETE', '/api/shortlinks/' . $o['code'], $auth, '')[0]);
        $this->assertSame(404, $api->handle('DELETE', '/api/shortlinks/' . $o['code'], $auth, '')[0]);
        $this->pdo->exec('UPDATE short_link_keys SET revoked_at = 1');
        $this->assertSame(401, $api->handle('GET', '/api/shortlinks/' . $o['code'], $auth, '')[0], 'widerrufener Schlüssel');
    }

    public function testHttpProviderSpeaksTheSameContract(): void
    {
        $seen = null;
        $p = new HttpShortLinks('https://short.example', 'slk_x', function (string $m, string $u, array $h, ?string $b) use (&$seen): array {
            $seen = [$m, $u, $h['Authorization'], json_decode((string) $b, true)];
            return [201, json_encode(['code' => 'ab12cd34', 'short' => 'https://short.example/ab12cd34'])];
        });
        $r = $p->create('https://example.org/z');
        $this->assertSame(['POST', 'https://short.example/api/shortlinks', 'Bearer slk_x', ['url' => 'https://example.org/z']], $seen);
        $this->assertSame('https://short.example/ab12cd34', $r['short']);
        $this->expectException(\InvalidArgumentException::class);
        new HttpShortLinks('http://unsicher.example', 'k', fn() => [200, '']);
    }
}
