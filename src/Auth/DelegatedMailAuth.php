<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/**
 * OAuth-Anmeldung (Authorization Code + PKCE S256, Client-Authentifizierung per Zertifikat) für den Mailversand im Namen des angemeldeten
 * Benutzers (delegiert, Microsoft Graph Mail.Send). Liefert ein Refresh-Token; Zugriffstoken und Refresh-Token werden nie angezeigt oder geloggt.
 */
final class DelegatedMailAuth
{
    public const SCOPE = 'offline_access openid profile https://graph.microsoft.com/Mail.Send';

    public function __construct(
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $redirectUri,
        private readonly string $certPem,
        private readonly string $keyPem,
        private readonly HttpClient $http,
        private readonly string $authority = 'https://login.microsoftonline.com',
    ) {
    }

    /** @return array{url:string,state:string,verifier:string} */
    public function start(): array
    {
        $state = bin2hex(random_bytes(24));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $url = "{$this->authority}/{$this->tenantId}/oauth2/v2.0/authorize?" . http_build_query([
            'client_id' => $this->clientId, 'response_type' => 'code', 'redirect_uri' => $this->redirectUri, 'response_mode' => 'query',
            'scope' => self::SCOPE, 'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
        return ['url' => $url, 'state' => $state, 'verifier' => $verifier];
    }

    /**
     * @param array<string,mixed> $query $_GET des Callbacks @param array{state:string,verifier:string} $stored Sitzungswerte aus start()
     * @return array{refresh_token:string,access_token:string,expires_in:int,account:string}
     * @throws OidcException
     */
    public function complete(array $query, array $stored): array
    {
        if (isset($query['error'])) {
            throw new OidcException('Anmeldung abgelehnt oder abgebrochen');
        }
        $code = $query['code'] ?? null;
        $state = $query['state'] ?? null;
        if (!is_string($code) || $code === '' || !is_string($state) || !hash_equals($stored['state'], $state)) {
            throw new OidcException('Ungültiger State oder Code');
        }
        $r = $this->post(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->redirectUri, 'code_verifier' => $stored['verifier'], 'scope' => self::SCOPE]);
        if (!is_string($r['refresh_token'] ?? null) || $r['refresh_token'] === '') {
            throw new OidcException('Kein Refresh-Token erhalten (Berechtigung offline_access/Mail.Send in der App prüfen)');
        }
        return ['refresh_token' => $r['refresh_token'], 'access_token' => (string) $r['access_token'], 'expires_in' => (int) ($r['expires_in'] ?? 300), 'account' => self::account((string) ($r['id_token'] ?? ''))];
    }

    /** @return array{access_token:string,refresh_token:?string,expires_in:int} @throws OidcException */
    public function refresh(string $refreshToken): array
    {
        $r = $this->post(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'scope' => self::SCOPE]);
        return ['access_token' => (string) $r['access_token'], 'refresh_token' => is_string($r['refresh_token'] ?? null) ? $r['refresh_token'] : null, 'expires_in' => (int) ($r['expires_in'] ?? 300)];
    }

    /** @param array<string,string> $form @return array<string,mixed> */
    private function post(array $form): array
    {
        $endpoint = "{$this->authority}/{$this->tenantId}/oauth2/v2.0/token";
        $r = json_decode($this->http->postForm($endpoint, $form + [
            'client_id' => $this->clientId,
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => ClientAssertion::build($this->clientId, $endpoint, $this->certPem, $this->keyPem),
        ]), true);
        if (!is_array($r) || !is_string($r['access_token'] ?? null) || ($r['token_type'] ?? '') !== 'Bearer') {
            throw new OidcException('Kein Zugriffstoken erhalten');
        }
        return $r;
    }

    /** Nur zur Anzeige (Konto-Name); das ID-Token stammt direkt vom Token-Endpunkt über TLS und wird nicht für Entscheidungen verwendet. */
    private static function account(string $idToken): string
    {
        $p = explode('.', $idToken);
        $c = count($p) === 3 ? json_decode((string) base64_decode(strtr($p[1], '-_', '+/'), true), true) : null;
        $u = is_array($c) ? (string) ($c['preferred_username'] ?? $c['email'] ?? '') : '';
        return preg_match('/^[^\s<>"\x00-\x1f]{1,120}$/', $u) === 1 ? $u : '';
    }
}
