<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use BlogSite\Security\{AuditLog, RateLimiter};
use PDO;

/**
 * Prüft signierte Anfragen (RFC 9421) gegen registrierte Verbindungszertifikate (ADR-CONNECT-002).
 * Fehler nach außen immer einheitlich (401); der Grund steht nur im Audit.
 */
final class ConnectVerifier
{
    public const WINDOW = 120;
    public const MAX_TTL = 300;
    public const NEXT_OVERLAP = 7 * 86400;

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now, private readonly AuditLog $audit, private readonly RateLimiter $limiter)
    {
    }

    /**
     * @param array{method:string,uri:string,headers:array<string,string>,body:string} $req headers kleingeschrieben
     * @return array{oid:string,connection_id:int,name:string,status:string,scopes:list<string>,limited:bool}|null
     */
    public function authenticate(array $req, bool $allowPending = false): ?array
    {
        $deny = function (string $why, ?int $cid = null): ?array {
            $this->audit->log('connect.auth', 'denied', $cid !== null ? 'connect:' . $cid : null, null, $why);
            return null;
        };
        $now = ($this->now)()->getTimestamp();
        $h = $req['headers'];
        $sig = isset($h['signature-input'], $h['signature']) ? HttpSignature::parse($h['signature-input'], $h['signature']) : null;
        if ($sig === null) {
            return $deny('malformed');
        }
        $p = $sig['params'];
        foreach (['created', 'expires', 'nonce', 'keyid', 'alg'] as $k) {
            if (!isset($p[$k])) {
                return $deny('missing_param');
            }
        }
        if ($p['alg'] !== HttpSignature::ALG || array_diff(HttpSignature::REQUIRED, $sig['components']) !== []) {
            return $deny('alg_or_components');
        }
        if (!is_int($p['created']) || !is_int($p['expires']) || abs($now - $p['created']) > self::WINDOW || $p['expires'] <= $now || $p['expires'] - $p['created'] > self::MAX_TTL) {
            return $deny('time_window');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', (string) $p['nonce']) || !preg_match('/^[0-9a-f]{64}$/', (string) $p['keyid'])) {
            return $deny('bad_param');
        }
        if (!hash_equals(HttpSignature::contentDigest($req['body']), $h['content-digest'] ?? '')) {
            return $deny('digest');
        }
        $st = $this->pdo->prepare("SELECT k.id AS cert_id, k.cert_pem, k.status AS cert_status, c.id, c.name, c.status, c.scopes
            FROM connect_certs k JOIN connect_connections c ON c.id = k.connection_id WHERE k.fingerprint = ? AND (k.status = 'current' OR (k.status = 'next' AND k.created_at >= ?))");
        $st->execute([$p['keyid'], gmdate('Y-m-d H:i:s', $now - self::NEXT_OVERLAP)]); // vorgemerkte Zertifikate gelten höchstens 7 Tage (ADR-CONNECT-006)
        $row = $st->fetch();
        if (!$row) {
            return $deny('unknown_key');
        }
        $cid = (int) $row['id'];
        $base = HttpSignature::base($sig['components'], $sig['paramLine'], $req);
        $cert = Certificates::inspect((string) $row['cert_pem'], $now);
        if ($base === null || $cert === null || !HttpSignature::verifyRaw($base, $sig['signature'], $cert['publicPem'])) {
            return $deny($cert === null ? 'cert_expired' : 'bad_signature', $cid);
        }
        $ok = $row['status'] === 'active' || ($allowPending && $row['status'] === 'pending');
        if (!$ok) {
            return $deny('status_' . $row['status'], $cid);
        }
        try { // erst nach gültiger Signatur: Nonce verbrauchen (Replay-Schutz; verhindert Flooding durch Unbefugte)
            $this->pdo->prepare('INSERT INTO connect_nonces (connection_id, nonce, expires_at) VALUES (?,?,?)')
                ->execute([$cid, $p['nonce'], gmdate('Y-m-d H:i:s', $p['expires'] + self::WINDOW)]);
        } catch (\PDOException) {
            return $deny('replay', $cid);
        }
        if (random_int(1, 40) === 1) {
            $this->pdo->prepare('DELETE FROM connect_nonces WHERE expires_at < ?')->execute([gmdate('Y-m-d H:i:s', $now)]);
        }
        $identity = ['oid' => 'connect:' . $cid, 'connection_id' => $cid, 'name' => (string) $row['name'], 'status' => (string) $row['status'],
            'scopes' => array_values(array_filter(explode(',', (string) $row['scopes']))), 'limited' => false];
        if (!$this->limiter->allow('connect', (string) $cid, 240, 60)) {
            $this->audit->log('connect.auth', 'denied', 'connect:' . $cid, null, 'rate_limited');
            return ['limited' => true] + $identity;
        }
        if ($row['cert_status'] === 'next') { // erste Anfrage mit dem neuen Schlüssel: Erneuerung abschließen
            $this->pdo->prepare("UPDATE connect_certs SET status = 'retired' WHERE connection_id = ? AND status = 'current'")->execute([$cid]);
            $this->pdo->prepare("UPDATE connect_certs SET status = 'current' WHERE id = ?")->execute([$row['cert_id']]);
            $this->audit->log('connect.renewed', 'success', 'connect:' . $cid, null, substr((string) $p['keyid'], 0, 12));
        }
        $this->pdo->prepare('UPDATE connect_connections SET last_seen_at = ?, last_error = NULL WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', $now), $cid]);
        return $identity;
    }
}
