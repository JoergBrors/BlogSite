<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Setup\{ConfigWriter, SetupState, Validators as V};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidatorsTest extends TestCase
{
    public static function baseUrls(): iterable
    {
        yield ['https://blog.example.de', true];
        yield ['https://blog.example.de/', true];
        yield ['http://blog.example.de', false];
        yield ['https://user:pw@blog.example.de', false];
        yield ['https://blog.example.de/pfad', false];
        yield ['https://blog.example.de?x=1', false];
        yield ['https://localhost', true];
        yield ['ftp://blog.example.de', false];
        yield ['https://exa mple.de', false];
        yield ['https://nodot', false];
    }

    #[DataProvider('baseUrls')]
    public function testBaseUrl(string $in, bool $ok): void
    {
        $this->assertSame($ok, V::baseUrl($in)[0] !== null, $in);
    }

    public function testHttpLoopbackOnlyWhenAllowed(): void
    {
        $this->assertNull(V::baseUrl('http://127.0.0.1:8765')[0]);
        $this->assertSame('http://127.0.0.1:8765', V::baseUrl('http://127.0.0.1:8765', true)[0]);
        $this->assertNull(V::baseUrl('http://blog.example.de', true)[0], 'Remote-Host nie mit http');
    }

    public function testGuid(): void
    {
        $this->assertNotNull(V::guid('11111111-1111-1111-1111-111111111111')[0]);
        $this->assertNull(V::guid('nicht-gültig')[0]);
        $this->assertNull(V::guid("11111111-1111-1111-1111-111111111111\n<x>")[0]);
    }

    public function testAgeRecipient(): void
    {
        $pub = 'age1' . str_repeat('q', 58);
        $this->assertSame($pub, V::ageRecipient($pub)[0]);
        $this->assertStringContainsString('PRIVATER', (string) V::ageRecipient('AGE-SECRET-KEY-1QQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQ')[1]);
        $this->assertNull(V::ageRecipient('age1kurz')[0]);
        $this->assertNull(V::ageRecipient('age1' . str_repeat('b', 58))[0], 'b ist nicht im bech32-Alphabet');
    }

    public function testPublicHttpsUrlBlocksInternalTargets(): void
    {
        $res = fn(array $ips) => fn(string $h) => $ips;
        $this->assertNotNull(V::publicHttpsUrl('https://mcp.example.com/api', $res(['93.184.216.34']))[0]);
        foreach ([
            'http://mcp.example.com' => ['93.184.216.34'],
            'https://localhost/x' => ['127.0.0.1'],
            'https://127.0.0.1/x' => [],
            'https://10.0.0.5/x' => [],
            'https://[::1]/x' => [],
            'https://169.254.169.254/latest' => [],
            'https://intern.example.com' => ['192.168.1.20'],
            'https://rebind.example.com' => ['93.184.216.34', '10.1.1.1'],
            'https://u:p@mcp.example.com' => ['93.184.216.34'],
            'https://mcp.example.com:8443' => ['93.184.216.34'],
            'https://host.local' => ['93.184.216.34'],
            'https://nirgendwo.example.com' => [],
        ] as $url => $ips) {
            $this->assertNull(V::publicHttpsUrl($url, $res($ips))[0], $url);
        }
    }

    public function testSourceHostsAndTools(): void
    {
        $this->assertSame(['devblogs.microsoft.com', 'learn.microsoft.com'], V::sourceHosts("https://devblogs.microsoft.com/powershell/\nlearn.microsoft.com")[0]);
        $this->assertNull(V::sourceHosts('http://x.example.com')[0]);
        $this->assertNull(V::sourceHosts('')[0]);
        $this->assertNull(V::sourceHosts('evil;rm -rf')[0]);
        $this->assertSame(['search', 'fetch_page'], V::toolNames('search, fetch_page')[0]);
        $this->assertNull(V::toolNames('')[0], 'keine pauschale Freigabe');
        $this->assertNull(V::toolNames('a;$(x)')[0]);
    }

    public function testMiscFields(): void
    {
        $this->assertNotNull(V::timezone('Europe/Berlin')[0]);
        $this->assertNull(V::timezone('Mars/Olympus')[0]);
        $this->assertNull(V::title("Ti\x00tel")[0]);
        $this->assertNull(V::title(str_repeat('x', 81))[0]);
        $this->assertNull(V::intRange('101', 1, 100, 'Limit')[0]);
        $this->assertSame(25, V::intRange('25', 1, 100, 'Limit')[0]);
        $this->assertNotNull(V::secretRef('OPENAI_API_KEY')[0]);
        $this->assertNull(V::secretRef('sk-abc123realKeyValue')[0], 'echter Schlüssel statt Name');
        $this->assertNull(V::model('gpt 5; drop')[0]);
        $this->assertNull(V::time('24:00')[0]);
        $this->assertSame('08:30', V::time('08:30')[0]);
    }

    public function testConfigWriterAllowlistAndPermissions(): void
    {
        $f = sys_get_temp_dir() . '/bs-env-' . bin2hex(random_bytes(3));
        $w = new ConfigWriter($f);
        $w->merge(['APP_URL' => 'https://x.example.de']);
        $w->merge(['DB_PASS' => 'geheim']);
        $this->assertSame('https://x.example.de', $w->read()['APP_URL'], 'merge erhält vorhandene Werte');
        foreach ([['EVIL' => 'x'], ['APP_URL' => "a\nDB_PASS=x"]] as $bad) {
            try {
                $w->merge($bad);
                $this->fail('erwartet: Ablehnung');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        unlink($f);
    }

    public function testSetupStateIsAtomicAndPersistent(): void
    {
        $f = sys_get_temp_dir() . '/bs-state-' . bin2hex(random_bytes(3)) . '.json';
        $s = new SetupState($f);
        $this->assertSame('todo', $s->status('02'));
        $s->done('02');
        $s->done('09', 'skipped');
        $this->assertSame('done', (new SetupState($f))->status('02'));
        $this->assertSame('skipped', $s->status('09'));
        $s->clear();
        $this->assertFileDoesNotExist($f);
    }
}
