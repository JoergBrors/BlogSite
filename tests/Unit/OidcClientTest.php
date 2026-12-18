<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Auth\{Authorization as A, HttpClient, OidcClient, OidcException};
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;

/** Simulierter Identity Provider mit eigenen Test-Schlüsseln (keine echten Zugangsdaten, SEC-T15). */
class FakeIdp implements HttpClient
{
    public array $posted = [];
    public function __construct(public string $tenant, public string $jwks, public string $idToken = '')
    {
    }
    public function get(string $url): string
    {
        $base = "https://login.microsoftonline.com/{$this->tenant}";
        if (str_ends_with($url, '/.well-known/openid-configuration')) {
            return json_encode(['issuer' => "$base/v2.0", 'authorization_endpoint' => "$base/oauth2/v2.0/authorize", 'token_endpoint' => "$base/oauth2/v2.0/token", 'jwks_uri' => "$base/discovery/v2.0/keys"]);
        }
        return $this->jwks;
    }
    public function postForm(string $url, array $form): string
    {
        $this->posted = $form;
        return json_encode(['id_token' => $this->idToken]);
    }
}

final class OidcClientTest extends TestCase
{
    private const TID = '11111111-1111-1111-1111-111111111111';
    private const CID = '22222222-2222-2222-2222-222222222222';
    private const REDIR = 'https://blog.example.test/auth/callback';
    private $idpKey;
    private string $idpPriv;
    private string $jwks;
    private string $certPem;
    private string $clientKeyPem;

    protected function setUp(): void
    {
        $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $this->idpKey = openssl_pkey_new($opts);
        openssl_pkey_export($this->idpKey, $priv);
        $this->idpPriv = $priv;
        $d = openssl_pkey_get_details($this->idpKey)['rsa'];
        $b = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $this->jwks = json_encode(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b($d['n']), 'e' => $b($d['e'])]]]);
        $ck = openssl_pkey_new($opts);
        $csr = openssl_csr_new(['commonName' => 'blogsite-test'], $ck);
        $x = openssl_csr_sign($csr, null, $ck, 30);
        openssl_x509_export($x, $cert);
        openssl_pkey_export($ck, $ckPem);
        $this->certPem = $cert;
        $this->clientKeyPem = $ckPem;
    }

    /** @param array<string,mixed> $over */
    private function token(array $over = [], ?string $signWith = null): string
    {
        $claims = array_replace([
            'iss' => 'https://login.microsoftonline.com/' . self::TID . '/v2.0',
            'aud' => self::CID, 'tid' => self::TID, 'oid' => 'oid-123', 'name' => 'Test Person',
            'nonce' => 'N', 'iat' => time(), 'nbf' => time(), 'exp' => time() + 600,
            'roles' => ['BlogSite.Author', 'Fremd.Rolle'],
        ], $over);
        return JWT::encode($claims, $signWith ?? $this->idpPriv, 'RS256', 'k1');
    }

    private function client(FakeIdp $idp): OidcClient
    {
        return new OidcClient(self::TID, self::CID, self::REDIR, $this->certPem, $this->clientKeyPem, $idp);
    }

    private function stored(): array
    {
        return ['state' => 'S', 'nonce' => 'N', 'verifier' => 'V'];
    }

    public function testAuthorizationUrlHasPkceStateNonceAndExactRedirect(): void
    {
        $r = $this->client(new FakeIdp(self::TID, $this->jwks))->startAuthorization();
        parse_str(parse_url($r['url'], PHP_URL_QUERY), $q);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame(self::REDIR, $q['redirect_uri']);
        $this->assertSame($r['state'], $q['state']);
        $this->assertSame($r['nonce'], $q['nonce']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $r['verifier'], true)), '+/', '-_'), '='), $q['code_challenge']);
    }

    public function testValidLoginYieldsIdentityWithKnownRolesOnly(): void
    {
        $idp = new FakeIdp(self::TID, $this->jwks, $this->token());
        $id = $this->client($idp)->completeAuthorization(['state' => 'S', 'code' => 'c'], $this->stored());
        $this->assertSame('oid-123', $id->oid);
        $this->assertSame([A::AUTHOR], $id->roles);
        $this->assertArrayNotHasKey('client_secret', $idp->posted);
        $this->assertSame('V', $idp->posted['code_verifier']);
    }

    public function testClientAssertionIsSignedWithCertificateKeyAndCarriesThumbprint(): void
    {
        $idp = new FakeIdp(self::TID, $this->jwks, $this->token());
        $this->client($idp)->completeAuthorization(['state' => 'S', 'code' => 'c'], $this->stored());
        $jwt = $idp->posted['client_assertion'];
        [$h] = explode('.', $jwt);
        $header = json_decode(base64_decode(strtr($h, '-_', '+/')), true);
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $this->certPem));
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $der, true)), '+/', '-_'), '='), $header['x5t#S256']);
        $pub = openssl_pkey_get_details(openssl_pkey_get_public($this->certPem))['key'];
        $claims = (array) JWT::decode($jwt, new \Firebase\JWT\Key($pub, 'RS256'));
        $this->assertSame(self::CID, $claims['iss']);
        $this->assertSame(self::CID, $claims['sub']);
    }

    public static function badTokens(): iterable
    {
        yield 'falscher Tenant (tid)' => [['tid' => '99999999-9999-9999-9999-999999999999']];
        yield 'falscher Issuer' => [['iss' => 'https://login.microsoftonline.com/other/v2.0']];
        yield 'falsche Audience' => [['aud' => 'anderer-client']];
        yield 'Nonce-Replay' => [['nonce' => 'ALT']];
        yield 'abgelaufen' => [['exp' => time() - 3600, 'nbf' => time() - 7200]];
        yield 'ohne oid' => [['oid' => '']];
        yield 'noch nicht gültig' => [['nbf' => time() + 3600, 'exp' => time() + 7200]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badTokens')]
    public function testRejectsInvalidTokens(array $over): void
    {
        $idp = new FakeIdp(self::TID, $this->jwks, $this->token($over));
        $this->expectException(OidcException::class);
        $this->client($idp)->completeAuthorization(['state' => 'S', 'code' => 'c'], $this->stored());
    }

    public function testRejectsForgedSignature(): void
    {
        $other = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($other, $pem);
        $idp = new FakeIdp(self::TID, $this->jwks, $this->token([], $pem));
        $this->expectException(OidcException::class);
        $this->client($idp)->completeAuthorization(['state' => 'S', 'code' => 'c'], $this->stored());
    }

    public function testRejectsAlgNone(): void
    {
        $h = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=');
        $p = rtrim(strtr(base64_encode(json_encode(['iss' => 'https://login.microsoftonline.com/' . self::TID . '/v2.0', 'aud' => self::CID, 'tid' => self::TID, 'oid' => 'x', 'nonce' => 'N', 'exp' => time() + 600])), '+/', '-_'), '=');
        $idp = new FakeIdp(self::TID, $this->jwks, "$h.$p.");
        $this->expectException(OidcException::class);
        $this->client($idp)->completeAuthorization(['state' => 'S', 'code' => 'c'], $this->stored());
    }

    public function testRejectsWrongStateAndErrorResponse(): void
    {
        $c = $this->client(new FakeIdp(self::TID, $this->jwks, $this->token()));
        foreach ([['state' => 'X', 'code' => 'c'], ['code' => 'c'], ['state' => 'S'], ['error' => 'access_denied', 'state' => 'S']] as $q) {
            try {
                $c->completeAuthorization($q, $this->stored());
                $this->fail('erwartet: Ablehnung');
            } catch (OidcException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsDiscoveryWithForeignHost(): void
    {
        $evil = new class(self::TID, $this->jwks) extends FakeIdp {
            public function get(string $url): string
            {
                return str_ends_with($url, 'openid-configuration')
                    ? json_encode(['issuer' => 'https://login.microsoftonline.com/' . '11111111-1111-1111-1111-111111111111' . '/v2.0', 'authorization_endpoint' => 'https://evil.example/a', 'token_endpoint' => 'https://evil.example/t', 'jwks_uri' => 'https://evil.example/k'])
                    : parent::get($url);
            }
        };
        $this->expectException(OidcException::class);
        $this->client($evil)->startAuthorization();
    }

    public function testSilentAuthorizationAddsPromptNoneOnlyWhenRequested(): void
    {
        $c = $this->client(new FakeIdp(self::TID, $this->jwks));
        parse_str(parse_url($c->startAuthorization()['url'], PHP_URL_QUERY), $normal);
        parse_str(parse_url($c->startAuthorization(true)['url'], PHP_URL_QUERY), $silent);
        $this->assertArrayNotHasKey('prompt', $normal);
        $this->assertSame('none', $silent['prompt']);
        $this->assertSame('S256', $silent['code_challenge_method'], 'PKCE, State und Nonce gelten auch still');
    }
}
