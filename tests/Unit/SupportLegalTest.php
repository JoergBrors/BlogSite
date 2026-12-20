<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Admin\Settings;
use BlogSite\Legal;
use BlogSite\Support;
use PHPUnit\Framework\TestCase;

final class SupportLegalTest extends TestCase
{
    private const FULL = ['LEGAL_NAME' => 'Beispiel Betreiber', 'LEGAL_STREET' => 'Teststraße 1', 'LEGAL_CITY' => '12345 Testort', 'LEGAL_EMAIL' => 'kontakt@example.test'];

    public function testLegalNeedsCompleteDataAndConfirmedReview(): void
    {
        $this->assertFalse(Legal::ready([]));
        $this->assertSame(Legal::REQUIRED, Legal::missing([]));
        $this->assertFalse(Legal::ready(self::FULL), 'ohne Prüfbestätigung kein Inhalt');
        $this->assertFalse(Legal::ready(['LEGAL_REVIEWED' => '1']), 'Bestätigung ohne Daten reicht nicht');
        $this->assertTrue(Legal::ready(self::FULL + ['LEGAL_REVIEWED' => '1']));
        $this->assertSame(['LEGAL_EMAIL'], Legal::missing(array_diff_key(self::FULL, ['LEGAL_EMAIL' => 1])));
    }

    public function testLegalSettingsAreValidatedAndOptional(): void
    {
        $r = Settings::validate(['LEGAL_NAME' => 'A B', 'LEGAL_EMAIL' => 'kein-mail', 'LEGAL_REVIEWED' => '1'], []);
        $this->assertArrayHasKey('LEGAL_EMAIL', $r['errors']);
        $this->assertSame('A B', $r['values']['LEGAL_NAME']);
        $this->assertSame('1', $r['values']['LEGAL_REVIEWED']);
        $this->assertArrayHasKey('LEGAL_NAME', Settings::validate(['LEGAL_NAME' => "x\ny"], [])['errors'], 'Zeilenumbruch abgelehnt');
        $this->assertSame([], Settings::validate(['LEGAL_NAME' => ''], ['LEGAL_NAME' => ''])['errors'], 'leer ist erlaubt (Seite zeigt dann den Hinweis)');
    }

    public function testBuiltSupportPagesAreCurrentAndBilingual(): void
    {
        $root = dirname(__DIR__, 2);
        $tmp = sys_get_temp_dir() . '/support-' . bin2hex(random_bytes(4));
        $ini = php_ini_loaded_file() ? ' -c ' . escapeshellarg(php_ini_loaded_file()) : '';
        $cmd = escapeshellarg(PHP_BINARY) . $ini . ' ' . escapeshellarg($root . '/tools/build-support.php') . ' ' . escapeshellarg($tmp) . ' 2>&1';
        exec($cmd, $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        foreach (['de', 'en'] as $l) {
            foreach (glob("$tmp/$l/*") as $f) {
                $norm = static fn(string $p) => str_replace("\r\n", "\n", (string) file_get_contents($p)); // Windows-Checkout kann CRLF liefern
                $this->assertSame($norm($f), $norm("$root/templates/support/$l/" . basename($f)), basename($f) . ' ist veraltet – tools/build-support.php ausführen');
            }
            $this->assertSame(count(glob("$tmp/$l/*")), count(glob("$root/templates/support/$l/*")));
        }
        $slugs = static fn(string $l) => array_column(Support::index($l), 'slug');
        $this->assertSame($slugs('de'), $slugs('en'), 'gleiche Seiten in beiden Sprachen');
        $this->assertGreaterThanOrEqual(15, count($slugs('de')));
        foreach (['erste-schritte', 'connect', 'docker-desktop', 'agenten', 'mcp', 'author-app', 'zertifikate-und-schluessel', 'azure-static-web-app', 'updates', 'backup-und-restore', 'fehlerbehebung', 'sicherheit', 'faq'] as $s) {
            $this->assertContains($s, $slugs('de'), $s);
        }
        $this->assertDirectoryExists($tmp);
        foreach (glob("$tmp/*/*") as $f) { unlink($f); }
        foreach (glob("$tmp/*") as $d) { rmdir($d); }
        rmdir($tmp);
    }

    public function testSupportPageLookupAndFallback(): void
    {
        $this->assertNotNull(Support::page('en', 'connect'));
        $this->assertStringContainsString('pairing code', Support::page('en', 'connect')['html']);
        $this->assertNull(Support::page('de', '../config'));
        $this->assertNull(Support::page('de', 'gibt-es-nicht'));
        $this->assertNotNull(Support::page('fr', 'connect'), 'unbekannte Sprache fällt auf Deutsch zurück');
        $this->assertStringNotContainsString('<script', Support::page('de', 'faq')['html']);
    }

    public function testSupportSearch(): void
    {
        $r = Support::search('de', 'Zertifikat');
        $this->assertNotEmpty($r);
        $this->assertSame('zertifikate-und-schluessel', $r[0]['slug'], 'Titeltreffer zuerst');
        $this->assertSame([], Support::search('de', 'qqqxyzunbekannt'));
        $this->assertSame([], Support::search('de', 'a'), 'zu kurze Begriffe');
        $this->assertNotEmpty(Support::search('en', 'revocation'));
        $this->assertArrayNotHasKey('score', Support::search('de', 'connect')[0]);
    }

    public function testDownloadsOnlyFromValidManifest(): void
    {
        $f = sys_get_temp_dir() . '/m-' . bin2hex(random_bytes(4)) . '.json';
        $this->assertNull(Support::downloads($f, 'https://dl.example/rel'), 'ohne Manifest nichts');
        file_put_contents($f, json_encode(['version' => '1.2.3', 'commit' => str_repeat('a', 40), 'compatibility' => ['connect_api' => '2'], 'artifacts' => [
            ['name' => 'blogsite-author-app-1.2.3.zip', 'sha256' => str_repeat('b', 64), 'size' => 10],
            ['name' => '../evil.sh', 'sha256' => str_repeat('c', 64)],
            ['name' => 'ok.zip', 'sha256' => 'zzz'],
            'kaputt',
        ]]));
        $d = Support::downloads($f, 'https://dl.example/rel');
        $this->assertSame(['blogsite-author-app-1.2.3.zip'], array_column($d['files'], 'name'), 'ungültige Einträge werden verworfen');
        $this->assertSame('https://dl.example/rel/v1.2.3/blogsite-author-app-1.2.3.zip', $d['files'][0]['url']);
        $this->assertNull(Support::downloads($f, 'http://unsicher.example')['files'][0]['url'], 'ohne gültige https-Basis kein Link');
        $this->assertNull(Support::downloads($f, 'javascript:alert(1)')['files'][0]['url']);
        file_put_contents($f, json_encode(['version' => 'x', 'artifacts' => []]));
        $this->assertNull(Support::downloads($f, ''));
        unlink($f);
    }

    public function testDownloadsShowImageDigestAndHideIncompatibleReleases(): void
    {
        $f = sys_get_temp_dir() . '/m-' . bin2hex(random_bytes(4)) . '.json';
        $mk = fn(array $compat, string $ref) => json_encode(['version' => '1.2.3', 'commit' => str_repeat('a', 40), 'compatibility' => ['connect_api' => $compat],
            'components' => ['agent' => ['reference' => $ref, 'platforms' => ['linux/amd64', 'linux/arm64', 'windows/x']], 'compose' => 'docker-compose.agent.yml'],
            'artifacts' => [['name' => 'a.zip', 'sha256' => str_repeat('b', 64), 'size' => 1]]]);
        $ref = 'ghcr.io/x/agent:1.2.3@sha256:' . str_repeat('c', 64);
        file_put_contents($f, $mk(['min' => 1, 'max' => 2], $ref));
        $d = Support::downloads($f, '');
        $this->assertTrue($d['compatible']);
        $this->assertSame($ref, $d['image']);
        $this->assertSame(['linux/amd64', 'linux/arm64'], $d['platforms']);
        $this->assertSame('docker-compose.agent.yml', $d['compose']);
        file_put_contents($f, $mk(['min' => 1, 'max' => 2], 'ghcr.io/x/agent:latest'));
        $this->assertNull(Support::downloads($f, '')['image'], 'ohne Digest wird keine Image-Referenz angezeigt');
        file_put_contents($f, $mk(['min' => 3, 'max' => 4], $ref));
        $d = Support::downloads($f, 'https://dl.example/rel');
        $this->assertFalse($d['compatible']);
        $this->assertSame([], $d['files'], 'inkompatible Releases bieten keine Dateien an');
        $this->assertNull($d['image']);
        unlink($f);
    }
}
