<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Admin\CertFiles;
use BlogSite\Setup\CertificateGenerator;
use PHPUnit\Framework\TestCase;

final class CertFilesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/certfiles-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $g = new CertificateGenerator();
        $c = $g->generate('Test', 30, 2048, getenv('OPENSSL_CONF') ?: null);
        file_put_contents("$this->dir/a.crt", $c['certPem']);
        file_put_contents("$this->dir/a.key", $c['keyPem']);
        file_put_contents("$this->dir/both.pem", $c['certPem'] . $c['keyPem']);
        file_put_contents("$this->dir/a.cer", $c['der']);
        file_put_contents("$this->dir/junk.crt", 'kein zertifikat');
        $this->sha = $c['thumbprintSha1'];
    }

    private string $sha = '';

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testPublicCertificateIsReadFromPemAndDer(): void
    {
        foreach (['a.crt', 'a.cer'] as $f) {
            $i = CertFiles::publicInfo("$this->dir/$f");
            self::assertNotNull($i, $f);
            self::assertSame($this->sha, $i['sha1']);
            self::assertStringNotContainsString('PRIVATE', $i['der']);
        }
    }

    public function testPrivateKeyAndGarbageAreNeverServed(): void
    {
        self::assertNull(CertFiles::publicInfo("$this->dir/a.key"));
        self::assertNull(CertFiles::publicInfo("$this->dir/both.pem")); // Zertifikat + Schlüssel in einer Datei: abgelehnt
        self::assertNull(CertFiles::publicInfo("$this->dir/junk.crt"));
        self::assertNull(CertFiles::publicInfo("$this->dir/gibt-es-nicht"));
        self::assertNull(CertFiles::publicInfo(''));
    }

    public function testRelativePathsResolveFromRoot(): void
    {
        self::assertSame('/srv/site/config/certs/a.crt', CertFiles::absolute('config/certs/a.crt', '/srv/site/'));
        self::assertSame('/etc/x.crt', CertFiles::absolute('/etc/x.crt', '/srv/site'));
        self::assertSame('C:\\x\\a.crt', CertFiles::absolute('C:\\x\\a.crt', '/srv/site'));
    }
}
