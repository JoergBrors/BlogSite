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
    public const SCOPES = ['articles:read' => 'Veröffentlichte Artikel lesen', 'drafts:write' => 'Entwurfsaufträge anlegen (öffentliche Eingaben)', 'catalog:admin' => 'Catalogs und Anreicherung verwalten (nur Administratoren, nur persönliche Tokens)', 'engineering:propose' => 'Catalog-Entwürfe erstellen, prüfen und zur Freigabe einreichen (nur Administratoren; persönliche Tokens oder einzeln freigegebene OAuth-Clients; aktiviert nie)', 'catalog:review' => 'Catalogs und Anreicherungsregeln lesend prüfen (nur Administratoren; persönliche Tokens oder einzeln freigegebene OAuth-Clients)', 'adapter:test' => 'Adapter-Testsuiten am Agent starten und Ergebnisse lesen (nur Administratoren, nur persönliche Tokens; lokal, ohne Netz/Provider/KI, keine Live-Tests)', 'enrichment:propose' => 'Änderungen an Anreicherungsregeln beantragen (nur Administratoren; persönliche Tokens oder einzeln freigegebene OAuth-Clients; aktiviert nie)'];
    public const ACCESS_TTL = 3600;
    public const PRIVILEGED_ACCESS_TTL = 900; // Zugriffstoken mit erhöhten Rechten (engineering:propose) laufen nur 15 Minuten
    public const REFRESH_TTL = 2592000;
    public const PERSONAL_MAX_DAYS = 30;
    public const ADMIN_MAX_DAYS = 7; // Tokens mit catalog:admin laufen kürzer (ADR-CONNECT-018)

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
        return array_values(array_diff(array_keys(self::SCOPES), Profiles::PRIVILEGED));
    }

    /** Alle Scopes, die der OAuth-Server kennt (Metadaten): Basis plus freigabepflichtige. Vergeben wird je Client einzeln. @return list<string> */
    public static function oauthKnownScopes(): array
    {
        return array_merge(self::oauthScopes(), Profiles::CLIENT_APPROVED);
    }

    /** Zugriffsdauer: kürzer, sobald ein erhöhter Scope enthalten ist. @param list<string> $scopes */
    public static function accessTtl(array $scopes): int
    {
        return array_intersect($scopes, Profiles::PRIVILEGED) ? self::PRIVILEGED_ACCESS_TTL : self::ACCESS_TTL;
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
        $max = array_intersect($scopes, Profiles::PRIVILEGED) ? self::ADMIN_MAX_DAYS : self::PERSONAL_MAX_DAYS;
        return $this->create('personal', $oid, $scopes, null, $label, max(1, min($max, $days)) * 86400);
    }

    /** @return array{id:int,oid:string,scopes:list<string>,client_id:?string,kind:string}|null gültiges Access-/Personal-Token */
    public function authenticate(string $plain): ?array
    {
        if (preg_match('/^bs[ma]_[A-Za-z0-9_-]{43}$/', $plain) !== 1) {
            return null;
        }
        $st = $this->pdo->prepare("SELECT t.id, t.owner_oid, t.scopes, t.client_id, t.kind, t.last_used_at FROM mcp_tokens t LEFT JOIN mcp_clients c ON c.client_id = t.client_id WHERE t.token_hash = ? AND t.kind IN ('personal','access') AND t.revoked_at IS NULL AND t.expires_at > ? AND (t.client_id IS NULL OR (c.enabled = 1 AND (t.scopes NOT LIKE '%engineering:propose%' OR c.engineering_approved = 1) AND (t.scopes NOT LIKE '%catalog:review%' OR FIND_IN_SET('catalog:review', c.admin_scopes) > 0) AND (t.scopes NOT LIKE '%enrichment:propose%' OR FIND_IN_SET('enrichment:propose', c.admin_scopes) > 0)))"); // deaktivierter oder nicht (mehr) für Engineering freigegebener OAuth-Client: Access-Token sofort ungültig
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
        $scopes = explode(' ', (string) $r['scopes']); // nie erweitert: der Refresh-Token trägt höchstens die ursprünglich erteilten Scopes
        if (array_intersect($scopes, Profiles::CLIENT_APPROVED)) {
            $ok = $this->pdo->prepare('SELECT engineering_approved, admin_scopes FROM mcp_clients WHERE client_id = ? AND enabled = 1');
            $ok->execute([$clientId]);
            $cl = $ok->fetch(PDO::FETCH_ASSOC);
            if (!$cl || array_diff(array_intersect($scopes, Profiles::CLIENT_APPROVED), OAuthServer::approvedScopes($cl))) {
                $this->revokeFamily((string) $r['family']); // Freigabe entzogen: keine Erneuerung, Neuautorisierung nötig
                return null;
            }
        }
        return ['access' => $this->create('access', (string) $r['owner_oid'], $scopes, $clientId, null, self::accessTtl($scopes), (string) $r['family']), 'refresh' => $this->create('refresh', (string) $r['owner_oid'], $scopes, $clientId, null, self::REFRESH_TTL, (string) $r['family']), 'scopes' => $scopes];
    }

    /** Welche Rolle ein Scope voraussetzt (Berechtigung der Anwendung). */
    private static function permissionFor(string $scope): string
    {
        return Profiles::permissionFor($scope);
    }

    /**
     * Scopes des Tokens, die der Besitzer nach seinen zuletzt bekannten Rollen (Anmeldung) noch haben darf. Leer = Token wirkungslos.
     * Rollenentzug wirkt damit sofort nach der nächsten Anmeldung der Person bzw. nach Entfernen der Rolle in BlogSite, nicht erst bei Token-Ablauf.
     * @param array{oid:string,scopes:list<string>} $auth @return list<string>
     */
    public function ownerScopes(array $auth): array
    {
        $st = $this->pdo->prepare('SELECT roles FROM known_users WHERE oid = ?');
        $st->execute([$auth['oid']]);
        $roles = array_values(array_filter(explode(',', (string) $st->fetchColumn())));
        if ($roles === []) {
            return [];
        }
        $id = new \BlogSite\Auth\Identity('', $auth['oid'], '', $roles);
        return array_values(array_filter($auth['scopes'], static fn(string $s) => $id->can(self::permissionFor($s))));
    }

    /** Aufbewahrungsfristen (Tage) für die Bereinigung abgelaufener oder widerrufener Zugänge. */
    public const PURGE_DAYS = [7, 30, 90, 365];

    /** Alle Tokens eines OAuth-Clients widerrufen (Deaktivieren des Clients, Sammelwiderruf). @return int Anzahl der dabei neu widerrufenen Tokens */
    public function revokeClient(string $clientId): int
    {
        $st = $this->pdo->prepare('UPDATE mcp_tokens SET revoked_at = COALESCE(revoked_at, ?) WHERE client_id = ?');
        $st->execute([$this->ts(($this->now)()), $clientId]);
        return $st->rowCount(); // geänderte Zeilen: bereits widerrufene Tokens behalten ihren Zeitpunkt und zählen nicht mit
    }

    /** Sammelwiderruf: nur die derzeit aktiven Zugänge eines Clients; abgelaufene Einträge behalten ihren Status in der Historie. @return int Anzahl */
    public function revokeActiveOfClient(string $clientId): int
    {
        $now = $this->ts(($this->now)());
        $st = $this->pdo->prepare('UPDATE mcp_tokens SET revoked_at = ? WHERE client_id = ? AND revoked_at IS NULL AND expires_at > ?');
        $st->execute([$now, $clientId, $now]);
        return $st->rowCount();
    }

    /** Zähler eines Clients (nur Zahlen, nie Token-Werte): aktiv, abgelaufen, widerrufen. @return array{active:int,expired:int,revoked:int,total:int} */
    public function clientCounts(string $clientId): array
    {
        $now = $this->ts(($this->now)());
        $sql = 'SELECT SUM(revoked_at IS NULL AND expires_at > ?) AS a, SUM(revoked_at IS NULL AND expires_at <= ?) AS e, SUM(revoked_at IS NOT NULL) AS r, COUNT(*) AS t FROM mcp_tokens WHERE client_id = ?';
        $st = $this->pdo->prepare($sql);
        $st->execute([$now, $now, $clientId]);
        $r = $st->fetch() ?: [];
        return ['active' => (int) ($r['a'] ?? 0), 'expired' => (int) ($r['e'] ?? 0), 'revoked' => (int) ($r['r'] ?? 0), 'total' => (int) ($r['t'] ?? 0)];
    }

    /** Bedingung: nur abgelaufene oder widerrufene Tokens, deren Ende länger als die Frist zurückliegt; aktive bleiben immer. */
    private const PURGE_WHERE = 'client_id = ? AND ((revoked_at IS NOT NULL AND revoked_at < ?) OR (revoked_at IS NULL AND expires_at < ?))';

    /** Anzahl der Zugänge, die eine Bereinigung mit dieser Frist löschen würde (Vorschau). */
    public function purgeableCount(string $clientId, int $days): int
    {
        $cut = $this->ts(($this->now)()->modify('-' . max(1, $days) . ' days'));
        $sql = 'SELECT COUNT(*) FROM mcp_tokens WHERE ' . self::PURGE_WHERE;
        $st = $this->pdo->prepare($sql);
        $st->execute([$clientId, $cut, $cut]);
        return (int) $st->fetchColumn();
    }

    /** Abgelaufene und widerrufene Zugänge eines Clients löschen, die länger als die Frist zurückliegen; aktive Tokens bleiben unberührt. @return int gelöschte Zeilen */
    public function purgeClient(string $clientId, int $days): int
    {
        if (!in_array($days, self::PURGE_DAYS, true)) {
            throw new \InvalidArgumentException('Aufbewahrungsfrist ungültig.');
        }
        $cut = $this->ts(($this->now)()->modify('-' . $days . ' days'));
        $sql = 'DELETE FROM mcp_tokens WHERE ' . self::PURGE_WHERE;
        $st = $this->pdo->prepare($sql);
        $st->execute([$clientId, $cut, $cut]);
        return $st->rowCount();
    }

    /** Tokens eines Clients mit einem bestimmten Scope widerrufen (Entzug einer Freigabe), andere Tokens des Clients bleiben. */
    public function revokeClientScope(string $clientId, string $scope): int
    {
        $st = $this->pdo->prepare('UPDATE mcp_tokens SET revoked_at = COALESCE(revoked_at, ?) WHERE client_id = ? AND (scopes = ? OR scopes LIKE ? OR scopes LIKE ? OR scopes LIKE ?)');
        $st->execute([$this->ts(($this->now)()), $clientId, $scope, $scope . ' %', '% ' . $scope, '% ' . $scope . ' %']);
        return $st->rowCount();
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
    /**
     * Seite der Zugangsliste mit Filtern (nur Metadaten, nie Token-Werte oder Hashes); die Übersicht lädt sie nicht.
     * @param array{kind?:string,status?:string,q?:string,client?:string} $f @return array{rows:list<array<string,mixed>>,total:int}
     */
    public function page(?string $oid, array $f, int $limit, int $offset): array
    {
        $now = $this->ts(($this->now)());
        $w = ' WHERE 1=1';
        $p = [];
        if ($oid !== null) {
            $w .= ' AND owner_oid = ?';
            $p[] = $oid;
        }
        if (in_array($f['kind'] ?? '', ['personal', 'access', 'refresh'], true)) {
            $w .= ' AND kind = ?';
            $p[] = $f['kind'];
        }
        $w .= match ($f['status'] ?? '') {
            'active' => ' AND revoked_at IS NULL AND expires_at > ?',
            'expired' => ' AND revoked_at IS NULL AND expires_at <= ?',
            'revoked' => ' AND revoked_at IS NOT NULL',
            default => '',
        };
        if (in_array($f['status'] ?? '', ['active', 'expired'], true)) {
            $p[] = $now;
        }
        if (($f['client'] ?? '') !== '') {
            $w .= ' AND client_id = ?';
            $p[] = $f['client'];
        }
        if (($f['q'] ?? '') !== '') {
            $w .= ' AND (label LIKE ? OR client_id LIKE ? OR owner_oid LIKE ?)';
            $like = '%' . addcslashes(substr($f['q'], 0, 60), '%_\\') . '%';
            array_push($p, $like, $like, $like);
        }
        $cs = 'SELECT COUNT(*) FROM mcp_tokens' . $w;
        $c = $this->pdo->prepare($cs);
        $c->execute($p);
        $sql = 'SELECT id, kind, owner_oid, client_id, scopes, label, expires_at, revoked_at, last_used_at, created_at FROM mcp_tokens' . $w . ' ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset);
        $st = $this->pdo->prepare($sql);
        $st->execute($p);
        return ['rows' => $st->fetchAll(), 'total' => (int) $c->fetchColumn()];
    }

    public function list(?string $oid, int $limit = 100): array
    {
        $sql = "SELECT id, kind, owner_oid, client_id, scopes, label, expires_at, revoked_at, last_used_at, created_at FROM mcp_tokens WHERE kind <> 'refresh'" . ($oid !== null ? ' AND owner_oid = ?' : '') . ' ORDER BY created_at DESC LIMIT ' . (int) $limit;
        $st = $this->pdo->prepare($sql);
        $st->execute($oid !== null ? [$oid] : []);
        return $st->fetchAll();
    }
}
