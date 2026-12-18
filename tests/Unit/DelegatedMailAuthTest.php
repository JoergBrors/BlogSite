<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Agents\GraphMailer;
use BlogSite\Auth\{DelegatedMailAuth, DelegatedTokens, HttpClient, OidcException};
use BlogSite\Setup\CertificateGenerator;
use PHPUnit\Framework\TestCase;

final class DelegatedMailAuthTest extends TestCase
{
    private static array $pems;

    public static function setUpBeforeClass(): void
    {
        $c = (new CertificateGenerator())->generate('T', 30, 2048, getenv('OPENSSL_CONF') ?: null);
        self::$pems = [$c['certPem'], $c['keyPem']];
    }

    private function http(array &$calls, array $replies): HttpClient
    {
        return new class($calls, $replies) implements HttpClient {
            public function __construct(private array &$calls, private array $replies) {}
            public function get(string $url): string { return '{}'; }
            public function postForm(string $url, array $form): string { $this->calls[] = $form; return json_encode(array_shift($this->replies)); }
        };
    }

    private function auth(HttpClient $h): DelegatedMailAuth
    {
        return new DelegatedMailAuth('tenant-1', 'client-1', 'https://brors.org/admin/oauth/mail/callback', self::$pems[0], self::$pems[1], $h);
    }

    private static function idToken(string $upn): string
    {
        return 'x.' . rtrim(strtr(base64_encode(json_encode(['preferred_username' => $upn])), '+/', '-_'), '=') . '.y';
    }

    public function testAuthorizationUrlUsesPkceStateAndMailScopeOnly(): void
    {
        $calls = [];
        $s = $this->auth($this->http($calls, []))->start();
        parse_str((string) parse_url($s['url'], PHP_URL_QUERY), $q);
        self::assertSame('S256', $q['code_challenge_method']);
        self::assertSame(rtrim(strtr(base64_encode(hash('sha256', $s['verifier'], true)), '+/', '-_'), '='), $q['code_challenge']);
        self::assertSame($s['state'], $q['state']);
        self::assertSame('https://brors.org/admin/oauth/mail/callback', $q['redirect_uri']);
        self::assertStringContainsString('offline_access', $q['scope']);
        self::assertStringContainsString('Mail.Send', $q['scope']);
        self::assertStringNotContainsString('Mail.ReadWrite', $q['scope']);
        self::assertStringStartsWith('https://login.microsoftonline.com/tenant-1/oauth2/v2.0/authorize?', $s['url']);
    }

    public function testCompleteChecksStateAndReturnsRefreshTokenAndAccount(): void
    {
        $calls = [];
        $a = $this->auth($this->http($calls, [['access_token' => 'AT', 'token_type' => 'Bearer', 'expires_in' => 3600, 'refresh_token' => 'RT-1', 'id_token' => self::idToken('blogsite@brors.org')]]));
        $r = $a->complete(['code' => 'C', 'state' => 'S'], ['state' => 'S', 'verifier' => 'V']);
        self::assertSame('RT-1', $r['refresh_token']);
        self::assertSame('blogsite@brors.org', $r['account']);
        self::assertSame('V', $calls[0]['code_verifier']);
        self::assertSame('urn:ietf:params:oauth:client-assertion-type:jwt-bearer', $calls[0]['client_assertion_type']); // Zertifikat statt Secret
        self::assertArrayNotHasKey('client_secret', $calls[0]);
    }

    public function testWrongStateAndMissingRefreshTokenAreRejected(): void
    {
        $calls = [];
        $a = $this->auth($this->http($calls, [['access_token' => 'AT', 'token_type' => 'Bearer']]));
        foreach ([['code' => 'C', 'state' => 'X'], ['error' => 'access_denied'], ['state' => 'S']] as $q) {
            try {
                $a->complete($q, ['state' => 'S', 'verifier' => 'V']);
                self::fail('hätte abgelehnt werden müssen');
            } catch (OidcException) {
                self::assertTrue(true);
            }
        }
        self::assertSame([], $calls, 'bei falschem State darf kein Token-Aufruf stattfinden');
        $this->expectException(OidcException::class);
        $a->complete(['code' => 'C', 'state' => 'S'], ['state' => 'S', 'verifier' => 'V']); // Antwort ohne refresh_token
    }

    public function testRotatedRefreshTokenIsPersistedAndAccessTokenCached(): void
    {
        $calls = [];
        $a = $this->auth($this->http($calls, [['access_token' => 'AT1', 'token_type' => 'Bearer', 'expires_in' => 3600, 'refresh_token' => 'RT-2']]));
        $stored = 'RT-1';
        $t = new DelegatedTokens($a, fn() => $stored, function (string $n) use (&$stored) { $stored = $n; });
        self::assertSame('AT1', $t->token('x'));
        self::assertSame('RT-2', $stored);
        self::assertSame('AT1', $t->token('x'));
        self::assertCount(1, $calls, 'zweiter Aufruf nutzt den Zwischenspeicher');
        self::assertSame('RT-1', $calls[0]['refresh_token']);
    }

    public function testNoStoredTokenGivesClearError(): void
    {
        $calls = [];
        $t = new DelegatedTokens($this->auth($this->http($calls, [])), fn() => '', fn() => null);
        $this->expectException(OidcException::class);
        $this->expectExceptionMessageMatches('/Refresh-Token/');
        $t->token('x');
    }

    public function testGraphMailerCanSendAsSignedInUserViaMe(): void
    {
        $calls = [];
        $a = $this->auth($this->http($calls, [['access_token' => 'AT', 'token_type' => 'Bearer', 'expires_in' => 3600]]));
        $urls = [];
        $m = new GraphMailer(new DelegatedTokens($a, fn() => 'RT', fn() => null), function (string $url, string $b, string $j) use (&$urls): int { $urls[] = $url; return 202; }, 'https://graph.microsoft.com/v1.0', true);
        self::assertTrue($m->send(['a@example.org'], 'blogsite@brors.org', 's', 'b'));
        self::assertSame(['https://graph.microsoft.com/v1.0/me/sendMail'], $urls);
    }
}
