<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/**
 * Anwendungstoken (Client-Credentials) für Maschinen-Zugriffe der Web-App selbst, z. B. E-Mail-Versand.
 * Zertifikat statt Secret, Token nur im Speicher dieses Prozesses (nie auf Platte, nie in Logs).
 */
final class AppTokenProvider implements TokenSource
{
    /** @var array<string,array{token:string,until:int}> */
    private array $cache = [];

    public function __construct(
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $certPem,
        private readonly string $keyPem,
        private readonly HttpClient $http,
        private readonly string $authority = 'https://login.microsoftonline.com',
    ) {
    }

    /** @param string $scope z. B. https://graph.microsoft.com/.default */
    public function token(string $scope): string
    {
        $hit = $this->cache[$scope] ?? null;
        if ($hit && $hit['until'] > time() + 60) {
            return $hit['token'];
        }
        $endpoint = "{$this->authority}/{$this->tenantId}/oauth2/v2.0/token";
        $r = json_decode($this->http->postForm($endpoint, [
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientId,
            'scope' => $scope,
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => ClientAssertion::build($this->clientId, $endpoint, $this->certPem, $this->keyPem),
        ]), true);
        if (!is_array($r) || !is_string($r['access_token'] ?? null) || ($r['token_type'] ?? '') !== 'Bearer') {
            throw new OidcException('Kein Anwendungstoken erhalten');
        }
        $this->cache[$scope] = ['token' => $r['access_token'], 'until' => time() + (int) ($r['expires_in'] ?? 300)];
        return $r['access_token'];
    }
}
