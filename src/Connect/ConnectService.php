<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use PDO;

/**
 * Verbindungsverwaltung, Pairing, Erneuerung und Widerruf (ADR-CONNECT-001/003/006).
 * Es werden nur öffentliche Zertifikate gespeichert; Kopplungscodes nur als SHA-256-Hash.
 */
final class ConnectService
{
    /** Erlaubte Scopes entsprechen den Berechtigungen der Job-API. Veröffentlichen gibt es hier nie. */
    public const SCOPES = [
        'agent.claim' => 'Aufträge abholen und melden',
        'agent.result' => 'Ergebnisse übertragen',
        'author.submit' => 'Verschlüsselte Entwürfe für den zugeordneten Autor übertragen (nie veröffentlichen)',
    ];
    public const TYPES = [
        'docker' => ['Docker-Agent', ['agent.claim', 'agent.result']],
        'mcp' => ['MCP-Server / Gateway', ['agent.claim', 'agent.result']],
        'author_app' => ['Author App', ['author.submit']],
        'azure_function' => ['Azure Function', ['agent.claim', 'agent.result']],
        'azure_webapp' => ['Azure Web App', ['agent.claim', 'agent.result']],
        'foundry' => ['Azure AI Foundry Agent', ['agent.claim', 'agent.result']],
        'openai' => ['OpenAI Agent', ['agent.claim', 'agent.result']],
        'google' => ['Google Agent', ['agent.claim', 'agent.result']],
        'anthropic' => ['Anthropic-Agent', ['agent.claim', 'agent.result']],
        'research' => ['Recherche-Agent', ['agent.claim', 'agent.result']],
        'crawler' => ['Crawler', ['agent.claim', 'agent.result']],
        'custom' => ['Individuelle Anwendung', ['agent.claim', 'agent.result']],
    ];
    public const CODE_TTL = 900;

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(int $offset = 0): string
    {
        return ($this->now)()->modify(($offset >= 0 ? '+' : '') . $offset . ' seconds')->format('Y-m-d H:i:s');
    }

    /** @param list<string> $scopes @return array{id:int,code:string,expires:string} Der Code wird nur hier einmal ausgegeben. */
    public function begin(string $name, string $type, array $scopes, string $adminOid): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1F\x7F]/u', $name) || !isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('Name oder Typ ungültig.');
        }
        $scopes = array_values(array_unique(array_filter($scopes, static fn($s) => isset(self::SCOPES[$s]) && in_array($s, self::TYPES[$type][1], true))));
        $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?,?, 'pairing', ?, ?, ?)")
            ->execute([$name, $type, implode(',', $scopes), $adminOid, $this->ts()]);
        $id = (int) $this->pdo->lastInsertId();
        return ['id' => $id] + $this->newCode($id);
    }

    /** Neuer Kopplungscode für eine Verbindung im Zustand „pairing“ (frühere unbenutzte Codes verfallen). @return array{code:string,expires:string} */
    public function newCode(int $id): array
    {
        $st = $this->pdo->prepare('SELECT status FROM connect_connections WHERE id = ?');
        $st->execute([$id]);
        if ($st->fetchColumn() !== 'pairing') {
            throw new \InvalidArgumentException('Verbindung wartet nicht auf Kopplung.');
        }
        $this->pdo->prepare('DELETE FROM connect_pairing WHERE connection_id = ? AND used_at IS NULL')->execute([$id]);
        $code = self::base32(random_bytes(16));
        $exp = $this->ts(self::CODE_TTL);
        $this->pdo->prepare('INSERT INTO connect_pairing (connection_id, code_hash, expires_at) VALUES (?,?,?)')->execute([$id, self::hashCode($code), $exp]);
        return ['code' => implode('-', str_split($code, 4)), 'expires' => $exp];
    }

    /** Erneute Kopplung (z. B. Schlüssel verloren): alte Zertifikate werden verworfen, Verbindung wartet wieder auf Kopplung. */
    public function repair(int $id): array
    {
        $this->pdo->prepare("UPDATE connect_certs SET status = 'retired' WHERE connection_id = ?")->execute([$id]);
        $this->pdo->prepare("UPDATE connect_connections SET status = 'pairing', last_error = NULL WHERE id = ? AND status IN ('pending','active','disabled')")->execute([$id]);
        return $this->newCode($id);
    }

    public static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z2-7]/', '', $code));
    }

    public static function hashCode(string $code): string
    {
        return hash('sha256', self::normalize($code));
    }

    private static function base32(string $b): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($b) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    /**
     * Abschluss der Kopplung durch die Komponente. Einheitlicher Fehler, kein Hinweis auf den Grund.
     * Besitznachweis: Signatur (ecdsa-p256-sha256, roh) über "blogsite-connect-pair-v1\n<sha256(code)>\n<fingerprint>\n<created>".
     * @return array{connection_id:int,fingerprint:string,status:string}|null
     */
    public function pair(string $code, string $certPem, string $proofB64, int $created): ?array
    {
        $now = ($this->now)()->getTimestamp();
        $cert = Certificates::inspect($certPem, $now);
        $proof = base64_decode($proofB64, true);
        if ($cert === null || $proof === false || strlen($proof) !== 64 || abs($now - $created) > 300 || strlen(self::normalize($code)) !== 26) {
            return null;
        }
        $hash = self::hashCode($code);
        $base = "blogsite-connect-pair-v1\n" . $hash . "\n" . $cert['fingerprint'] . "\n" . $created;
        if (!HttpSignature::verifyRaw($base, $proof, $cert['publicPem'])) {
            return null;
        }
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT id, connection_id FROM connect_pairing WHERE code_hash = ? AND used_at IS NULL AND expires_at > ? FOR UPDATE');
            $st->execute([$hash, $this->ts()]);
            $row = $st->fetch();
            if (!$row) {
                $this->pdo->rollBack();
                return null;
            }
            $this->pdo->prepare('UPDATE connect_pairing SET used_at = ? WHERE id = ?')->execute([$this->ts(), $row['id']]);
            $this->pdo->prepare("INSERT INTO connect_certs (connection_id, fingerprint, cert_pem, not_after, status, created_at) VALUES (?,?,?,?, 'current', ?)")
                ->execute([$row['connection_id'], $cert['fingerprint'], $cert['pem'], gmdate('Y-m-d H:i:s', $cert['notAfter']), $this->ts()]);
            $this->pdo->prepare("UPDATE connect_connections SET status = 'pending' WHERE id = ? AND status = 'pairing'")->execute([$row['connection_id']]);
            $this->pdo->commit();
        } catch (\Throwable) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return null; // z. B. Zertifikat gehört schon zu einer anderen Verbindung (UNIQUE)
        }
        return ['connection_id' => (int) $row['connection_id'], 'fingerprint' => $cert['fingerprint'], 'status' => 'pending'];
    }

    public function confirm(int $id): bool
    {
        $this->pdo->prepare("UPDATE connect_connections SET status = 'active' WHERE id = ? AND status = 'pending'")->execute([$id]);
        $st = $this->pdo->prepare('SELECT status FROM connect_connections WHERE id = ?');
        $st->execute([$id]);
        return $st->fetchColumn() === 'active';
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        $this->pdo->prepare($enabled
            ? "UPDATE connect_connections SET status = 'active' WHERE id = ? AND status = 'disabled'"
            : "UPDATE connect_connections SET status = 'disabled' WHERE id = ? AND status = 'active'")->execute([$id]);
    }

    /** Sofortiger Widerruf: wirkt bei der nächsten Anfrage, weil der Zustand pro Anfrage gelesen wird. */
    public function revoke(int $id): void
    {
        $this->pdo->prepare("UPDATE connect_connections SET status = 'revoked', revoked_at = ? WHERE id = ?")->execute([$this->ts(), $id]);
        $this->pdo->prepare("UPDATE connect_certs SET status = 'retired' WHERE connection_id = ?")->execute([$id]);
    }

    public function remove(int $id): void
    {
        $this->pdo->prepare('DELETE FROM connect_connections WHERE id = ?')->execute([$id]); // Zertifikate, Codes, Nonces per CASCADE
    }

    /** Nächstes Zertifikat vormerken (signiert mit dem noch gültigen alten Schlüssel, ADR-CONNECT-006). @return string|null Fingerabdruck */
    public function stageRenewal(int $id, string $certPem): ?string
    {
        $cert = Certificates::inspect($certPem, ($this->now)()->getTimestamp());
        if ($cert === null) {
            return null;
        }
        try {
            $this->pdo->prepare("DELETE FROM connect_certs WHERE connection_id = ? AND status = 'next'")->execute([$id]);
            $this->pdo->prepare("INSERT INTO connect_certs (connection_id, fingerprint, cert_pem, not_after, status, created_at) VALUES (?,?,?,?, 'next', ?)")
                ->execute([$id, $cert['fingerprint'], $cert['pem'], gmdate('Y-m-d H:i:s', $cert['notAfter']), $this->ts()]);
        } catch (\Throwable) {
            return null;
        }
        return $cert['fingerprint'];
    }

    /** Warnstufen in Tagen vor Ablauf (ADR-CONNECT-006). */
    public const WARN_DAYS = [60, 30, 7];

    /**
     * Ablaufende oder abgelaufene Verbindungszertifikate im Format von SecretInventory::check (für Admin-Übersicht und Notifier).
     * `stage` trennt die Nachrichten (d60, d30, d7, exp); `ref` ändert sich mit dem Zertifikat (nach Erneuerung gibt es neue Meldungen).
     * Nur aktive, wartende und deaktivierte Verbindungen mit gültigem aktuellen Zertifikat; widerrufene nie.
     * @return list<array{name:string,status:string,detail:string,days:int,ref:int,stage:string}>
     */
    public function expiryItems(): array
    {
        $rows = $this->pdo->query("SELECT c.name, k.fingerprint, k.not_after FROM connect_connections c JOIN connect_certs k ON k.connection_id = c.id AND k.status = 'current' WHERE c.status IN ('pending','active','disabled')")->fetchAll();
        $out = [];
        $now = ($this->now)()->getTimestamp();
        foreach ($rows as $r) {
            $days = (int) floor((strtotime($r['not_after'] . ' UTC') - $now) / 86400);
            $stage = $days < 0 ? 'exp' : ($days <= 7 ? 'd7' : ($days <= 30 ? 'd30' : ($days <= 60 ? 'd60' : '')));
            if ($stage === '') {
                continue;
            }
            $out[] = ['name' => 'Verbindung: ' . $r['name'], 'status' => in_array($stage, ['d7', 'exp'], true) ? 'critical' : 'warn',
                'detail' => $days < 0 ? 'Zertifikat abgelaufen seit ' . (-$days) . ' Tagen – erneuern oder neu koppeln' : "Zertifikat läuft in {$days} Tagen ab – in der Komponente erneuern",
                'days' => $days, 'ref' => (int) hexdec(substr($r['fingerprint'], 0, 12)), 'stage' => $stage];
        }
        return $out;
    }

    /** Anzahl Pool-Agenten ohne Verbindung (ADR-CONNECT-008). Fehlt die Pool-Tabelle (Migration 011), ist das Ergebnis 0. */
    public function poolPending(): int
    {
        try {
            return (int) $this->pdo->query('SELECT COUNT(*) FROM pool_agents p WHERE NOT EXISTS (SELECT 1 FROM connect_connections c WHERE c.legacy_pool_agent_id = p.id)')->fetchColumn();
        } catch (\PDOException) {
            return 0;
        }
    }

    /**
     * Migrationsassistent: legt je Pool-Agent eine Verbindung im Zustand „pairing“ an („Neu koppeln erforderlich“). Es werden keine Schlüssel,
     * Zertifikate oder Konfigurationen übernommen; der Pool bleibt unverändert. Wiederholbar (je Pool-Agent höchstens eine Verbindung).
     * @return array{created:int,skipped:int}
     */
    public function migratePool(string $adminOid): array
    {
        try {
            $agents = $this->pdo->query('SELECT id, name, kind FROM pool_agents ORDER BY id')->fetchAll();
        } catch (\PDOException) {
            return ['created' => 0, 'skipped' => 0];
        }
        $created = 0;
        $skipped = 0;
        $exists = $this->pdo->prepare('SELECT 1 FROM connect_connections WHERE legacy_pool_agent_id = ?');
        $ins = $this->pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at, legacy_pool_agent_id) VALUES (?,?, 'pairing', 'agent.claim,agent.result', ?, ?, ?)");
        foreach ($agents as $a) {
            $exists->execute([$a['id']]);
            if ($exists->fetchColumn()) {
                $skipped++;
                continue;
            }
            $type = in_array($a['kind'], ['research', 'mcp', 'crawler'], true) ? $a['kind'] : 'custom';
            $ins->execute([mb_substr('Pool: ' . $a['name'], 0, 80), $type, $adminOid, $this->ts(), $a['id']]);
            $created++;
        }
        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * Diagnose einer Verbindung (nur Metadaten): Zustand, Zertifikate, letzte Audit-Ereignisse und verständliche Hinweise.
     * Der Server kann sich nie selbst mit der Komponente verbinden (nur ausgehende Verbindungen); „Verbindungstest“ heißt deshalb:
     * letzter Kontakt, letzter Fehler, Zertifikatszustand und die letzten abgelehnten Anfragen.
     * @return array{conn:array<string,mixed>,certs:list<array<string,mixed>>,events:list<array<string,mixed>>,hints:list<array{level:string,text:string}>}|null
     */
    public function diagnose(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, name, type, status, scopes, version, last_seen_at, last_error, created_at, revoked_at, legacy_pool_agent_id, owner_oid, allowed_origin FROM connect_connections WHERE id = ?');
        $st->execute([$id]);
        $c = $st->fetch();
        if (!$c) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT fingerprint, status, not_after, created_at FROM connect_certs WHERE connection_id = ? ORDER BY id DESC LIMIT 10');
        $st->execute([$id]);
        $certs = $st->fetchAll();
        $st = $this->pdo->prepare('SELECT at_utc, type, outcome, detail FROM audit_events WHERE actor_oid = ? ORDER BY id DESC LIMIT 15');
        $st->execute(['connect:' . $id]);
        $events = $st->fetchAll();
        $now = ($this->now)()->getTimestamp();
        $h = [];
        $add = static function (string $level, string $text) use (&$h): void {
            $h[] = ['level' => $level, 'text' => $text];
        };
        match ($c['status']) {
            'pairing' => $add('warn', 'Wartet auf Kopplung: Kopplungscode erzeugen und in der Komponente eingeben (15 Minuten gültig).'),
            'pending' => $add('warn', 'Gekoppelt, aber noch nicht bestätigt: Fingerabdruck prüfen und „Bestätigen“ wählen. Bis dahin hat die Verbindung keine Rechte.'),
            'disabled' => $add('warn', 'Deaktiviert: Anfragen werden abgelehnt.'),
            'revoked' => $add('error', 'Widerrufen: Anfragen werden abgelehnt. Mit „Neu koppeln“ lässt sich eine neue Kopplung vorbereiten.'),
            default => null,
        };
        if ($c['status'] === 'active') {
            if ($c['last_seen_at'] === null) {
                $add('warn', 'Aktiv, aber noch nie kontaktiert: Läuft die Komponente und erreicht sie diese Adresse? Uhr des Geräts prüfen (±2 Minuten).');
            } else {
                $age = $now - (int) strtotime($c['last_seen_at'] . ' UTC');
                $add($age > 3600 ? 'warn' : 'ok', 'Letzter Kontakt vor ' . ($age < 120 ? $age . ' Sekunden' : ($age < 7200 ? intdiv($age, 60) . ' Minuten' : intdiv($age, 3600) . ' Stunden')) . '.');
            }
        }
        foreach ($certs as $k) {
            if ($k['status'] === 'current') {
                $days = (int) floor((strtotime($k['not_after'] . ' UTC') - $now) / 86400);
                $add($days < 0 ? 'error' : ($days <= 30 ? 'warn' : 'ok'), $days < 0 ? 'Zertifikat abgelaufen.' : "Zertifikat gültig, läuft in {$days} Tagen ab.");
            }
        }
        $denied = array_filter($events, static fn($e) => $e['outcome'] === 'denied');
        if ($denied) {
            $add('warn', count($denied) . ' abgelehnte Anfrage(n) in den letzten Ereignissen – Gründe stehen unten.');
        }
        if ($c['last_error']) {
            $add('warn', 'Letzter Fehler der Komponente: ' . $c['last_error']);
        }
        return ['conn' => $c, 'certs' => $certs, 'events' => $events, 'hints' => $h];
    }

    /** Funktionen (Scopes) einer Verbindung ändern; nur bekannte Scopes. Wirkt ab der nächsten Anfrage. */
    public function setScopes(int $id, array $scopes): void
    {
        $st = $this->pdo->prepare('SELECT type FROM connect_connections WHERE id = ?');
        $st->execute([$id]);
        $type = $st->fetchColumn();
        if (!is_string($type) || !isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('Verbindung unbekannt.');
        }
        $allowed = array_values(array_intersect(array_keys(self::SCOPES), array_map('strval', $scopes), self::TYPES[$type][1]));
        $this->pdo->prepare('UPDATE connect_connections SET scopes = ? WHERE id = ?')->execute([implode(',', $allowed), $id]);
    }

    /**
     * Ordnet eine Author-App-Verbindung einer menschlichen Identität (Autor/Redakteur laut letzter Anmeldung) und einer Browser-Origin zu.
     * @throws \InvalidArgumentException
     */
    public function setOwner(int $id, string $oid, string $origin): void
    {
        $st = $this->pdo->prepare('SELECT type FROM connect_connections WHERE id = ?');
        $st->execute([$id]);
        if ($st->fetchColumn() !== 'author_app') {
            throw new \InvalidArgumentException('Nur für Author-App-Verbindungen.');
        }
        $oid = trim($oid);
        if ($oid !== '' && !$this->isAuthor($oid)) {
            throw new \InvalidArgumentException('Die Identität ist unbekannt oder hat keine Autoren-/Redakteursrolle.');
        }
        $origin = trim($origin);
        if ($origin !== '' && self::normalizeOrigin($origin) === null) {
            throw new \InvalidArgumentException('Origin muss https://host[:port] sein (lokal auch http://localhost oder http://127.0.0.1).');
        }
        $this->pdo->prepare('UPDATE connect_connections SET owner_oid = ?, allowed_origin = ? WHERE id = ?')
            ->execute([$oid === '' ? null : $oid, $origin === '' ? null : self::normalizeOrigin($origin), $id]);
    }

    /** Nur exakte Origins (Schema, Host, Port), kein Pfad, keine Wildcards, kein Userinfo. */
    public static function normalizeOrigin(string $o): ?string
    {
        $p = parse_url($o);
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || isset($p['user'], $p['pass'], $p['query'], $p['fragment']) || (($p['path'] ?? '') !== '' && $p['path'] !== '/')) {
            return null;
        }
        $host = strtolower($p['host']);
        $local = in_array($host, ['localhost', '127.0.0.1'], true);
        if (!($p['scheme'] === 'https' || ($p['scheme'] === 'http' && $local)) || str_contains($host, '*') || !preg_match('/^[a-z0-9.-]+$/', $host)) {
            return null;
        }
        return $p['scheme'] . '://' . $host . (isset($p['port']) ? ':' . (int) $p['port'] : '');
    }

    private function isAuthor(string $oid): bool
    {
        $st = $this->pdo->prepare('SELECT roles FROM known_users WHERE oid = ?');
        $st->execute([$oid]);
        $roles = array_filter(explode(',', (string) $st->fetchColumn()));
        return (bool) array_intersect($roles, ['BlogSite.Author', 'BlogSite.Editor']);
    }

    /** Eigentümer einer aktiven Author-App-Verbindung, nur solange er laut letzter Anmeldung noch Autor/Redakteur ist. */
    public function ownerOf(int $connectionId): ?string
    {
        $st = $this->pdo->prepare("SELECT owner_oid FROM connect_connections WHERE id = ? AND type = 'author_app'");
        $st->execute([$connectionId]);
        $oid = $st->fetchColumn();
        return is_string($oid) && $oid !== '' && $this->isAuthor($oid) ? $oid : null;
    }

    /** CORS: ob diese Origin bei einer nicht widerrufenen Verbindung eingetragen ist (exakter Vergleich). */
    public function originAllowed(string $origin): bool
    {
        $o = self::normalizeOrigin($origin);
        if ($o === null || $o !== $origin) {
            return false;
        }
        $st = $this->pdo->prepare("SELECT 1 FROM connect_connections WHERE allowed_origin = ? AND status IN ('pending','active') LIMIT 1");
        $st->execute([$o]);
        return (bool) $st->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public function list(): array
    {
        return $this->pdo->query("SELECT c.id, c.name, c.type, c.status, c.scopes, c.version, c.last_seen_at, c.last_error, c.created_at,
            (SELECT MIN(k.not_after) FROM connect_certs k WHERE k.connection_id = c.id AND k.status IN ('current','next')) AS cert_until,
            (SELECT k.fingerprint FROM connect_certs k WHERE k.connection_id = c.id AND k.status = 'current' LIMIT 1) AS fingerprint, c.legacy_pool_agent_id
            FROM connect_connections c ORDER BY c.id DESC")->fetchAll();
    }
}
