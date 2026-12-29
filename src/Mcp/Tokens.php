<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

use PDO;

/**
 * MCP-Tokens (ADR-CONNECT-011): opake Zufallswerte, in MariaDB nur als SHA-256-Hash. Klartext wird genau einmal angezeigt.
 * Art: personal (langlebig, widerrufbar), access (kurz), refresh (rotierend; Wiederverwendung widerruft die ganze Familie).
 */
final class Tokens
{
    public const SCOPES = ['articles:read' => 'Veröffentlichte Artikel lesen', 'drafts:write' => 'Entwurfsaufträge anlegen (öffentliche Eingaben)', 'catalog:admin' => 'Catalogs und Anreicherung verwalten (nur Administratoren, nur persönliche Tokens)'];
    public const ACCESS_TTL = 3600;
    public const REFRESH_TTL = 2592000;
    public const PERSONAL_MAX_DAYS = 90;

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(\DateTimeImmutable $t): string
    {
        return $t->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** Scopes, die OAuth-Clients erhalten können; catalog:admin gibt es nur als persönliches Token (ADR-CATALOG-027). @return list<string> */
    public static function oauthScopes(): array
    {
        return array_values(array_diff(array_keys(self::SCOPES), ['catalog:admin']));
    }

    /** @param list<string> $scopes @throws \InvalidArgumentException */
    public static function normalizeScopes(array $scopes): string
    {
        $scopes = array_values(array_unique($scopes));
        if (!$scopes || array_diff($scopes, array_keys(self::SCOPES))) {
            throw new \InvalidArgumentException('Unbekannter oder fehlender Scope.');
        }
        sort($scopes);
        return implode(' ', $scopes);
    }

    /** @param list<string> $scopes @return array{token:string,id:int,expires:string} Klartext nur hier */
    public function create(string $kind, string $oid, array $scopes, ?string $clientId, ?string $label, int $ttl, ?string $family = null): array
    {
        $plain = ['personal' => 'bsm_', 'access' => 'bsa_', 'refresh' => 'bsr_'][$kind] . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = ($this->now)();
        $exp = $this->ts($now->modify("+{$ttl} seconds"));
        $this->pdo->prepare('INSERT INTO mcp_tokens (token_hash, kind, owner_oid, client_id, scopes, label, family, expires_at, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([self::hash($plain), $kind, $oid, $clientId, self::normalizeScopes($scopes), $label !== null ? mb_substr($label, 0, 60) : null, $family, $exp, $this->ts($now)]);
        return ['token' => $plain, 'id' => (int) $this->pdo->lastInsertId(), 'expires' => $exp];
    }

    /** Persönliches Token mit höchstens 90 Tagen Laufzeit. */
    public function createPersonal(string $oid, array $scopes, string $label, int $days): array
    {
        if ($label === '' || mb_strlen($label) > 60) {
            throw new \InvalidArgumentException('Bezeichnung 1–60 Zeichen.');
        }
        return $this->create('personal', $oid, $scopes, null, $label, max(1, min(self::PERSONAL_MAX_DAYS, $days)) * 86400);
    }

    /** @return array{id:int,oid:string,scopes:list<string>,client_id:?string,kind:string}|null gültiges Access-/Personal-Token */
    public function authenticate(string $plain): ?array
    {
        if (preg_match('/^bs[ma]_[A-Za-z0-9_-]{43}$/', $plain) !== 1) {
            return null;
        }
        $st = $this->pdo->prepare("SELECT id, owner_oid, scopes, client_id, kind, last_used_at FROM mcp_tokens WHERE token_hash = ? AND kind IN ('personal','access') AND revoked_at IS NULL AND expires_at > ?");
        $st->execute([self::hash($plain), $this->ts(($this->now)())]);
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        $now = ($this->now)();
        if ($r['last_used_at'] === null || strtotime((string) $r['last_used_at'] . ' UTC') < $now->getTimestamp() - 60) {
            $this->pdo->prepare('UPDATE mcp_tokens SET last_used_at = ? WHERE id = ?')->execute([$this->ts($now), $r['id']]);
        }
        return ['id' => (int) $r['id'], 'oid' => (string) $r['owner_oid'], 'scopes' => explode(' ', (string) $r['scopes']), 'client_id' => $r['client_id'], 'kind' => (string) $r['kind']];
    }

    /**
     * Refresh-Token einlösen (Rotation). Wiederverwendung eines bereits eingelösten Tokens widerruft die gesamte Familie.
     * @return array{access:array,refresh:array,scopes:list<string>}|null
     */
    public function refresh(string $plain, string $clientId): ?array
    {
        if (preg_match('/^bsr_[A-Za-z0-9_-]{43}$/', $plain) !== 1) {
            return null;
        }
        $st = $this->pdo->prepare("SELECT id, owner_oid, scopes, client_id, family, used_at, revoked_at, expires_at FROM mcp_tokens WHERE token_hash = ? AND kind = 'refresh'");
        $st->execute([self::hash($plain)]);
        $r = $st->fetch();
        if (!$r || $r['client_id'] !== $clientId) {
            return null;
        }
        if ($r['used_at'] !== null || $r['revoked_at'] !== null) {
            $this->revokeFamily((string) $r['family']); // Wiederverwendung = Verdacht auf Diebstahl
            return null;
        }
        if (strtotime((string) $r['expires_at'] . ' UTC') <= ($this->now)()->getTimestamp()) {
            return null;
        }
        $claim = $this->pdo->prepare('UPDATE mcp_tokens SET used_at = ? WHERE id = ? AND used_at IS NULL');
        $claim->execute([$this->ts(($this->now)()), $r['id']]);
        if ($claim->rowCount() !== 1) {
            return null;
        }
        $scopes = explode(' ', (string) $r['scopes']);
        return ['access' => $this->create('access', (string) $r['owner_oid'], $scopes, $clientId, null, self::ACCESS_TTL, (string) $r['family']), 'refresh' => $this->create('refresh', (string) $r['owner_oid'], $scopes, $clientId, null, self::REFRESH_TTL, (string) $r['family']), 'scopes' => $scopes];
    }

    public function revokeFamily(string $family): void
    {
        $this->pdo->prepare('UPDATE mcp_tokens SET revoked_at = COALESCE(revoked_at, ?) WHERE family = ?')->execute([$this->ts(($this->now)()), $family]);
    }

    /** Widerruf durch den Besitzer oder (admin=true) durch einen Administrator. */
    public function revoke(int $id, ?string $oid): bool
    {
        $st = $this->pdo->prepare('UPDATE mcp_tokens SET revoked_at = COALESCE(revoked_at, ?) WHERE id = ?' . ($oid !== null ? ' AND owner_oid = ?' : ''));
        $st->execute($oid !== null ? [$this->ts(($this->now)()), $id, $oid] : [$this->ts(($this->now)()), $id]);
        return $st->rowCount() > 0;
    }

    /** Widerruf per Klartext (RFC 7009), nur wenn das Token dem Client gehört. */
    public function revokePlain(string $plain, string $clientId): void
    {
        $this->pdo->prepare('UPDATE mcp_tokens SET revoked_at = COALESCE(revoked_at, ?) WHERE token_hash = ? AND client_id = ?')->execute([$this->ts(($this->now)()), self::hash($plain), $clientId]);
    }

    /** @return list<array<string,mixed>> ohne Hash */
    public function list(?string $oid, int $limit = 100): array
    {
        $sql = "SELECT id, kind, owner_oid, client_id, scopes, label, expires_at, revoked_at, last_used_at, created_at FROM mcp_tokens WHERE kind <> 'refresh'" . ($oid !== null ? ' AND owner_oid = ?' : '') . ' ORDER BY created_at DESC LIMIT ' . (int) $limit;
        $st = $this->pdo->prepare($sql);
        $st->execute($oid !== null ? [$oid] : []);
        return $st->fetchAll();
    }
}
