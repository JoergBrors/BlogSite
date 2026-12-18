<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Admin\{CertFiles, CertManager};
use BlogSite\Setup\ConfigWriter;
use PHPUnit\Framework\TestCase;

final class CertManagerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/certmgr-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir . '/certs/*') ?: [], glob($this->dir . '/*') ?: []) as $f) {
            @unlink($f);
        }
        @rmdir($this->dir . '/certs');
        @rmdir($this->dir);
    }

    private function mgr(): array
    {
        $w = new ConfigWriter($this->dir . '/.env');
        return [new CertManager($w, $this->dir, '/nonexistent-public', getenv('OPENSSL_CONF') ?: null), $w];
    }

    public function testFirstCertificateIsActiveAndPrivateKeyIsProtected(): void
    {
        [$m, $w] = $this->mgr();
        $r = $m->generate('mail', 30);
        self::assertTrue($r['activated']);
        $c = $w->read();
        self::assertFileExists($c['MAIL_CERT_PATH']);
        self::assertFileExists($c['MAIL_KEY_PATH']);
        self::assertSame($r['thumbprint'], CertFiles::publicInfo($c['MAIL_CERT_PATH'])['sha1']);
        self::assertNull(CertFiles::publicInfo($c['MAIL_KEY_PATH'])); // Schlüssel nie auslieferbar
        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame(0600, fileperms($c['MAIL_KEY_PATH']) & 0777);
        }
    }

    public function testRenewalWaitsForActivationAndSwitchesThumbprintForEntra(): void
    {
        [$m, $w] = $this->mgr();
        $first = $m->generate('entra', 30);
        $old = $w->read();
        self::assertSame($first['thumbprint'], $old['ENTRA_CERT_THUMBPRINT']);
        $second = $m->generate('entra', 30);
        self::assertFalse($second['activated']);
        $c = $w->read();
        self::assertSame($old['ENTRA_CERT_PATH'], $c['ENTRA_CERT_PATH']); // alt bleibt aktiv
        self::assertSame($first['thumbprint'], $c['ENTRA_CERT_THUMBPRINT']);
        self::assertNotSame('', $c['ENTRA_CERT_PATH_NEXT']);
        $m->activate('entra');
        $c = $w->read();
        self::assertSame($second['thumbprint'], $c['ENTRA_CERT_THUMBPRINT']);
        self::assertSame('', $c['ENTRA_CERT_PATH_NEXT']);
        self::assertCount(2, glob($this->dir . '/certs/*.key') ?: []); // alt + neu vorhanden
        self::assertSame(3, $m->cleanup('entra'));                              // alte .crt/.key/.cer weg
        self::assertFileExists($c['ENTRA_CERT_PATH']);
        self::assertFileExists($c['ENTRA_KEY_PATH']);
    }

    public function testActivateWithoutNextAndUnknownNameAreRejected(): void
    {
        [$m] = $this->mgr();
        $this->expectException(\InvalidArgumentException::class);
        $m->activate('mail');
    }

    public function testUnknownCertificateNameIsRejected(): void
    {
        [$m] = $this->mgr();
        $this->expectException(\InvalidArgumentException::class);
        $m->generate('../x');
    }
}
