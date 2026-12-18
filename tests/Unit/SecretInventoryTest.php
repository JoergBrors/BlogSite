<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Security\SecretInventory;
use BlogSite\Setup\CertificateGenerator;
use PHPUnit\Framework\TestCase;

final class SecretInventoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/secinv-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function cert(string $name, int $days): array
    {
        $c = (new CertificateGenerator())->generate('t', $days, 2048, getenv('OPENSSL_CONF') ?: null);
        file_put_contents("{$this->dir}/$name.crt", $c['certPem']);
        file_put_contents("{$this->dir}/$name.key", $c['keyPem']);
        @chmod("{$this->dir}/$name.key", 0600);
        return ["{$this->dir}/$name.crt", "{$this->dir}/$name.key"];
    }

    private function inv(array $env, int $plusDays = 0, string $web = '/nonexistent/public'): array
    {
        $now = new \DateTimeImmutable('now +' . $plusDays . ' days', new \DateTimeZone('UTC'));
        $r = (new SecretInventory(static fn(string $k) => $env[$k] ?? null, $web, static fn() => $now))->check();
        return array_column($r, null, 'name');
    }

    public function testExpiryStagesWithoutLeakingSecrets(): void
    {
        [$c, $k] = $this->cert('a', 100);
        $env = ['ENTRA_CERT_PATH' => $c, 'ENTRA_KEY_PATH' => $k, 'APP_SECRET' => str_repeat('s', 40), 'DB_PASS' => 'GEHEIM-PASSWORT-1234'];
        $this->assertSame('ok', $this->inv($env)['Entra-Anmeldezertifikat']['status']);
        $this->assertSame('warn', $this->inv($env, 60)['Entra-Anmeldezertifikat']['status']);
        $this->assertSame('critical', $this->inv($env, 90)['Entra-Anmeldezertifikat']['status']);
        $exp = $this->inv($env, 120)['Entra-Anmeldezertifikat'];
        $this->assertSame('critical', $exp['status']);
        $this->assertStringContainsString('abgelaufen', $exp['detail']);
        $this->assertIsInt($this->inv($env)['Entra-Anmeldezertifikat']['ref']);
        $all = json_encode($this->inv($env));
        $this->assertStringNotContainsString('GEHEIM-PASSWORT', (string) $all);
        $this->assertStringNotContainsString(str_repeat('s', 40), (string) $all);
        $this->assertStringNotContainsString('PRIVATE KEY', (string) $all);
    }

    public function testMismatchMissingWebrootAndWeakSecrets(): void
    {
        [$c1] = $this->cert('a', 100);
        [, $k2] = $this->cert('b', 100);
        $this->assertSame('error', $this->inv(['ENTRA_CERT_PATH' => $c1, 'ENTRA_KEY_PATH' => $k2])['Entra-Anmeldezertifikat']['status'], 'Schlüssel passt nicht zum Zertifikat');
        $this->assertSame('missing', $this->inv(['ENTRA_CERT_PATH' => $this->dir . '/fehlt.crt', 'ENTRA_KEY_PATH' => $this->dir . '/fehlt.key'])['Entra-Anmeldezertifikat']['status']);
        $this->assertSame('missing', $this->inv([])['Entra-Anmeldezertifikat']['status']);
        $this->assertSame('ok', $this->inv([])['Mail-Versandzertifikat']['status'], 'Mail-Zertifikat ist optional');
        $this->assertSame('error', $this->inv(['ENTRA_CERT_PATH' => $c1, 'ENTRA_KEY_PATH' => $this->dir . '/a.key'], 0, $this->dir)['Entra-Anmeldezertifikat']['status'], 'im Webroot');
        $r = $this->inv(['APP_SECRET' => 'kurz', 'DB_PASS' => 'x']);
        $this->assertSame(['error', 'warn'], [$r['APP_SECRET']['status'], $r['Datenbankpasswort']['status']]);
    }
}
