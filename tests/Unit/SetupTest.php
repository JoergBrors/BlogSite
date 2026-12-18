<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Auth\SessionPolicy;
use BlogSite\Setup\{BootstrapToken, CertificateGenerator, SystemCheck};
use PHPUnit\Framework\TestCase;

final class SetupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blogsite-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    public function testBootstrapTokenStoresOnlyHash(): void
    {
        $b = new BootstrapToken($this->dir . '/b.json');
        $t = $b->issue(60, 1000);
        $this->assertStringNotContainsString($t, (string) file_get_contents($this->dir . '/b.json'));
        $this->assertTrue($b->verify($t, 1030));
    }

    public function testBootstrapTokenRejectsWrongExpiredAndInvalidated(): void
    {
        $b = new BootstrapToken($this->dir . '/b.json');
        $t = $b->issue(60, 1000);
        $this->assertFalse($b->verify('falsch', 1010));
        $this->assertFalse($b->verify('', 1010));
        $this->assertFalse($b->verify($t, 1061), 'abgelaufen');
        $b->invalidate();
        $this->assertFalse($b->verify($t, 1010), 'nach Abschluss ungültig');
    }

    public function testCertificateGenerationAndSafeStorage(): void
    {
        $conf = getenv('OPENSSL_CONF') ?: null;
        $g = new CertificateGenerator();
        $c = $g->generate('blogsite-test', 365, 3072, $conf);
        $this->assertSame(3072, openssl_pkey_get_details(openssl_pkey_get_private($c['keyPem']))['bits']);
        $this->assertSame(40, strlen($c['thumbprintSha1']));
        $this->assertGreaterThan(time() + 360 * 86400, $c['validTo']);
        $g->store($c, $this->dir . '/cert', $this->dir . '/public');
        $this->assertFileExists($this->dir . '/cert/blogsite-entra.key');
        $this->assertSame($c['der'], file_get_contents($this->dir . '/cert/blogsite-entra.cer'));
        $this->assertStringNotContainsString('PRIVATE KEY', (string) file_get_contents($this->dir . '/cert/blogsite-entra.crt'));
        $this->assertStringNotContainsString('PRIVATE KEY', (string) file_get_contents($this->dir . '/cert/blogsite-entra.cer'));
    }

    public function testCertificateStoreRefusesWebroot(): void
    {
        $this->expectException(\RuntimeException::class);
        (new CertificateGenerator())->store(['keyPem' => 'k', 'certPem' => 'c', 'der' => 'd'], $this->dir . '/public/x', $this->dir);
    }

    public function testPathsResolveNonexistentAndTraversal(): void
    {
        $this->assertTrue(\BlogSite\Setup\Paths::isInside($this->dir . '/public/neu/tief', $this->dir . '/public'));
        $this->assertTrue(\BlogSite\Setup\Paths::isInside($this->dir . '/public/../public/x', $this->dir . '/public'));
        $this->assertFalse(\BlogSite\Setup\Paths::isInside($this->dir . '/public/../config', $this->dir . '/public'));
        $this->assertFalse(\BlogSite\Setup\Paths::isInside($this->dir . '/publicfoo', $this->dir . '/public'));
    }

    public function testSystemCheckBlocksOnErrorsAndMarksManualItems(): void
    {
        $r = (new SystemCheck())->run($this->dir, $this->dir . '/nope', false);
        $ids = array_column($r, 'state', 'id');
        $this->assertSame('error', $ids['https']);
        $this->assertSame('unchecked', $ids['cron']);
        $this->assertTrue(SystemCheck::blocks($r));
    }

    public function testSessionPolicy(): void
    {
        $p = new SessionPolicy(100, 1000);
        $this->assertFalse($p->expired(0, 50, 100));
        $this->assertTrue($p->expired(0, 0, 101), 'Leerlauf');
        $this->assertTrue($p->expired(0, 1000, 1001), 'absolute Laufzeit, Rollenentzug wirkt spätestens dann');
    }
}
