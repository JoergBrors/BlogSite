<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Security\RateLimiter;
use PHPUnit\Framework\TestCase;

final class ClientIpTest extends TestCase
{
    public function testDirectPublicConnectionIgnoresHeaders(): void
    {
        $this->assertSame('203.0.113.9', RateLimiter::clientIp(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.2']));
    }

    public function testTunnelOrPrivateProxyUsesForwardedAddress(): void
    {
        $this->assertSame('198.51.100.2', RateLimiter::clientIp(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.2', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1']));
        $this->assertSame('198.51.100.7', RateLimiter::clientIp(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => 'gefaelscht, 198.51.100.7']));
        $this->assertSame('::1', RateLimiter::clientIp(['REMOTE_ADDR' => '::1']), 'ohne Kopfzeile bleibt die Verbindungsadresse');
        $this->assertSame('127.0.0.1', RateLimiter::clientIp(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'kein-ip']));
    }
}
