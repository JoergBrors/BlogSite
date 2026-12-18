<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Setup\{SecurityCheck, SystemCheck};
use PHPUnit\Framework\TestCase;

final class SecurityCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/bs-sec-' . bin2hex(random_bytes(3));
        mkdir($this->dir . '/config/certs', 0700, true);
        mkdir($this->dir . '/public', 0700, true);
        file_put_contents($this->dir . '/config/certs/k.key', 'key');
        file_put_contents($this->dir . '/config/certs/c.crt', 'crt');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function good(): array
    {
        return ['APP_SECRET' => str_repeat('a', 40), 'APP_URL' => 'https://blog.example.de', 'ENTRA_TENANT_ID' => 't', 'ENTRA_CLIENT_ID' => 'c',
            'ENTRA_CERT_PATH' => $this->dir . '/config/certs/c.crt', 'ENTRA_KEY_PATH' => $this->dir . '/config/certs/k.key', 'AGE_RECIPIENT' => 'age1x'];
    }

    private function states(array $cfg): array
    {
        $r = (new SecurityCheck())->run($cfg, $this->dir . '/config', $this->dir . '/public', null, true);
        return array_column($r, 'state', 'id');
    }

    public function testGoodConfigHasNoConfigErrors(): void
    {
        $s = $this->states($this->good());
        foreach (['secret', 'https', 'entra', 'age', 'key-outside', 'config-outside', 'no-age-private'] as $id) {
            $this->assertSame('ok', $s[$id], $id);
        }
        $this->assertSame('error', $s['db-grants'], 'ohne DB-Verbindung blockiert');
    }

    public function testDetectsPrivateAgeKeyOnServer(): void
    {
        file_put_contents($this->dir . '/config/notes.txt', "AGE-SECRET-KEY-1ABC");
        $this->assertSame('error', $this->states($this->good())['no-age-private']);
    }

    public function testDetectsKeyInsideWebrootAndWeakConfig(): void
    {
        $cfg = $this->good();
        file_put_contents($this->dir . '/public/k.key', 'key');
        $cfg['ENTRA_KEY_PATH'] = $this->dir . '/public/k.key';
        $cfg['APP_SECRET'] = 'kurz';
        $cfg['APP_URL'] = 'http://blog.example.de';
        unset($cfg['AGE_RECIPIENT']);
        $s = $this->states($cfg);
        foreach (['key-outside', 'secret', 'https', 'age'] as $id) {
            $this->assertSame('error', $s[$id], $id);
        }
        $this->assertTrue(SystemCheck::blocks((new SecurityCheck())->run($cfg, $this->dir . '/config', $this->dir . '/public', null, true)));
    }

    public function testLoopbackHttpIsOnlyAWarning(): void
    {
        $cfg = $this->good();
        $cfg['APP_URL'] = 'http://127.0.0.1:8765';
        $this->assertSame('warn', $this->states($cfg)['https']);
    }

    public function testDatenbankRechteWerdenZeileFuerZeileBewertet(): void
    {
        // Standard von MariaDB für einen Benutzer mit eigener Datenbank: in Ordnung
        $this->assertSame([], SecurityCheck::adminGrants([
            "GRANT USAGE ON *.* TO `blogsite`@`%` IDENTIFIED BY PASSWORD '*ABC'",
            'GRANT ALL PRIVILEGES ON `blogsite`.* TO `blogsite`@`%`',
        ]));
        $this->assertSame([], SecurityCheck::adminGrants(['GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON `blogsite`.* TO `u`@`%`']));
        // zu weitreichend
        foreach ([
            'GRANT ALL PRIVILEGES ON *.* TO `root`@`%` WITH GRANT OPTION',
            'GRANT SUPER ON *.* TO `u`@`%`',
            'GRANT FILE, SELECT ON *.* TO `u`@`%`',
            'GRANT ALL PRIVILEGES ON `%`.* TO `u`@`%`',
            'GRANT SELECT ON `blogsite`.* TO `u`@`%` WITH GRANT OPTION',
            'GRANT CREATE USER ON *.* TO `u`@`%`',
        ] as $g) {
            $this->assertSame([$g], SecurityCheck::adminGrants(['GRANT USAGE ON *.* TO `u`@`%`', $g]), $g);
        }
        $this->assertCount(1, SecurityCheck::adminGrants(['seltsames Format']));
    }
}
