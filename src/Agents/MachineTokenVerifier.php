<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use BlogSite\Auth\Authorization;
use BlogSite\Auth\HttpClient;
use Firebase\JWT\{JWK, JWT};

/**
 * Prüft Entra-Access-Tokens von Maschinenidentitäten (ADR-INFRA-005, ADR-IAM): Signatur (nur RS256), Issuer (v2.0 des eigenen Tenants),
 * Audience, Ablauf, tid und App-Rolle BlogSite.Agent. ID-Tokens und delegierte Benutzertokens (scp) werden abgewiesen.
 */
final class MachineTokenVerifier
{
    public function __construct(
        private readonly string $tenantId,
        private readonly string $audience,
        private readonly HttpClient $http,
        private readonly int $leeway = 60,
        private readonly string $authority = 'https://login.microsoftonline.com',
    ) {
    }

    /** @return array{oid:string,roles:list<string>}|null null = ungültig (kein Grund nach außen) */
    public function verify(string $jwt): ?array
    {
        if (strlen($jwt) > 8192 || substr_count($jwt, '.') !== 2) {
            return null;
        }
        JWT::$leeway = $this->leeway;
        try {
            $keys = JWK::parseKeySet(json_decode($this->http->get($this->authority . '/' . $this->tenantId . '/discovery/v2.0/keys'), true) ?: [], 'RS256');
            $c = (array) JWT::decode($jwt, $keys);
        } catch (\Throwable) {
            return null;
        }
        $aud = $c['aud'] ?? null;
        $oid = $c['oid'] ?? null;
        if (
            ($c['iss'] ?? null) !== $this->authority . '/' . $this->tenantId . '/v2.0'
            || ($c['tid'] ?? null) !== $this->tenantId
            || (is_array($aud) ? !in_array($this->audience, $aud, true) : $aud !== $this->audience)
            || !is_string($oid) || $oid === ''
            || !isset($c['exp'])
            || isset($c['scp']) || isset($c['nonce'])      // Benutzer- bzw. ID-Token
            || !is_array($c['roles'] ?? null)
        ) {
            return null;
        }
        $roles = Authorization::filterRoles($c['roles']);
        return in_array(Authorization::AGENT, $roles, true) ? ['oid' => $oid, 'roles' => $roles] : null;
    }
}
