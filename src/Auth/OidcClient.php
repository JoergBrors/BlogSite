<?php
declare(strict_types=1);

namespace BlogSite\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

/**
 * Microsoft Entra ID, Single-Tenant, Authorization Code Flow mit PKCE (S256), State und Nonce.
 * Client-Authentifizierung per Zertifikat (Client Assertion), kein Client Secret (Setup-ADR, Abschnitt 4).
 * Redirect-URI stammt aus der konfigurierten Basis-URL, nie aus Host-Headern.
 */
final class OidcClient
{
    /** @var array<string,mixed>|null */
    private ?array $meta = null;

    public function __construct(
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $redirectUri,
        private readonly string $certPem,
        private readonly string $keyPem,
        private readonly HttpClient $http,
        private readonly string $authority = 'https://login.microsoftonline.com',
        private readonly int $leeway = 60,
    ) {
    }

    /** @return array{url:string,state:string,nonce:string,verifier:string} */
    /** @param bool $silent prompt=none: keine Oberfläche, nur Neubestätigung einer bestehenden Entra-Anmeldung (liefert aktuelle App Roles) */
    public function startAuthorization(bool $silent = false): array
    {
        $state = self::random(32);
        $nonce = self::random(32);
        $verifier = self::random(48);
        $challenge = self::b64url(hash('sha256', $verifier, true));
        $url = $this->meta()['authorization_endpoint'] . '?' . http_build_query([
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri,
            'response_mode' => 'query',
            'scope' => 'openid profile',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ] + ($silent ? ['prompt' => 'none'] : []), '', '&', PHP_QUERY_RFC3986);
        return ['url' => $url, 'state' => $state, 'nonce' => $nonce, 'verifier' => $verifier];
    }

    /**
     * @param array<string,mixed> $query   $_GET des Callbacks
     * @param array{state:string,nonce:string,verifier:string} $stored  Sitzungswerte aus startAuthorization()
     */
    public function completeAuthorization(array $query, array $stored): Identity
    {
        if (isset($query['error'])) {
            throw new OidcException('Anmeldung abgelehnt');
        }
        $state = $query['state'] ?? null;
        $code = $query['code'] ?? null;
        if (!is_string($state) || !is_string($code) || $code === '' || !hash_equals($stored['state'], $state)) {
            throw new OidcException('Ungültiger State oder Code');
        }
        $response = json_decode($this->http->postForm($this->meta()['token_endpoint'], [
            'grant_type' => 'authorization_code',
            'client_id' => $this->clientId,
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
            'code_verifier' => $stored['verifier'],
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $this->clientAssertion(),
        ]), true);
        $idToken = is_array($response) ? ($response['id_token'] ?? null) : null;
        if (!is_string($idToken)) {
            throw new OidcException('Kein ID-Token erhalten');
        }
        return $this->validateIdToken($idToken, $stored['nonce']);
    }

    public function validateIdToken(string $jwt, string $expectedNonce): Identity
    {
        JWT::$leeway = $this->leeway;
        try {
            $keys = JWK::parseKeySet(json_decode($this->http->get($this->meta()['jwks_uri']), true) ?: [], 'RS256');
            $c = (array) JWT::decode($jwt, $keys); // prüft Signatur (nur RS256-Schlüssel), exp und nbf
        } catch (\Throwable) {
            throw new OidcException('Token-Signatur oder Gültigkeit ungültig');
        }
        $tid = $c['tid'] ?? null;
        $oid = $c['oid'] ?? null;
        $aud = $c['aud'] ?? null;
        if (
            ($c['iss'] ?? null) !== $this->authority . '/' . $this->tenantId . '/v2.0'
            || (is_array($aud) ? !in_array($this->clientId, $aud, true) : $aud !== $this->clientId)
            || $tid !== $this->tenantId                      // fremder Tenant
            || !is_string($oid) || $oid === ''
            || !is_string($c['nonce'] ?? null) || !hash_equals($expectedNonce, $c['nonce']) // Replay
            || !isset($c['exp'])
        ) {
            throw new OidcException('Token-Claims ungültig');
        }
        $claim = is_array($c['roles'] ?? null) ? $c['roles'] : [];
        $roles = Authorization::filterRoles($claim);
        return new Identity($tid, $oid, is_string($c['name'] ?? null) ? $c['name'] : 'Benutzer', $roles, Authorization::unmappedClaims($claim));
    }

    private function clientAssertion(): string
    {
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $this->certPem) ?? '', true);
        if ($der === false || $der === '') {
            throw new OidcException('Zertifikat ungültig');
        }
        $now = time();
        return JWT::encode([
            'iss' => $this->clientId,
            'sub' => $this->clientId,
            'aud' => $this->meta()['token_endpoint'],
            'jti' => bin2hex(random_bytes(16)),
            'nbf' => $now,
            'exp' => $now + 600,
        ], $this->keyPem, 'RS256', null, ['x5t#S256' => self::b64url(hash('sha256', $der, true))]);
    }

    /** @return array<string,string> */
    private function meta(): array
    {
        if ($this->meta === null) {
            $m = json_decode($this->http->get($this->authority . '/' . $this->tenantId . '/v2.0/.well-known/openid-configuration'), true);
            $host = parse_url($this->authority, PHP_URL_HOST);
            foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'issuer'] as $k) {
                if (!is_array($m) || !is_string($m[$k] ?? null) || ($k !== 'issuer' && parse_url($m[$k], PHP_URL_HOST) !== $host)) {
                    throw new OidcException('Discovery-Dokument ungültig');
                }
            }
            if ($m['issuer'] !== $this->authority . '/' . $this->tenantId . '/v2.0') {
                throw new OidcException('Issuer stimmt nicht überein');
            }
            $this->meta = $m;
        }
        return $this->meta;
    }

    private static function random(int $bytes): string
    {
        return self::b64url(random_bytes($bytes));
    }

    private static function b64url(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }
}
