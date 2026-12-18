<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Setup\{CertificateGenerator, ConfigGuard};
use PHPUnit\Framework\TestCase;

final class ConfigGuardTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cfgguard-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/certs', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir . '/certs/{*,.htaccess}', GLOB_BRACE) ?: [], glob($this->dir . '/{*,.htaccess}', GLOB_BRACE) ?: []) as $f) {
            is_file($f) && unlink($f);
        }
        @rmdir($this->dir . '/certs');
        @rmdir($this->dir);
    }

    public function testEnsureCreatesAndRepairsDenyFiles(): void
    {
        self::assertSame(['config' => true, 'certs' => true], ConfigGuard::ensure($this->dir));
        file_put_contents($this->dir . '/certs/.htaccess', '# leer');
        self::assertTrue(ConfigGuard::ensure($this->dir)['certs']);
        self::assertStringContainsString('Require all denied', (string) file_get_contents($this->dir . '/certs/.htaccess'));
    }

    public function testStoringACertificateAlsoProtectsTheFolders(): void
    {
        $g = new CertificateGenerator();
        $g->store($g->generate('T', 30, 2048, getenv('OPENSSL_CONF') ?: null), $this->dir . '/certs', '/nonexistent');
        self::assertFileExists($this->dir . '/.htaccess');
        self::assertFileExists($this->dir . '/certs/.htaccess');
    }

    public function testRepoTemplateMatchesGuardContent(): void
    {
        self::assertSame(ConfigGuard::CONTENT, (string) file_get_contents(dirname(__DIR__, 2) . '/tools/deny.htaccess'));
    }
}
