<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

use PDO;

/**
 * OAuth 2.1 Authorization Server für den MCP-Endpunkt (ADR-CONNECT-011): Authorization Code + PKCE (nur S256), DB-gestützt,
 * Zustimmung nur nach BlogSite-Anmeldung, exakter Redirect-URI-Abgleich, Audience = kanonische /mcp-URL, rotierende Refresh-Tokens.
 * Vorbild geprüft: learny (übernommen: Metadaten, 401-Hinweis, Redirect-/Scope-/Resource-Prüfung; nicht übernommen: Zustimmung ohne Anmeldung,
 * In-Memory-Zustand, HS256 mit gemeinsamem Schlüssel, PKCE plain, offene Registrierung).
 */
final class OAuthServer
{
    public const CODE_TTL = 300;
    public const DCR_PER_DAY = 20;

    /** @param \Closure():\DateTimeImmutable $now @param list<string> $redirectHosts erlaubte Hosts für öffentlich registrierte Clients (https) */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now, private readonly Tokens $tokens, private readonly string $baseUrl,
        private readonly array $redirectHosts = ['claude.ai', 'claude.com', 'chatgpt.com', 'chat.openai.com'])
    {
    }

    private function ts(?\DateTimeImmutable $t = null): string
    {
        return ($t ?? ($this->now)())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public function resource(): string
    {
        return rtrim($this->baseUrl, '/') . '/mcp';
    }

    /** @return array<string,mixed> */
    public function protectedResourceMetadata(): array
    {
        return ['resource' => $this->resource(), 'authorization_servers' => [rtrim($this->baseUrl, '/')], 'scopes_supported' => Tokens::oauthKnownScopes(), 'bearer_methods_supported' => ['header'], 'resource_name' => 'BlogSite MCP'];
    }

    /** @return array<string,mixed> */
    public function authorizationServerMetadata(): array
    {
        $b = rtrim($this->baseUrl, '/');
        return ['issuer' => $b, 'authorization_endpoint' => $b . '/oauth/authorize', 'token_endpoint' => $b . '/oauth/token', 'registration_endpoint' => $b . '/oauth/register', 'revocation_endpoint' => $b . '/oauth/revoke',
            'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code', 'refresh_token'], 'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'], 'scopes_supported' => Tokens::oauthKnownScopes(), 'revocation_endpoint_auth_methods_supported' => ['none']];
    }

    public static function redirectUriShape(string $u): bool
    {
        $p = parse_url($u);
        if ($p === false || strlen($u) > 300 || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || !isset($p['host'], $p['scheme'])) {
            return false;
        }
        $loop = in_array($p['host'], ['127.0.0.1', 'localhost', '[::1]'], true);
        return $p['scheme'] === 'https' || ($p['scheme'] === 'http' && $loop);
    }

    /** @return array<string,mixed>|null */
    public function client(string $clientId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM mcp_clients WHERE client_id = ? AND enabled = 1');
        $st->execute([$clientId]);
        return $st->fetch() ?: null;
    }

    /** @param list<string> $uris */
    public function addClient(string $name, array $uris, string $source = 'admin'): string
    {
        if ($name === '' || mb_strlen($name) > 80 || !$uris || count($uris) > 5) {
            throw new \InvalidArgumentException('Name und 1–5 Redirect-URIs erforderlich.');
        }
        foreach ($uris as $u) {
            if (!self::redirectUriShape($u)) {
                throw new \InvalidArgumentException('Redirect-URI muss https (oder lokal http) sein, ohne Zugangsdaten und Fragment.');
            }
        }
        $cid = 'mcpc_' . bin2hex(random_bytes(12));
        $this->pdo->prepare('INSERT INTO mcp_clients (client_id, name, redirect_uris, source, created_at) VALUES (?,?,?,?,?)')->execute([$cid, $name, json_encode(array_values($uris), JSON_UNESCAPED_SLASHES), $source, $this->ts()]);
        return $cid;
    }

    /** Für diesen Client freigegebene erhöhte Scopes (Engineering-Flag plus einzeln freigegebene administrative Teil-Scopes). @param array<string,mixed> $client @return list<string> */
    public static function approvedScopes(array $client): array
    {
        $out = (int) ($client['engineering_approved'] ?? 0) === 1 ? ['engineering:propose'] : [];
        foreach (explode(',', (string) ($client['admin_scopes'] ?? '')) as $s) {
            if (in_array($s, Profiles::ADMIN_CLIENT_SCOPES, true)) {
                $out[] = $s;
            }
        }
        return array_values(array_unique($out));
    }

    /** Administrative Teil-Scopes eines Clients festlegen (ersetzt die Liste). Entzogene Scopes widerrufen sofort alle Tokens des Clients mit diesem Scope. @param list<string> $scopes */
    public function setAdminScopes(string $clientId, array $scopes, string $byOid): bool
    {
        $st = $this->pdo->prepare('SELECT admin_scopes FROM mcp_clients WHERE client_id = ?');
        $st->execute([$clientId]);
        $old = $st->fetchColumn();
        if ($old === false) {
            return false;
        }
        $new = array_values(array_intersect(Profiles::ADMIN_CLIENT_SCOPES, $scopes));
        $this->pdo->prepare('UPDATE mcp_clients SET admin_scopes = ? WHERE client_id = ?')->execute([$new === [] ? null : implode(',', $new), $clientId]);
        foreach (array_diff(array_filter(explode(',', (string) $old)), $new) as $gone) {
            $this->tokens->revokeClientScope($clientId, $gone);
        }
        return true;
    }

    /** Engineering-Freigabe eines Clients setzen/entziehen. Entzug widerruft sofort alle Tokens des Clients mit diesem Scope. */
    public function setEngineeringApproval(string $clientId, bool $on, string $byOid): bool
    {
        $st = $this->pdo->prepare('UPDATE mcp_clients SET engineering_approved = ?, engineering_approved_by = ?, engineering_approved_at = ? WHERE client_id = ?');
        $st->execute([$on ? 1 : 0, $on ? $byOid : null, $on ? $this->ts() : null, $clientId]);
        $exists = $this->pdo->prepare('SELECT 1 FROM mcp_clients WHERE client_id = ?');
        $exists->execute([$clientId]);
        if (!$exists->fetchColumn()) {
            return false;
        }
        if (!$on) {
            $this->tokens->revokeClientScope($clientId, 'engineering:propose');
        }
        return true;
    }

    /** Dynamische Registrierung (RFC 7591), begrenzt: Tageslimit, Host-Allowlist, nur öffentliche Clients. @return array<string,mixed> @throws OAuthException */
    public function register(array $in): array
    {
        $cnt = $this->pdo->prepare("SELECT COUNT(*) FROM mcp_clients WHERE source = 'dcr' AND created_at > ?");
        $cnt->execute([$this->ts(($this->now)()->modify('-1 day'))]);
        $n = (int) $cnt->fetchColumn();
        if ($n >= self::DCR_PER_DAY) {
            throw new OAuthException('invalid_client_metadata', 'Tageslimit für Registrierungen erreicht.', false);
        }
        $uris = is_array($in['redirect_uris'] ?? null) ? array_values(array_filter($in['redirect_uris'], 'is_string')) : [];
        foreach ($uris as $u) {
            $h = (string) parse_url($u, PHP_URL_HOST);
            $loop = in_array($h, ['127.0.0.1', 'localhost', '[::1]'], true);
            if (!self::redirectUriShape($u) || (!$loop && !in_array($h, $this->redirectHosts, true))) {
                throw new OAuthException('invalid_redirect_uri', 'Redirect-URI nicht zulässig (Host „' . preg_replace('/[^a-z0-9.\-]/i', '', $h) . '“ ist nicht freigegeben, siehe MCP_REDIRECT_HOSTS).', false);
            }
        }
        $name = is_string($in['client_name'] ?? null) ? trim(preg_replace('/[^\p{L}\p{N} ._-]/u', '', $in['client_name']) ?? '') : '';
        try {
            $cid = $this->addClient($name !== '' ? $name : 'MCP-Client', $uris, 'dcr');
        } catch (\InvalidArgumentException) {
            throw new OAuthException('invalid_client_metadata', 'Ungültige Client-Angaben.', false);
        }
        return ['client_id' => $cid, 'client_name' => $name !== '' ? $name : 'MCP-Client', 'redirect_uris' => $uris, 'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']];
    }

    /**
     * Prüft eine Autorisierungsanfrage. Ungültige client_id/redirect_uri → nie weiterleiten (redirectable=false).
     * @param array<string,mixed> $q @return array{client:array<string,mixed>,redirect:string,scopes:list<string>,state:string,challenge:string,offerable:list<string>,requested:bool}
     * @throws OAuthException
     */
    public function validateAuthorize(array $q): array
    {
        $client = is_string($q['client_id'] ?? null) ? $this->client($q['client_id']) : null;
        $redirect = is_string($q['redirect_uri'] ?? null) ? $q['redirect_uri'] : '';
        if (!$client || !in_array($redirect, (array) json_decode((string) $client['redirect_uris'], true), true)) {
            throw new OAuthException('invalid_request', 'Unbekannter Client oder Redirect-URI.', false); // exakter Abgleich
        }
        $state = is_string($q['state'] ?? null) ? substr($q['state'], 0, 200) : '';
        if (($q['response_type'] ?? '') !== 'code') {
            throw new OAuthException('unsupported_response_type');
        }
        $ch = $q['code_challenge'] ?? '';
        if (!is_string($ch) || preg_match('/^[A-Za-z0-9_-]{43}$/', $ch) !== 1 || ($q['code_challenge_method'] ?? '') !== 'S256') {
            throw new OAuthException('invalid_request', 'PKCE mit S256 ist Pflicht.');
        }
        if (isset($q['resource']) && $q['resource'] !== $this->resource()) {
            throw new OAuthException('invalid_target', 'resource muss ' . $this->resource() . ' sein.');
        }
        $approvedList = self::approvedScopes($client);
        $approved = $approvedList !== [];
        $given = is_string($q['scope'] ?? null) && trim($q['scope']) !== '';
        // Ohne scope-Angabe: Basis-Scopes plus die für diesen Client administrativ freigegebenen anbieten; die Zustimmung kürzt auf die Rechte des Benutzers.
        $scopes = $given ? preg_split('/\s+/', trim($q['scope'])) : array_merge(Tokens::oauthScopes(), $approvedList);
        if (array_diff($scopes, Tokens::oauthKnownScopes())) {
            throw new OAuthException('invalid_scope');
        }
        $notApproved = array_values(array_diff(array_intersect($scopes, Profiles::CLIENT_APPROVED), $approvedList));
        if ($notApproved !== []) {
            throw new OAuthException('invalid_scope', 'Dieser Client ist für ' . implode(', ', $notApproved) . ' nicht freigegeben (Administrator: MCP-Plattform → OAuth-Clients).'); // nie stillschweigend erweitern oder kürzen
        }
        $scopes = array_values(array_unique($scopes));
        // Freigegeben, aber nicht angefordert: wird nie still ergänzt, sondern auf der Zustimmungsseite ausdrücklich angeboten (Opt-in des Benutzers).
        $offerable = array_values(array_diff($approvedList, $scopes));
        return ['client' => $client, 'redirect' => $redirect, 'scopes' => $scopes, 'state' => $state, 'challenge' => $ch, 'offerable' => $offerable, 'requested' => $given];
    }

    /** Einmal-Code nach Zustimmung eines angemeldeten Benutzers. @param list<string> $scopes */
    public function issueCode(array $v, string $oid, array $scopes): string
    {
        $code = 'bsc_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->pdo->prepare('INSERT INTO mcp_oauth_codes (code_hash, client_id, owner_oid, redirect_uri, code_challenge, scopes, expires_at, created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([Tokens::hash($code), $v['client']['client_id'], $oid, $v['redirect'], $v['challenge'], Tokens::normalizeScopes($scopes), $this->ts(($this->now)()->modify('+' . self::CODE_TTL . ' seconds')), $this->ts()]);
        return $code;
    }

    /** @param array<string,mixed> $p Formularfelder des Token-Endpunkts @return array<string,mixed> @throws OAuthException */
    public function token(array $p): array
    {
        $cid = is_string($p['client_id'] ?? null) ? $p['client_id'] : '';
        if ($cid === '' || !$this->client($cid)) {
            throw new OAuthException('invalid_client', '', false);
        }
        $grant = $p['grant_type'] ?? '';
        if ($grant === 'refresh_token') {
            $r = is_string($p['refresh_token'] ?? null) ? $this->tokens->refresh($p['refresh_token'], $cid) : null;
            if ($r === null) {
                throw new OAuthException('invalid_grant');
            }
            return $this->response($r['access'], $r['refresh'], $r['scopes']);
        }
        if ($grant !== 'authorization_code') {
            throw new OAuthException('unsupported_grant_type');
        }
        $code = is_string($p['code'] ?? null) ? $p['code'] : '';
        $verifier = is_string($p['code_verifier'] ?? null) ? $p['code_verifier'] : '';
        if (preg_match('/^bsc_[A-Za-z0-9_-]{43}$/', $code) !== 1 || preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1) {
            throw new OAuthException('invalid_grant');
        }
        $st = $this->pdo->prepare('SELECT * FROM mcp_oauth_codes WHERE code_hash = ?');
        $st->execute([Tokens::hash($code)]);
        $row = $st->fetch();
        // Einmalverwendung atomar beanspruchen, bevor irgendetwas ausgegeben wird
        $claim = $this->pdo->prepare('UPDATE mcp_oauth_codes SET used_at = ? WHERE code_hash = ? AND used_at IS NULL');
        $claim->execute([$this->ts(), Tokens::hash($code)]);
        if (!$row || $claim->rowCount() !== 1 || $row['client_id'] !== $cid || strtotime((string) $row['expires_at'] . ' UTC') <= ($this->now)()->getTimestamp()
            || ($p['redirect_uri'] ?? null) !== $row['redirect_uri'] || !hash_equals((string) $row['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='))
            || (isset($p['resource']) && $p['resource'] !== $this->resource())) {
            throw new OAuthException('invalid_grant');
        }
        $scopes = explode(' ', (string) $row['scopes']);
        $cl = $this->client($cid);
        if (array_diff(array_intersect($scopes, Profiles::CLIENT_APPROVED), self::approvedScopes($cl ?? []))) {
            throw new OAuthException('invalid_grant'); // Freigabe zwischen Zustimmung und Einlösung entzogen
        }
        $family = strtoupper(substr(bin2hex(random_bytes(13)), 0, 26));
        return $this->response($this->tokens->create('access', (string) $row['owner_oid'], $scopes, $cid, null, Tokens::accessTtl($scopes), $family), $this->tokens->create('refresh', (string) $row['owner_oid'], $scopes, $cid, null, Tokens::REFRESH_TTL, $family), $scopes);
    }

    /** @param array{token:string} $access @param array{token:string} $refresh @param list<string> $scopes @return array<string,mixed> */
    private function response(array $access, array $refresh, array $scopes): array
    {
        return ['access_token' => $access['token'], 'token_type' => 'Bearer', 'expires_in' => Tokens::accessTtl($scopes), 'refresh_token' => $refresh['token'], 'scope' => implode(' ', $scopes)];
    }

    /** Aufräumen abgelaufener Codes und Tokens (opportunistisch). */
    public function purge(): void
    {
        $t = $this->ts(($this->now)()->modify('-1 day'));
        $this->pdo->prepare('DELETE FROM mcp_oauth_codes WHERE expires_at < ?')->execute([$t]);
        $this->pdo->prepare('DELETE FROM mcp_tokens WHERE expires_at < ? AND kind <> \'personal\'')->execute([$t]);
    }
}
