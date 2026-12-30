<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use PDO;

/**
 * Control Plane (ADR-PLATFORM-001..005): gewünschte Konfiguration (Desired State) je Runtime.
 * Workloads, Zuweisungen mit Epoche, Providerprofile (nur Secret-Referenzen), Runtime-Benutzer.
 * Das Paket ist ein kanonischer JSON-Text; die Prüfsumme ist SHA-256 über genau diesen Text. Es enthält nie Secrets, Schlüssel oder private Inhalte.
 */
final class ConfigService
{
    public const KINDS = ['openai', 'anthropic', 'google', 'foundry', 'research', 'crawler', 'mcp_gateway', 'source_watch', 'custom'];
    public const PROVIDERS = ['mock', 'direct', 'anthropic', 'openai', 'google', 'azure-foundry'];
    public const USER_ROLES = ['admin', 'operator', 'viewer'];
    private const KEY = '/^[a-z0-9][a-z0-9-]{1,26}$/';
    private const SCHEDULE_KINDS = ['manual', 'interval', 'daily', 'weekly', 'cron', 'event'];
    private const ALLOWED = ['name', 'description', 'task', 'instructions', 'provider', 'provider_profile', 'model', 'tools', 'maxCostEur', 'maxRuntimeSeconds', 'review', 'privateContentToProvider', 'schedule', 'recipients', 'catchupMinutes', 'maxAttempts', 'concurrency', 'maxCostEurPerDay', 'component', 'monitor', 'delivery', 'catalogs', 'research'];

    /** Entfallene Quellenfelder (ADR-CATALOG-012): externe Informationen kommen nur noch über Catalogs. */
    public const LEGACY_SOURCE_KEYS = ['sources', 'webSearch', 'catalogMode'];

    /** Entfernt entfallene Quellenfelder aus gespeicherten Definitionen (z. B. beim Duplizieren). @param array<string,mixed> $d @return array<string,mixed> */
    public static function stripLegacy(array $d): array
    {
        foreach (self::LEGACY_SOURCE_KEYS as $k) {
            unset($d[$k]);
        }
        return $d;
    }

    /** Komponententypen (ADR-PLATFORM-011): Monitore brauchen eine Ziel-URL, MCP-Typen Werkzeuge. */
    public const COMPONENTS = ['research' => 'KI-Recherche', 'declarative' => 'Declarative Agent', 'mcp-worker' => 'MCP-Redaktionsworker', 'mcp-workflow' => 'MCP-Workflow', 'rss' => 'RSS-/Atom-Monitor', 'web-monitor' => 'Webseiten-Monitor', 'api-monitor' => 'API-Monitor', 'crawler' => 'Crawler', 'custom' => 'Benutzerdefiniert'];
    public const MONITORS = ['rss', 'web-monitor', 'api-monitor', 'crawler'];

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Prüft und normalisiert eine Workload-Definition (der Agent prüft zusätzlich streng). @param array<string,mixed> $d @return array<string,mixed> @throws \InvalidArgumentException */
    public static function validateDefinition(array $d): array
    {
        $e = [];
        foreach (self::LEGACY_SOURCE_KEYS as $k) { // leere Altwerte werden verworfen, belegte abgelehnt
            if (array_key_exists($k, $d) && !empty($d[$k])) {
                $e[] = "{$k} entfällt: externe Quellen nur über Catalogs (ADR-CATALOG-012)";
            }
        }
        $d = self::stripLegacy($d);
        foreach (array_keys($d) as $k) {
            if (!in_array($k, self::ALLOWED, true)) {
                $e[] = "Unbekanntes Feld: {$k}"; // u. a. kein „publish“, kein „code“, keine Schlüssel
            }
        }
        $str = static function (string $k, int $max, bool $req = true) use ($d, &$e): void {
            if (!isset($d[$k]) || $d[$k] === '') {
                if ($req) {
                    $e[] = "{$k} fehlt";
                }
            } elseif (!is_string($d[$k]) || mb_strlen($d[$k]) > $max) {
                $e[] = "{$k} ungültig";
            }
        };
        $str('name', 80);
        $str('task', 200);
        $str('instructions', 8000);
        $str('description', 500, false);
        $str('model', 80, false);
        if (!in_array($d['provider'] ?? null, self::PROVIDERS, true)) {
            $e[] = 'provider ungültig';
        }
        if (isset($d['provider_profile']) && (!is_string($d['provider_profile']) || preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $d['provider_profile']) !== 1)) {
            $e[] = 'provider_profile ungültig';
        }
        foreach (['tools' => 100] as $k => $max) {
            if (isset($d[$k]) && (!is_array($d[$k]) || !array_is_list($d[$k]) || count($d[$k]) > 50 || array_filter($d[$k], static fn($x) => !is_string($x) || $x === '' || strlen($x) > $max))) {
                $e[] = "{$k} ungültig";
            }
        }
        if (isset($d['catalogs']) && (!is_array($d['catalogs']) || !array_is_list($d['catalogs']) || count($d['catalogs']) > 10 || array_filter($d['catalogs'], static fn($x) => !is_string($x) || preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $x) !== 1))) {
            $e[] = 'catalogs ungültig (höchstens 10 Catalog-IDs)';
        }
        foreach ((is_array($d['tools'] ?? null) ? $d['tools'] : []) as $t) {
            if (is_string($t) && $t !== '' && preg_match('#^[a-z0-9_-]{1,40}/[\w.\-]{1,64}$#', $t) !== 1) {
                $e[] = 'Werkzeug „' . mb_substr($t, 0, 40) . '“ hat das falsche Format. Erlaubt ist server/werkzeug, z. B. blog/article_search – das Feld leer lassen, wenn keine MCP-Werkzeuge gebraucht werden';
                break;
            }
        }
        $num = static function (string $k, float $lo, float $hi) use ($d, &$e): void {
            if (isset($d[$k]) && (!(is_int($d[$k]) || is_float($d[$k])) || $d[$k] < $lo || $d[$k] > $hi)) {
                $e[] = "{$k} außerhalb {$lo}–{$hi}";
            }
        };
        $num('maxCostEur', 0, 100);
        $num('maxRuntimeSeconds', 10, 3600);
        $num('catchupMinutes', 0, 1440);
        $num('maxAttempts', 1, 10);
        $num('concurrency', 1, 5);
        $num('maxCostEurPerDay', 0, 1000);
        if (isset($d['schedule'])) {
            $s = $d['schedule'];
            if (!is_array($s) || !in_array($s['kind'] ?? null, self::SCHEDULE_KINDS, true)) {
                $e[] = 'Zeitplan: Art ungültig';
            } else {
                if (isset($s['timezone']) && (!is_string($s['timezone']) || !in_array($s['timezone'], \DateTimeZone::listIdentifiers(), true))) {
                    $e[] = 'Zeitplan: Zeitzone ungültig';
                }
                if ($s['kind'] === 'interval' && (!is_int($s['minutes'] ?? null) || $s['minutes'] < 5 || $s['minutes'] > 1440)) {
                    $e[] = 'Zeitplan: Intervall 5–1440 Minuten';
                }
                if (in_array($s['kind'], ['daily', 'weekly'], true) && (!is_string($s['time'] ?? null) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s['time']) !== 1)) {
                    $e[] = 'Zeitplan: Uhrzeit HH:MM nötig';
                }
                if ($s['kind'] === 'weekly' && (!is_int($s['weekday'] ?? null) || $s['weekday'] < 1 || $s['weekday'] > 7)) {
                    $e[] = 'Zeitplan: Wochentag 1–7';
                }
                if ($s['kind'] === 'cron' && (!is_string($s['cron'] ?? null) || count(preg_split('/\s+/', trim($s['cron'])) ?: []) !== 5)) {
                    $e[] = 'Zeitplan: Cron mit fünf Feldern nötig';
                }
            }
        }
        if (isset($d['recipients']) && (!is_array($d['recipients']) || !array_is_list($d['recipients']) || count($d['recipients']) > 10
            || array_filter($d['recipients'], static fn($r) => !is_string($r) || preg_match('/^age1[02-9ac-hj-np-z]{58}$/', $r) !== 1))) {
            $e[] = 'recipients: nur öffentliche age-Schlüssel';
        }
        if (isset($d['delivery']) && !in_array($d['delivery'], ['plain', 'encrypted'], true)) {
            $e[] = 'delivery: plain oder encrypted';
        }
        $comp = $d['component'] ?? 'custom';
        if (isset($d['research'])) {
            try {
                $d['research'] = ResearchProfile::validate(is_array($d['research']) ? $d['research'] : []);
                if (!empty($d['research']['webSearch']) && !in_array((string) ($d['provider'] ?? ''), ResearchProfile::WEBSEARCH_PROVIDERS, true)) {
                    $e[] = 'research.webSearch: KI-Websuche gibt es nur mit den Anbietern ' . implode(', ', array_map(static fn($p) => '„' . $p . '“', ResearchProfile::WEBSEARCH_PROVIDERS));
                }
                if ($d['research']['mode'] === 'batch_only' && !in_array((string) ($d['provider'] ?? ''), ResearchProfile::BATCH_PROVIDERS, true)) {
                    $e[] = 'research.mode: „Ausschließlich Batch“ wird für den Anbieter „' . (string) ($d['provider'] ?? '') . '“ noch nicht unterstützt – „Batch bevorzugen“ oder „Live“ wählen';
                }
                if ($d['research']['mode'] === 'batch_only' && !empty($d['research']['webSearch'])) {
                    $e[] = 'research.mode: „Ausschließlich Batch“ und KI-Websuche schließen sich aus (die Websuche läuft nur live)';
                }
            } catch (\InvalidArgumentException $x) {
                $e[] = $x->getMessage();
            }
        }
        if ($comp === 'research') { // Recherche: Informationen nur aus Catalogs, keine Werkzeuge als Quelle
            if (empty($d['catalogs'])) {
                $e[] = 'Eine KI-Recherche braucht mindestens einen Catalog';
            }
            if (!empty($d['tools'])) {
                $e[] = 'Eine KI-Recherche nutzt keine Werkzeuge als Quelle (nur Catalogs)';
            }
        }
        if (!is_string($comp) || !isset(self::COMPONENTS[$comp])) {
            $e[] = 'component ungültig';
        } elseif (in_array($comp, self::MONITORS, true)) {
            $m = $d['monitor'] ?? null;
            $url = is_array($m) && is_string($m['url'] ?? null) ? $m['url'] : '';
            if (!is_array($m) || preg_match('#^https://[^\s/@]+(/\S*)?$#', $url) !== 1 || strlen($url) > 300) {
                $e[] = 'monitor.url: https-Adresse erforderlich';
            }
            foreach (['include', 'exclude'] as $f) {
                if (isset($m[$f]) && (!is_array($m[$f]) || count($m[$f]) > 20 || array_filter($m[$f], static fn($x) => !is_string($x) || $x === '' || mb_strlen($x) > 60))) {
                    $e[] = "monitor.{$f} ungültig";
                }
            }
        } elseif ($comp === 'mcp-workflow' && empty($d['tools'])) {
            $e[] = 'Ein MCP-Workflow braucht mindestens ein Werkzeug (Server/Werkzeug)';
        }
        if (($d['review'] ?? null) !== true) {
            $e[] = 'review muss true sein (Agenten veröffentlichen nie)';
        }
        if (isset($d['privateContentToProvider']) && $d['privateContentToProvider'] !== false) {
            $e[] = 'Private Inhalte an Provider sind nicht zulässig';
        }
        if ($e) {
            throw new \InvalidArgumentException(implode('; ', $e));
        }
        $d['tools'] ??= [];
        $d['recipients'] = array_values(array_unique($d['recipients'] ?? []));
        $d['schedule'] ??= ['kind' => 'manual'];
        return $d;
    }

    /** @param array<string,mixed> $def @return array{id:int,version:int,created:bool} @throws \InvalidArgumentException */
    public function saveWorkload(string $key, string $kind, string $name, array $def, ?string $by): array
    {
        if (preg_match(self::KEY, $key) !== 1) {
            throw new \InvalidArgumentException('Kennung: 2–27 Zeichen a–z, 0–9, Bindestrich.');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Komponententyp unbekannt.');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw new \InvalidArgumentException('Name: 1–80 Zeichen.');
        }
        $def = self::validateDefinition($def);
        if (isset($def['provider_profile'])) {
            $st = $this->pdo->prepare('SELECT 1 FROM provider_profiles WHERE name = ? AND enabled = 1');
            $st->execute([$def['provider_profile']]);
            if ($st->fetchColumn() === false) {
                throw new \InvalidArgumentException('Providerprofil unbekannt oder deaktiviert.');
            }
        }
        $json = self::canonical($def);
        $t = $this->ts();
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT id, current_version FROM workloads WHERE workload_key = ? FOR UPDATE');
            $st->execute([$key]);
            $row = $st->fetch();
            if ($row) {
                $id = (int) $row['id'];
                $v = (int) $row['current_version'] + 1;
                $this->pdo->prepare('UPDATE workloads SET current_version = ?, name = ?, kind = ? WHERE id = ?')->execute([$v, $name, $kind, $id]);
            } else {
                $this->pdo->prepare('INSERT INTO workloads (workload_key, kind, name, enabled, current_version, created_by, created_at) VALUES (?,?,?,1,1,?,?)')->execute([$key, $kind, $name, $by, $t]);
                $id = (int) $this->pdo->lastInsertId();
                $v = 1;
            }
            $this->pdo->prepare('INSERT INTO workload_versions (workload_id, version_no, definition, checksum, created_by, created_at) VALUES (?,?,?,?,?,?)')->execute([$id, $v, $json, hash('sha256', $json), $by, $t]);
            $this->pdo->commit();
            return ['id' => $id, 'version' => $v, 'created' => $row === false];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function setEnabled(int $workloadId, bool $on): void
    {
        $this->pdo->prepare('UPDATE workloads SET enabled = ? WHERE id = ?')->execute([$on ? 1 : 0, $workloadId]);
    }

    /**
     * Weist einen Workload einer Runtime zu. Ist er schon aktiv auf einer anderen Runtime, beginnt eine Übergabe: die alte Runtime verliert ihn im Paket,
     * die neue wird erst aktiv, wenn die alte `released` meldet (oder mit $force). @return 'active'|'pending'|'unchanged'
     * @throws \InvalidArgumentException
     */
    public function assign(int $workloadId, int $conn, bool $force = false): string
    {
        $st = $this->pdo->prepare("SELECT status, type FROM connect_connections WHERE id = ?");
        $st->execute([$conn]);
        $c = $st->fetch();
        if (!$c || $c['status'] === 'revoked' || !in_array('agent.sync', explode(',', (string) $this->scopes($conn)), true)) {
            throw new \InvalidArgumentException('Runtime nicht verfügbar oder ohne Funktion „agent.sync“.');
        }
        $t = $this->ts();
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM workloads WHERE id = ? FOR UPDATE')->execute([$workloadId]);
            $rows = $this->pdo->prepare("SELECT id, connection_id, epoch, state FROM workload_assignments WHERE workload_id = ? AND state <> 'released' ORDER BY id");
            $rows->execute([$workloadId]);
            $open = $rows->fetchAll();
            $me = $this->pdo->prepare('SELECT COALESCE(MAX(epoch),0) FROM workload_assignments WHERE workload_id = ?');
            $me->execute([$workloadId]);
            $maxEpoch = (int) $me->fetchColumn();
            foreach ($open as $a) {
                if ((int) $a['connection_id'] === $conn && in_array($a['state'], ['active', 'pending'], true)) {
                    $this->pdo->rollBack();
                    return 'unchanged';
                }
            }
            $holder = array_values(array_filter($open, static fn($a) => in_array($a['state'], ['active', 'handover'], true)));
            $state = 'active';
            foreach ($open as $a) { // frühere, nicht abgeschlossene Zuweisungen auf anderen Runtimes
                if ($a['state'] === 'pending') {
                    $this->pdo->prepare("UPDATE workload_assignments SET state = 'released', changed_at = ? WHERE id = ?")->execute([$t, $a['id']]);
                }
            }
            if ($holder !== []) {
                foreach ($holder as $h) {
                    $this->pdo->prepare('UPDATE workload_assignments SET state = ?, changed_at = ? WHERE id = ?')->execute([$force ? 'released' : 'handover', $t, $h['id']]);
                }
                $state = $force ? 'active' : 'pending';
            }
            $this->pdo->prepare('INSERT INTO workload_assignments (workload_id, connection_id, epoch, state, created_at, changed_at) VALUES (?,?,?,?,?,?)')->execute([$workloadId, $conn, $maxEpoch + 1, $state, $t, $t]);
            $this->pdo->commit();
            return $state;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Entfernt einen Workload kontrolliert von seiner Runtime: Übergabe ohne Ziel; die Runtime meldet `released`. */
    public function unassign(int $workloadId, bool $force = false): void
    {
        $this->pdo->prepare('UPDATE workload_assignments SET state = ?, changed_at = ? WHERE workload_id = ? AND state IN (\'active\',\'pending\',\'handover\')')
            ->execute([$force ? 'released' : 'handover', $this->ts(), $workloadId]);
        $this->pdo->prepare("UPDATE workload_assignments SET state = 'released' WHERE workload_id = ? AND state = 'pending'")->execute([$workloadId]);
    }

    private function scopes(int $conn): ?string
    {
        $st = $this->pdo->prepare('SELECT scopes FROM connect_connections WHERE id = ?');
        $st->execute([$conn]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /** Meldung einer Runtime: Workloads sind beendet und freigegeben. Aktiviert wartende Nachfolger. @param list<array{key:string,epoch:int}> $released */
    public function markReleased(int $conn, array $released): void
    {
        $t = $this->ts();
        foreach ($released as $r) {
            $st = $this->pdo->prepare("SELECT a.id, a.workload_id FROM workload_assignments a JOIN workloads w ON w.id = a.workload_id WHERE a.connection_id = ? AND w.workload_key = ? AND a.epoch = ? AND a.state = 'handover'");
            $st->execute([$conn, $r['key'], $r['epoch']]);
            $a = $st->fetch();
            if (!$a) {
                continue;
            }
            $this->pdo->prepare("UPDATE workload_assignments SET state = 'released', changed_at = ? WHERE id = ?")->execute([$t, $a['id']]);
            $this->pdo->prepare("UPDATE workload_assignments SET state = 'active', changed_at = ? WHERE workload_id = ? AND state = 'pending' ORDER BY id LIMIT 1")->execute([$t, $a['workload_id']]);
        }
    }

    /** Darf diese Runtime für den Schlüssel Läufe melden? Lokale Agenten (kein zentraler Workload) immer; zentrale nur in aktiver oder auslaufender Zuweisung. */
    public function mayDeliver(int $conn, string $key): bool
    {
        $st = $this->pdo->prepare('SELECT id FROM workloads WHERE workload_key = ?');
        $st->execute([$key]);
        $w = $st->fetchColumn();
        if ($w === false) {
            return true;
        }
        $a = $this->pdo->prepare("SELECT 1 FROM workload_assignments WHERE workload_id = ? AND connection_id = ? AND state IN ('active','handover')");
        $a->execute([(int) $w, $conn]);
        if ($a->fetchColumn() !== false) {
            return true;
        }
        $any = $this->pdo->prepare('SELECT 1 FROM workload_assignments WHERE workload_id = ?');
        $any->execute([(int) $w]);
        return $any->fetchColumn() === false; // nie zugewiesen: wie lokal
    }

    /**
     * Secret-Referenzen sind nur Namen. Zulässig: Umgebungsvariablen-Stil in Großbuchstaben (GOOGLE_API_KEY, OPENAI_API_KEY, AZURE_AI_API_KEY)
     * und das ältere Kleinschreibungs-Schema (openai-main). Zeichenfolgen, die wie ein Schlüssel aussehen, werden abgelehnt.
     */
    public static function validSecretRef(string $ref): bool
    {
        if (preg_match('/\d{8,}/', $ref) === 1) {
            return false;
        }
        if (preg_match('/^[A-Z][A-Z0-9_]{2,63}$/', $ref) === 1) {
            return true;
        }
        return preg_match('/^[a-z0-9][a-z0-9_-]{1,23}$/', $ref) === 1 && preg_match('/^(sk|pk|key|token|ghp|xox)[-_]/', $ref) !== 1;
    }

    /** @param array<string,mixed> $in */
    public function saveProvider(string $name, string $provider, ?string $model, array $endpoints, ?string $secretRef, ?float $maxCostEur): int
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $name) !== 1 || !in_array($provider, self::PROVIDERS, true)) {
            throw new \InvalidArgumentException('Name oder Anbieter ungültig.');
        }
        if ($secretRef !== null && $secretRef !== '' && !self::validSecretRef($secretRef)) {
            throw new \InvalidArgumentException('Secret-Referenz: nur ein Name wie GOOGLE_API_KEY oder openai-main, kein Schlüssel.');
        }
        foreach ($endpoints as $u) {
            $p = parse_url((string) $u);
            if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || !isset($p['host']) || strlen((string) $u) > 200) {
                throw new \InvalidArgumentException('Endpunkte: nur https ohne Benutzerinfo.');
            }
        }
        if ($model !== null && ($model === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,79}$/', $model) !== 1)) {
            $model = null;
        }
        $this->pdo->prepare('INSERT INTO provider_profiles (name, provider, model, endpoints, secret_ref, max_cost_eur, enabled, created_at) VALUES (?,?,?,?,?,?,1,?)
            ON DUPLICATE KEY UPDATE provider = VALUES(provider), model = VALUES(model), endpoints = VALUES(endpoints), secret_ref = VALUES(secret_ref), max_cost_eur = VALUES(max_cost_eur)')
            ->execute([$name, $provider, $model, json_encode(array_values($endpoints), JSON_UNESCAPED_SLASHES), $secretRef !== '' ? $secretRef : null, $maxCostEur, $this->ts()]);
        $st = $this->pdo->prepare('SELECT id FROM provider_profiles WHERE name = ?');
        $st->execute([$name]);
        return (int) $st->fetchColumn();
    }

    public function setUser(int $conn, string $oid, string $role, ?string $by): void
    {
        if (!in_array($role, self::USER_ROLES, true) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $oid) !== 1) {
            throw new \InvalidArgumentException('Benutzer oder Rolle ungültig.');
        }
        $this->pdo->prepare('INSERT INTO runtime_users (connection_id, oid, role, created_by, created_at) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE role = VALUES(role)')->execute([$conn, $oid, $role, $by, $this->ts()]);
    }

    public function removeUser(int $conn, string $oid): void
    {
        $this->pdo->prepare('DELETE FROM runtime_users WHERE connection_id = ? AND oid = ?')->execute([$conn, $oid]);
    }

    // ---- Öffentliche Empfängerschlüssel (ADR-UX-005) -------------------------------------------------------------------------------

    private const AGE_KEY = '/^age1[02-9ac-hj-np-z]{58}$/';

    /** @return list<array<string,mixed>> mit Anzahl der Komponenten, die den Schlüssel verwenden */
    public function recipients(): array
    {
        $rows = $this->pdo->query('SELECT id, name, public_key, fingerprint, status, created_at FROM age_recipients ORDER BY status, name')->fetchAll();
        $use = [];
        foreach ($this->listWorkloads() as $w) {
            foreach ((array) (json_decode((string) ($w['definition'] ?? ''), true)['recipients'] ?? []) as $k) {
                $use[$k][] = (string) $w['name'];
            }
        }
        foreach ($rows as &$r) {
            $r['used_by'] = $use[$r['public_key']] ?? [];
        }
        return $rows;
    }

    public static function fingerprint(string $key): string
    {
        return implode('-', str_split(substr(hash('sha256', $key), 0, 16), 4));
    }

    public function addRecipient(string $name, string $key, ?string $by): int
    {
        $name = trim($name);
        $key = trim($key);
        if ($name === '' || mb_strlen($name) > 60) {
            throw new \InvalidArgumentException('Bitte einen Anzeigenamen (höchstens 60 Zeichen) angeben.');
        }
        if (preg_match(self::AGE_KEY, $key) !== 1) {
            throw new \InvalidArgumentException('Das ist kein öffentlicher age-Schlüssel (er beginnt mit „age1“). Einen privaten Schlüssel (AGE-SECRET-KEY-…) niemals hier eintragen.');
        }
        try {
            $this->pdo->prepare('INSERT INTO age_recipients (name, public_key, fingerprint, created_by, created_at) VALUES (?,?,?,?,?)')->execute([$name, $key, str_replace('-', '', self::fingerprint($key)), $by, $this->ts()]);
        } catch (\PDOException) {
            throw new \InvalidArgumentException('Name oder Schlüssel ist bereits vorhanden.');
        }
        return (int) $this->pdo->lastInsertId();
    }

    /** @param list<int> $ids @return list<string> öffentliche Schlüssel aktiver Empfänger */
    public function recipientKeys(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $st = $this->pdo->prepare("SELECT public_key FROM age_recipients WHERE status = 'active' AND id = ?");
        $keys = [];
        foreach ($ids as $id) {
            $st->execute([(int) $id]);
            $k = $st->fetchColumn();
            if (is_string($k) && $k !== '') {
                $keys[] = $k;
            }
        }
        return $keys;
    }

    public function retireRecipient(int $id): void
    {
        $this->pdo->prepare("UPDATE age_recipients SET status = 'retired' WHERE id = ?")->execute([$id]);
    }

    /**
     * Schlüsselrotation: legt den neuen Empfänger an, ersetzt den alten Schlüssel in allen Komponenten (neue Versionen) und stilllegt den alten.
     * Die Runtimes übernehmen den Wechsel erst nach lokaler Freigabe (ADR-PLATFORM-009).
     * @return int Anzahl geänderter Komponenten
     */
    public function rotateRecipient(int $oldId, string $newName, string $newKey, ?string $by): int
    {
        $st = $this->pdo->prepare('SELECT public_key FROM age_recipients WHERE id = ?');
        $st->execute([$oldId]);
        $old = $st->fetchColumn();
        if ($old === false) {
            throw new \InvalidArgumentException('Empfänger unbekannt.');
        }
        $this->addRecipient($newName, $newKey, $by);
        $n = 0;
        foreach ($this->listWorkloads() as $w) {
            $def = json_decode((string) ($w['definition'] ?? ''), true) ?: [];
            if (!in_array($old, (array) ($def['recipients'] ?? []), true)) {
                continue;
            }
            $def['recipients'] = array_values(array_unique(array_map(static fn($k) => $k === $old ? trim($newKey) : $k, (array) $def['recipients'])));
            $this->saveWorkload((string) $w['workload_key'], (string) $w['kind'], (string) $w['name'], self::stripLegacy($def), $by);
            $n++;
        }
        $this->retireRecipient($oldId);
        return $n;
    }

    /** @return list<array<string,mixed>> Komponenten mit aktueller Zuweisung (aktiv/wartend/in Übergabe). */
    public function listWorkloads(bool $archived = false): array
    {
        $st = $this->pdo->prepare("SELECT w.archived_at, w.id, w.workload_key, w.kind, w.name, w.enabled, w.current_version,
            (SELECT a.connection_id FROM workload_assignments a WHERE a.workload_id = w.id AND a.state = 'active' LIMIT 1) AS active_conn,
            (SELECT a.connection_id FROM workload_assignments a WHERE a.workload_id = w.id AND a.state = 'pending' LIMIT 1) AS pending_conn,
            (SELECT a.connection_id FROM workload_assignments a WHERE a.workload_id = w.id AND a.state = 'handover' LIMIT 1) AS handover_conn,
            (SELECT v.definition FROM workload_versions v WHERE v.workload_id = w.id AND v.version_no = w.current_version) AS definition
            FROM workloads w WHERE (w.archived_at IS NULL) <> ? ORDER BY w.name");
        $st->execute([$archived ? 1 : 0]);
        return $st->fetchAll();
    }

    /**
     * Ist die aktuelle Version der Komponente beim Agent angekommen? Nur dann ist ein sofortiger Lauf sinnvoll.
     * @return array{ok:bool,conn:int,reason:string,state?:string}
     */
    public function deployState(string $key): array
    {
        $st = $this->pdo->prepare("SELECT w.current_version, a.connection_id, rt.reported_at, rt.config_state, rt.config_error, rt.applied_version, rd.version AS desired_version, ag.current_version AS agent_version
            FROM workloads w JOIN workload_assignments a ON a.workload_id = w.id AND a.state = 'active'
            LEFT JOIN connect_runtime rt ON rt.connection_id = a.connection_id
            LEFT JOIN runtime_desired rd ON rd.connection_id = a.connection_id
            LEFT JOIN agents ag ON ag.connection_id = a.connection_id AND ag.local_key = w.workload_key
            WHERE w.workload_key = ? LIMIT 1");
        $st->execute([$key]);
        $r = $st->fetch();
        if (!$r) {
            return ['ok' => false, 'conn' => 0, 'reason' => 'Die Komponente ist keiner Runtime zugewiesen.'];
        }
        $conn = (int) $r['connection_id'];
        $want = (int) $r['current_version'];
        if ($r['agent_version'] === null) {
            return ['ok' => false, 'conn' => $conn, 'reason' => 'Der Agent hat die Komponente noch nicht gemeldet. Sie ist noch nicht auf dem Agent angekommen – nach der nächsten Synchronisation erneut versuchen.'];
        }
        // Der Agent zaehlt lokale Versionen selbst; massgeblich ist bei zentraler Verwaltung das Konfigurationspaket.
        $pkgDone = (string) $r['config_state'] === 'synced' && $r['desired_version'] !== null && (int) $r['applied_version'] >= (int) $r['desired_version'];
        if (!$pkgDone && (int) $r['agent_version'] < $want) {
            $why = match ((string) $r['config_state']) {
                'error' => ' Der Agent hat das neue Konfigurationspaket abgelehnt (Fehler: ' . ((string) $r['config_error'] ?: 'unbekannt') . '). Meist kennt das Agent-Programm neue Felder noch nicht – Agent-Paket aktualisieren.',
                'pending_approval' => ' Das Paket wartet auf die lokale Freigabe am Agent (Agent-Oberfläche, Konfiguration übernehmen).',
                default => ' Der Agent übernimmt es bei der nächsten Synchronisation (gewünscht: Paket ' . (int) $r['desired_version'] . ', angewendet: ' . (int) $r['applied_version'] . ').',
            };
            return ['ok' => false, 'conn' => $conn, 'state' => (string) $r['config_state'], 'reason' => 'Die aktuelle Version ' . $want . ' ist noch nicht auf dem Agent (dort läuft Version ' . (int) $r['agent_version'] . ').' . $why];
        }
        $seen = $r['reported_at'] !== null ? strtotime((string) $r['reported_at'] . ' UTC') : false;
        if ($seen === false || ($this->now)()->getTimestamp() - $seen > 900) {
            return ['ok' => false, 'conn' => $conn, 'reason' => 'Die Runtime hat sich seit über 15 Minuten nicht gemeldet; ob die Änderung angekommen ist, ist unbekannt.'];
        }
        return ['ok' => true, 'conn' => $conn, 'reason' => ''];
    }

    /** Verlauf und Kosten einer Komponente (nur gemeldete Läufe). @return array{jobs:list<array<string,mixed>>,cost:array<string,mixed>} */
    public function history(string $key): array
    {
        $st = $this->pdo->prepare('SELECT j.id, j.state, j.trigger_kind, j.created_at, j.finished_at, j.error_code, j.cost_cents FROM agent_jobs j JOIN agents a ON a.id = j.agent_id WHERE a.local_key = ? ORDER BY j.id DESC LIMIT 50');
        $st->execute([$key]);
        $jobs = $st->fetchAll();
        $rq = $this->pdo->prepare("SELECT id, status, result_code, created_at, delivered_at, acked_at, created_by FROM connect_commands WHERE kind = 'run_now' AND agent_key = ? AND created_at >= ? ORDER BY created_at DESC LIMIT 10");
        $rq->execute([$key, gmdate('Y-m-d H:i:s', time() - 86400)]);
        return ['jobs' => $jobs, 'requests' => $rq->fetchAll(), 'cost' => [
            'today' => $this->costSummary($key, '', gmdate('Y-m-d') . ' 00:00:00'),
            'month' => $this->costSummary($key, '', gmdate('Y-m') . '-01 00:00:00'),
            'all' => $this->costSummary($key, '', '1970-01-01 00:00:00'),
        ]];
    }

    /**
     * Token-Größe einer Komponente (nur erfolgreiche, gemeldete Läufe; Werte vom Anbieter gemessen, NULL = nicht gemeldet).
     * Wachstum = Mittel der zweiten gegen Mittel der ersten Hälfte der letzten 30 Läufe (ab 4 Werten), sonst null.
     * @return array{runs:int,in_last:?int,in_max:?int,in_growth_pct:?float,out_last:?int,out_max:?int,out_growth_pct:?float,limit:?int,limit_used_pct:?int,est_last:?int}
     */
    public function tokenStats(string $key): array
    {
        $st = $this->pdo->prepare('SELECT u.tokens_in, u.tokens_out, u.out_limit, u.tokens_estimated FROM ai_usage u JOIN agents a ON a.id = u.agent_id WHERE a.local_key = ? AND u.tokens_in IS NOT NULL ORDER BY u.id DESC LIMIT 30');
        $st->execute([$key]);
        $rows = array_reverse($st->fetchAll());
        $growth = static function (array $v): ?float {
            $n = count($v);
            if ($n < 4) {
                return null;
            }
            $h = intdiv($n, 2);
            $first = array_sum(array_slice($v, 0, $h)) / $h;
            $second = array_sum(array_slice($v, $n - $h)) / $h;
            return $first > 0 ? round((($second - $first) / $first) * 100, 1) : null;
        };
        $in = array_map(static fn($r) => (int) $r['tokens_in'], $rows);
        $out = array_values(array_map(static fn($r) => (int) $r['tokens_out'], array_filter($rows, static fn($r) => $r['tokens_out'] !== null)));
        $last = $rows ? end($rows) : null;
        $limit = $last && $last['out_limit'] !== null ? (int) $last['out_limit'] : null;
        return ['runs' => count($rows), 'in_last' => $in ? end($in) : null, 'in_max' => $in ? max($in) : null, 'in_growth_pct' => $growth($in),
            'out_last' => $out ? end($out) : null, 'out_max' => $out ? max($out) : null, 'out_growth_pct' => $growth($out),
            'limit' => $limit, 'limit_used_pct' => $limit && $out ? (int) round(max($out) / $limit * 100) : null,
            'est_last' => $last && $last['tokens_estimated'] !== null ? (int) $last['tokens_estimated'] : null];
    }

    /**
     * Kosten in Cent: gemessen (gemeldete Werte), unbekannt (erfolgreiche Läufe ohne Angabe) und geschätzt
     * (unbekannte Läufe × Durchschnitt der gemessenen Läufe derselben Auswahl; null, wenn nichts gemessen wurde). Schätzungen sind nie Teil der gemessenen Summe.
     * @return array{known:int,unknown:int,estimated:?int,runs:int}
     */
    public function costSummary(string $component, string $provider, string $since): array
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) AS runs, COALESCE(SUM(j.cost_cents), 0) AS known, SUM(j.cost_cents IS NULL) AS unknown, AVG(j.cost_cents) AS avg_known
            FROM agent_jobs j JOIN agents a ON a.id = j.agent_id LEFT JOIN connect_agent_status s ON s.agent_id = a.id
            WHERE j.state = 'succeeded' AND j.created_at >= ? AND (? = '' OR a.local_key = ?) AND (? = '' OR s.provider = ?)");
        $st->execute([$since, $component, $component, $provider, $provider]);
        $r = $st->fetch() ?: [];
        $unknown = (int) ($r['unknown'] ?? 0);
        return ['known' => (int) ($r['known'] ?? 0), 'unknown' => $unknown, 'estimated' => $r['avg_known'] !== null && $unknown > 0 ? (int) round((float) $r['avg_known'] * $unknown) : null, 'runs' => (int) ($r['runs'] ?? 0)];
    }

    /** Kopie als neue, nicht zugewiesene Komponente. @return array<string,mixed> Ergebnis von saveWorkload */
    public function duplicate(string $key, string $newKey, ?string $by): array
    {
        $w = $this->workload($key);
        if ($w === null) {
            throw new \InvalidArgumentException('Komponente nicht gefunden.');
        }
        if ($this->workload($newKey) !== null) {
            throw new \InvalidArgumentException('Diese Kennung ist schon vergeben.');
        }
        $name = mb_substr('Kopie von ' . (string) $w['w']['name'], 0, 80);
        return $this->saveWorkload($newKey, (string) $w['w']['kind'], $name, self::stripLegacy($w['def']), $by);
    }

    /**
     * Löscht eine Komponente endgültig (Definition, Versionen, Zuweisungshistorie). Nur wenn keine Runtime sie mehr hat:
     * Die Runtime entfernt zentrale Komponenten, die nicht mehr im Paket stehen, selbst nach dem laufenden Lauf.
     * @throws \InvalidArgumentException
     */
    public function delete(int $workloadId, bool $force = false): void
    {
        if ($force) { // Runtime gestört oder lehnt die Konfiguration ab: Zuweisung sofort lösen, die Runtime entfernt die Komponente beim nächsten Abgleich
            $this->unassign($workloadId, true);
        }
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM workload_assignments WHERE workload_id = ? AND state <> 'released'");
        $st->execute([$workloadId]);
        if ((int) $st->fetchColumn() > 0) {
            throw new \InvalidArgumentException('Die Komponente ist noch einer Runtime zugewiesen. Erst „Von der Runtime entfernen“ wählen und warten, bis die Runtime „freigegeben“ meldet.');
        }
        $this->pdo->prepare('DELETE FROM workloads WHERE id = ?')->execute([$workloadId]);
    }

    /** Archivieren: deaktiviert, von der Runtime abgezogen (nach laufendem Lauf), aus Listen ausgeblendet; Historie bleibt. */
    public function archive(int $workloadId): void
    {
        $this->setEnabled($workloadId, false);
        $this->unassign($workloadId, false);
        $this->pdo->prepare('UPDATE workloads SET archived_at = ? WHERE id = ?')->execute([$this->ts(), $workloadId]);
    }

    public function unarchive(int $workloadId): void
    {
        $this->pdo->prepare('UPDATE workloads SET archived_at = NULL WHERE id = ?')->execute([$workloadId]);
    }

    /** @return array{w:array<string,mixed>,def:array<string,mixed>,versions:list<array<string,mixed>>,assignments:list<array<string,mixed>>}|null */
    public function workload(string $key): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM workloads WHERE workload_key = ?');
        $st->execute([$key]);
        $w = $st->fetch();
        if (!$w) {
            return null;
        }
        $v = $this->pdo->prepare('SELECT version_no, definition, checksum, created_by, created_at FROM workload_versions WHERE workload_id = ? ORDER BY version_no DESC LIMIT 20');
        $v->execute([$w['id']]);
        $versions = $v->fetchAll();
        $a = $this->pdo->prepare('SELECT a.connection_id, a.epoch, a.state, a.changed_at, c.name AS conn_name FROM workload_assignments a JOIN connect_connections c ON c.id = a.connection_id WHERE a.workload_id = ? ORDER BY a.id DESC LIMIT 10');
        $a->execute([$w['id']]);
        $cur = array_values(array_filter($versions, static fn($x) => (int) $x['version_no'] === (int) $w['current_version']))[0] ?? null;
        return ['w' => $w, 'def' => $cur ? (json_decode((string) $cur['definition'], true) ?: []) : [], 'versions' => $versions, 'assignments' => $a->fetchAll()];
    }

    /**
     * Aktive Runtimes, die sich länger als die Schwelle nicht gemeldet haben (der Agent synchronisiert etwa alle 20 Sekunden).
     * @return list<array{name:string,since:?string,minutes:?int}>
     */
    public function offlineRuntimes(int $thresholdSeconds = 180): array
    {
        $out = [];
        $now = ($this->now)()->getTimestamp();
        foreach ($this->runtimes() as $r) {
            if ($r['status'] !== 'active') {
                continue;
            }
            $t = $r['reported_at'] !== null ? strtotime((string) $r['reported_at'] . ' UTC') : false;
            if ($t === false || $now - $t > $thresholdSeconds) {
                $out[] = ['name' => (string) $r['name'], 'since' => $t === false ? null : (string) $r['reported_at'], 'minutes' => $t === false ? null : intdiv($now - $t, 60)];
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> Runtimes (Verbindungen mit Funktion agent.sync) mit gewünschter und angewendeter Version. */
    public function runtimes(): array
    {
        return $this->pdo->query("SELECT c.id, c.name, c.type, c.status, rt.applied_version, rt.config_state, rt.config_error, rt.reported_at, rd.version AS desired_version
            FROM connect_connections c LEFT JOIN connect_runtime rt ON rt.connection_id = c.id LEFT JOIN runtime_desired rd ON rd.connection_id = c.id
            WHERE c.status IN ('active','pending','disabled') AND FIND_IN_SET('agent.sync', c.scopes) > 0 ORDER BY c.name")->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function workloadsOf(int $conn): array
    {
        $st = $this->pdo->prepare("SELECT w.workload_key, w.name, w.kind, w.enabled, a.state, a.epoch FROM workload_assignments a JOIN workloads w ON w.id = a.workload_id WHERE a.connection_id = ? AND a.state <> 'released' ORDER BY w.name");
        $st->execute([$conn]);
        return $st->fetchAll();
    }

    /**
     * Wer darf sich an der lokalen Oberfläche dieser Runtime anmelden? Beide Herkünfte in einer Liste, mit lesbarer Bezeichnung.
     * Agent-Konten haben Name und E-Mail; Entra-Benutzer sind nur durch ihre Objekt-ID bekannt (BlogSite speichert dazu bewusst keine Namen).
     * @return array<int,array{origin:string,id:string,name:string,detail:string,role:string,status:string}>
     */
    public function runtimeAccess(int $conn): array
    {
        $out = [];
        $a = $this->pdo->prepare('SELECT u.id, u.display_name, u.email, u.status, r.role FROM agent_user_runtimes r JOIN agent_users u ON u.id = r.user_id WHERE r.connection_id = ? ORDER BY u.display_name');
        $a->execute([$conn]);
        foreach ($a->fetchAll() as $x) {
            $out[] = ['origin' => 'agent', 'id' => (string) $x['id'], 'name' => (string) $x['display_name'], 'detail' => (string) $x['email'], 'role' => (string) $x['role'], 'status' => (string) $x['status']];
        }
        $e = $this->pdo->prepare('SELECT r.oid, r.role, k.roles, k.last_login FROM runtime_users r LEFT JOIN known_users k ON k.oid = r.oid WHERE r.connection_id = ? ORDER BY r.oid');
        $e->execute([$conn]);
        foreach ($e->fetchAll() as $x) {
            $detail = 'Objekt-ID ' . $x['oid'] . ($x['last_login'] !== null ? ', zuletzt angemeldet ' . substr((string) $x['last_login'], 0, 16) . ' UTC' : ', noch nie angemeldet');
            $out[] = ['origin' => 'entra', 'id' => (string) $x['oid'], 'name' => 'Entra-Benutzer ' . substr((string) $x['oid'], 0, 8), 'detail' => $detail, 'role' => (string) $x['role'], 'status' => 'active'];
        }
        return $out;
    }

    /** @return array<string,mixed> gewünschte und gemeldete Konfigurationsstände einer Runtime */
    public function runtimeConfig(int $conn): array
    {
        $st = $this->pdo->prepare('SELECT rt.applied_version, rt.config_state, rt.config_error, rt.capabilities, rd.version AS desired_version FROM connect_connections c LEFT JOIN connect_runtime rt ON rt.connection_id = c.id LEFT JOIN runtime_desired rd ON rd.connection_id = c.id WHERE c.id = ?');
        $st->execute([$conn]);
        $r = $st->fetch() ?: [];
        $u = $this->pdo->prepare('SELECT oid, role FROM runtime_users WHERE connection_id = ? ORDER BY oid');
        $u->execute([$conn]);
        $m = $this->pdo->prepare('SELECT local_key, current_version FROM agents WHERE connection_id = ? AND enabled = 1 ORDER BY local_key');
        $m->execute([$conn]);
        return $r + ['users' => $u->fetchAll(), 'mirror' => $m->fetchAll()];
    }

    /** @return list<array<string,mixed>> */
    public function proposals(int $conn): array
    {
        $st = $this->pdo->prepare("SELECT id, local_key, config_version, definition, status, received_at FROM workload_proposals WHERE connection_id = ? AND status = 'pending' ORDER BY local_key");
        $st->execute([$conn]);
        return array_map(static fn($r) => $r + ['def' => json_decode((string) $r['definition'], true) ?: []], $st->fetchAll());
    }

    public function rejectProposal(int $id, int $conn): void
    {
        $this->pdo->prepare("UPDATE workload_proposals SET status = 'rejected' WHERE id = ? AND connection_id = ?")->execute([$id, $conn]);
    }

    /** Übernimmt einen Vorschlag als zentrale Komponente (Version 1) und weist sie der absendenden Runtime zu. @return string Komponentenkennung @throws \InvalidArgumentException */
    public function adoptProposal(int $id, int $conn, string $kind, ?string $by): string
    {
        $st = $this->pdo->prepare("SELECT local_key, definition FROM workload_proposals WHERE id = ? AND connection_id = ? AND status = 'pending'");
        $st->execute([$id, $conn]);
        $p = $st->fetch();
        if (!$p) {
            throw new \InvalidArgumentException('Vorschlag nicht (mehr) vorhanden.');
        }
        $def = json_decode((string) $p['definition'], true);
        $key = (string) $p['local_key'];
        $ex = $this->pdo->prepare('SELECT 1 FROM workloads WHERE workload_key = ?');
        $ex->execute([$key]);
        if ($ex->fetchColumn() !== false) {
            throw new \InvalidArgumentException('Eine Komponente mit dieser Kennung existiert bereits.');
        }
        $w = $this->saveWorkload($key, $kind, (string) ($def['name'] ?? $key), $def, $by);
        $this->assign($w['id'], $conn);
        $this->pdo->prepare("UPDATE workload_proposals SET status = 'adopted' WHERE id = ?")->execute([$id]);
        return $key;
    }

    private const LEGACY_PROVIDER = ['openai' => 'openai', 'anthropic' => 'anthropic', 'google' => 'google', 'foundry' => 'azure-foundry', 'research' => 'mock', 'crawler' => 'mock', 'mcp' => 'mock'];

    /**
     * Assistent: bestehende Verbindung eines früheren Anbietertyps → Komponente auf einer Runtime. Die Komponente startet deaktiviert; Aufgabe und Anweisungen ergänzt die Administration.
     * Die alte Verbindung widerruft der Aufrufer. @return string Komponentenkennung @throws \InvalidArgumentException
     */
    public function convertConnection(int $old, int $target, ?string $by): string
    {
        $st = $this->pdo->prepare('SELECT name, type, status FROM connect_connections WHERE id = ?');
        $st->execute([$old]);
        $c = $st->fetch();
        if (!$c || !isset(self::LEGACY_PROVIDER[$c['type']]) || $c['status'] === 'revoked') {
            throw new \InvalidArgumentException('Diese Verbindung lässt sich nicht umwandeln.');
        }
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $c['name'])), '-');
        $base = substr($base !== '' ? $base : 'komponente', 0, 20);
        $key = $base;
        for ($i = 2; $i < 100; ++$i) {
            $ex = $this->pdo->prepare('SELECT 1 FROM workloads WHERE workload_key = ?');
            $ex->execute([$key]);
            if (preg_match(self::KEY, $key) === 1 && $ex->fetchColumn() === false) {
                break;
            }
            $key = substr($base, 0, 20) . '-' . $i;
        }
        $kind = in_array($c['type'], self::KINDS, true) ? (string) $c['type'] : 'custom';
        $def = ['name' => (string) $c['name'], 'task' => 'Aufgabe ergänzen', 'instructions' => 'Anweisungen ergänzen.', 'provider' => self::LEGACY_PROVIDER[$c['type']], 'review' => true, 'schedule' => ['kind' => 'manual']];
        $w = $this->saveWorkload($key, $kind === 'mcp' ? 'mcp_gateway' : $kind, (string) $c['name'], $def, $by);
        $this->assign($w['id'], $target);
        $this->setEnabled($w['id'], false);
        return $key;
    }

    /** @return list<array<string,mixed>> */
    public function providers(): array
    {
        return $this->pdo->query('SELECT name, provider, model, endpoints, secret_ref, max_cost_eur, enabled FROM provider_profiles ORDER BY name')->fetchAll();
    }

    /** Fordert die kostenlose Modell-Discovery bei einer Runtime an (Befehl provider.models; Schlüssel bleibt lokal). */
    public function requestModelDiscovery(string $name, int $conn, string $byOid): string
    {
        $st = $this->pdo->prepare('SELECT provider, secret_ref FROM provider_profiles WHERE name = ?');
        $st->execute([$name]);
        $p = $st->fetch();
        $ok = $this->pdo->prepare("SELECT 1 FROM connect_connections WHERE id = ? AND status = 'active' AND FIND_IN_SET('agent.sync', scopes) > 0");
        $ok->execute([$conn]);
        if (!$p || !$ok->fetchColumn()) {
            throw new \InvalidArgumentException('Profil oder Runtime unbekannt.');
        }
        return (new AgentPush($this->pdo, $this->now))->enqueueCommand($conn, null, 'provider.models', $byOid, ['profile' => $name, 'provider' => (string) $p['provider'], 'secret_ref' => (string) ($p['secret_ref'] ?? '')]);
    }

    /**
     * Letztes Ergebnis der Modell-Discovery je Profil.
     * @return array<string,array{code:?string,models:list<string>,count:int,at:?string,runtime:string}>
     */
    public function modelChecks(): array
    {
        $rows = $this->pdo->query("SELECT m.params, m.result_code, m.result_data, m.created_at, c.name AS runtime FROM connect_commands m JOIN connect_connections c ON c.id = m.connection_id WHERE m.kind = 'provider.models' ORDER BY m.created_at DESC LIMIT 100")->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $prof = (json_decode((string) $r['params'], true) ?: [])['profile'] ?? null;
            if (!is_string($prof) || isset($out[$prof])) {
                continue;
            }
            $d = json_decode((string) $r['result_data'], true) ?: [];
            $out[$prof] = ['code' => $r['result_code'], 'models' => array_values(array_filter((array) ($d['m'] ?? []), 'is_string')), 'count' => (int) ($d['n'] ?? 0), 'at' => $r['created_at'], 'runtime' => (string) $r['runtime']];
        }
        return $out;
    }

    public function setProviderEnabled(string $name, bool $on): void
    {
        $this->pdo->prepare('UPDATE provider_profiles SET enabled = ? WHERE name = ?')->execute([$on ? 1 : 0, $name]);
    }

    /** Baut eine Definition aus Formularfeldern (kein JSON für Administratoren). @param array<string,mixed> $p @return array<string,mixed> */
    public static function definitionFromForm(array $p): array
    {
        $lines = static fn(mixed $v): array => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $v) ?: []), static fn($x) => $x !== ''));
        $d = ['name' => trim((string) ($p['dname'] ?? '')), 'task' => trim((string) ($p['task'] ?? '')), 'instructions' => trim((string) ($p['instructions'] ?? '')), 'provider' => (string) ($p['provider'] ?? 'mock'),
            'review' => true, 'tools' => array_values(array_unique(array_merge(array_values(array_filter((array) ($p['tools_pick'] ?? []), 'is_string')), $lines($p['tools'] ?? '')))), 'recipients' => $lines($p['recipients'] ?? '')];
        if (isset($p['recipient_keys']) && is_array($p['recipient_keys'])) { // aus der Empfängerverwaltung gewählte öffentliche Schlüssel (vom Aufrufer aufgelöst)
            $d['recipients'] = array_values(array_unique(array_merge($p['recipient_keys'], $d['recipients'])));
        }
        if (array_key_exists('catalogs_form', $p)) { // Catalog-Auswahl (ADR-CATALOG-008): ersetzt oder ergänzt die einzelnen Quellen
            $d['catalogs'] = array_values(array_unique(array_filter((array) ($p['catalogs_pick'] ?? []), static fn($x) => is_string($x) && preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $x) === 1)));
        }
        if (array_key_exists('research_form', $p)) { // Recherche-Assistent (ADR-RESEARCH-003): nur Auswahlwerte
            $d['research'] = ResearchProfile::fromForm($p);
        }
        if (array_key_exists('delivery_form', $p)) { // Formular mit Verschlüsselungsoption: Häkchen = verschlüsselt, sonst Klartext (ADR-CONNECT-015)
            $d['delivery'] = !empty($p['encrypt_results']) ? 'encrypted' : 'plain';
        }
        $comp = (string) ($p['component'] ?? '');
        if ($comp !== '') {
            $d['component'] = $comp;
            if ($comp === 'research') {
                $d['tools'] = []; // Recherche: nur Catalogs als Quelle (ADR-CATALOG-012)
            }
            if (in_array($comp, self::MONITORS, true)) {
                $d['monitor'] = ['url' => trim((string) ($p['monitor_url'] ?? '')), 'include' => $lines($p['monitor_include'] ?? ''), 'exclude' => $lines($p['monitor_exclude'] ?? '')];
            }
        }
        if (trim((string) ($p['model'] ?? '')) === '' && is_string($p['model_pick'] ?? null)) { // Auswahl aus der Modell-Discovery, sofern nichts eingetippt wurde
            $p['model'] = $p['model_pick'];
        }
        foreach (['model', 'provider_profile', 'description'] as $k) {
            if (trim((string) ($p[$k] ?? '')) !== '') {
                $d[$k] = trim((string) $p[$k]);
            }
        }
        foreach (['maxCostEur' => 'cost', 'maxRuntimeSeconds' => 'runtime', 'catchupMinutes' => 'catchup'] as $k => $f) {
            if (trim((string) ($p[$f] ?? '')) !== '' && is_numeric($p[$f])) {
                $d[$k] = $p[$f] + 0;
            }
        }
        $kind = (string) ($p['skind'] ?? 'manual');
        $s = ['kind' => $kind];
        if (trim((string) ($p['stz'] ?? '')) !== '') {
            $s['timezone'] = trim((string) $p['stz']);
        }
        if ($kind === 'interval') {
            $s['minutes'] = (int) ($p['sminutes'] ?? 0);
        } elseif (in_array($kind, ['daily', 'weekly'], true)) {
            $s['time'] = trim((string) ($p['stime'] ?? ''));
            if ($kind === 'weekly') {
                // Wochentage per Auswahl (sday[]): ein Tag = wöchentlich, mehrere Tage = Cron-Ausdruck (Minute Stunde * * Tage)
                $days = array_values(array_unique(array_filter(array_map('intval', (array) ($p['sday'] ?? [])), static fn($d) => $d >= 1 && $d <= 7)));
                sort($days);
                if (count($days) > 1 && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $s['time']) === 1) {
                    $s = ['kind' => 'cron', 'cron' => (int) substr($s['time'], 3) . ' ' . (int) substr($s['time'], 0, 2) . ' * * ' . implode(',', (static function (array $x): array { sort($x); return $x; })(array_map(static fn($d) => $d % 7, $days)))] + (isset($s['timezone']) ? ['timezone' => $s['timezone']] : []);
                } else {
                    $s['weekday'] = $days ? $days[0] : (int) ($p['sweekday'] ?? 0);
                }
            }
        } elseif ($kind === 'cron') {
            $s['cron'] = trim((string) ($p['scron'] ?? ''));
        }
        $d['schedule'] = $s;
        return $d;
    }

    /** Verständliche Zusammenfassung eines Zeitplans (Vorschau; tatsächliche Läufe meldet die Runtime). @param array<string,mixed> $s */
    public static function scheduleText(array $s): string
    {
        $tz = (string) ($s['timezone'] ?? 'Europe/Berlin');
        $days = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag', 0 => 'Sonntag'];
        switch ($s['kind'] ?? 'manual') {
            case 'interval':
                $m = (int) ($s['minutes'] ?? 0);
                return $m === 60 ? 'Stündlich' : ($m % 60 === 0 && $m > 0 ? 'Alle ' . intdiv($m, 60) . ' Stunden' : 'Alle ' . $m . ' Minuten');
            case 'daily':
                return 'Täglich um ' . ($s['time'] ?? '?') . ' Uhr, Zeitzone ' . $tz;
            case 'weekly':
                return 'Jeden ' . ($days[(int) ($s['weekday'] ?? 0)] ?? '?') . ' um ' . ($s['time'] ?? '?') . ' Uhr, Zeitzone ' . $tz;
            case 'cron':
                $f = preg_split('/\s+/', trim((string) ($s['cron'] ?? ''))) ?: [];
                if (count($f) === 5 && ctype_digit($f[0]) && ctype_digit($f[1]) && $f[2] === '*' && $f[3] === '*' && preg_match('/^[0-7](,[0-7])*$/', $f[4]) === 1) {
                    $names = array_map(static fn($d) => substr($days[(int) $d], 0, 2), explode(',', $f[4]));
                    return 'Jeden ' . implode(', ', $names) . ' um ' . sprintf('%02d:%02d', (int) $f[1], (int) $f[0]) . ' Uhr, Zeitzone ' . $tz;
                }
                return 'Cron: ' . ($s['cron'] ?? '') . ' (' . $tz . ')';
            case 'event':
                return 'Ereignisgesteuert';
            default:
                return 'Nur manuell';
        }
    }

    /** Kanonischer JSON-Text (rekursiv sortierte Schlüssel). @param mixed $v */
    public static function canonical(mixed $v): string
    {
        $sort = static function (mixed $x) use (&$sort): mixed {
            if (is_array($x)) {
                $x = array_map($sort, $x);
                if (!array_is_list($x)) {
                    ksort($x, SORT_STRING);
                }
            }
            return $x;
        };
        return json_encode($sort($v), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Paket als JSON-Text für die Runtime (ohne Versionsnummer, damit die Prüfsumme nur vom Inhalt abhängt). */
    public function packageFor(int $conn): string
    {
        $ws = $this->pdo->prepare("SELECT w.workload_key, w.kind, w.name, w.enabled, w.current_version, a.epoch, v.definition FROM workload_assignments a JOIN workloads w ON w.id = a.workload_id
            JOIN workload_versions v ON v.workload_id = w.id AND v.version_no = w.current_version WHERE a.connection_id = ? AND a.state = 'active' ORDER BY w.workload_key");
        $ws->execute([$conn]);
        $workloads = [];
        $profiles = [];
        foreach ($ws->fetchAll() as $r) {
            $def = json_decode((string) $r['definition'], true);
            $workloads[] = ['key' => $r['workload_key'], 'kind' => $r['kind'], 'name' => $r['name'], 'enabled' => (int) $r['enabled'] === 1, 'version' => (int) $r['current_version'], 'epoch' => (int) $r['epoch'], 'definition' => $def];
            if (isset($def['provider_profile'])) {
                $profiles[$def['provider_profile']] = true;
            }
        }
        $providers = [];
        foreach (array_keys($profiles) as $name) {
            $p = $this->pdo->prepare('SELECT name, provider, model, endpoints, secret_ref, max_cost_eur FROM provider_profiles WHERE name = ? AND enabled = 1');
            $p->execute([$name]);
            if ($row = $p->fetch()) {
                $providers[] = ['name' => $row['name'], 'provider' => $row['provider'], 'model' => $row['model'], 'endpoints' => json_decode((string) $row['endpoints'], true) ?: [], 'secret_ref' => $row['secret_ref'], 'max_cost_eur' => $row['max_cost_eur'] === null ? null : (float) $row['max_cost_eur']];
            }
        }
        // Zentrale MCP-Wünsche (ADR-PLATFORM-008): nur Server, die zugewiesene Komponenten nennen. Die Runtime setzt Freigabe, Limits und Netzschutz lokal durch.
        $wanted = [];
        foreach ($workloads as $w) {
            foreach ((array) ($w['definition']['tools'] ?? []) as $t) {
                $wanted[explode('/', (string) $t)[0]][] = (string) (explode('/', (string) $t)[1] ?? '');
            }
        }
        ksort($wanted);
        $mcp = [];
        foreach ($wanted as $name => $tools) {
            $m = $this->pdo->prepare('SELECT url, description, allowed_tools FROM mcp_servers WHERE name = ? AND enabled = 1');
            $m->execute([$name]);
            $row = $m->fetch();
            $allowed = $row ? (array) json_decode((string) $row['allowed_tools'], true) : [];
            $tools = array_values(array_unique($tools));
            sort($tools);
            $mcp[] = ['name' => $name, 'url' => $row ? $row['url'] : null, 'description' => $row ? $row['description'] : '', 'tools' => $tools, 'centrally_allowed' => array_values(array_intersect($tools, $allowed))];
        }
        $pkg = ['schema' => 1, 'connection' => $conn, 'workloads' => $workloads, 'providers' => $providers, 'mcp' => $mcp, 'users' => (new \BlogSite\Identity\AgentUsers($this->pdo, $this->now, null, '', 'x', ''))->packageUsers($conn)];
        try { // Azure-Queue der Verarbeitungsgruppe (nur Bezeichner, keine Secrets); fehlt die Tabelle, bleibt das Paket unverändert
            if ($q = (new \BlogSite\Azure\AzureConnections($this->pdo, $this->now))->queueFor($conn)) {
                $pkg['azure'] = $q;
            }
        } catch (\PDOException) {
        }
        return self::canonical($pkg);
    }

    /** Aktuelle gewünschte Version (erhöht sie, wenn sich der Inhalt geändert hat). @return array{version:int,checksum:string,package:string} */
    public function current(int $conn): array
    {
        $pkg = $this->packageFor($conn);
        $sum = hash('sha256', $pkg);
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT version, checksum FROM runtime_desired WHERE connection_id = ? FOR UPDATE');
            $st->execute([$conn]);
            $row = $st->fetch();
            if (!$row) {
                $this->pdo->prepare('INSERT INTO runtime_desired (connection_id, version, checksum, updated_at) VALUES (?,1,?,?)')->execute([$conn, $sum, $this->ts()]);
                $v = 1;
            } elseif ($row['checksum'] !== $sum) {
                $v = (int) $row['version'] + 1;
                $this->pdo->prepare('UPDATE runtime_desired SET version = ?, checksum = ?, updated_at = ? WHERE connection_id = ?')->execute([$v, $sum, $this->ts(), $conn]);
            } else {
                $v = (int) $row['version'];
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['version' => $v, 'checksum' => $sum, 'package' => $pkg];
    }

    /**
     * Sync-Zusatz: Meldung der Runtime verarbeiten und das gewünschte Paket liefern, falls sie nicht auf dem aktuellen Stand ist.
     * @param array<string,mixed> $in @return array<string,mixed>|null desired
     */
    public function onSync(int $conn, array $in): ?array
    {
        $cfg = is_array($in['config'] ?? null) ? $in['config'] : [];
        $applied = isset($cfg['applied_version']) && is_int($cfg['applied_version']) && $cfg['applied_version'] >= 0 && $cfg['applied_version'] < 1_000_000_000 ? $cfg['applied_version'] : null;
        $sum = isset($cfg['checksum']) && is_string($cfg['checksum']) && preg_match('/^[0-9a-f]{64}$/', $cfg['checksum']) === 1 ? $cfg['checksum'] : null;
        $state = isset($cfg['state']) && is_string($cfg['state']) && in_array($cfg['state'], ['synced', 'pending_approval', 'error', 'none'], true) ? $cfg['state'] : null;
        $err = isset($cfg['error']) && is_string($cfg['error']) && preg_match('/^[a-z0-9_.:-]{1,40}$/', $cfg['error']) === 1 ? $cfg['error'] : null;
        $caps = null;
        if (is_array($in['capabilities'] ?? null)) {
            $j = json_encode($in['capabilities'], JSON_UNESCAPED_SLASHES);
            $caps = $j !== false && strlen($j) <= 4096 ? $j : null;
        }
        $this->pdo->prepare('UPDATE connect_runtime SET applied_version = ?, applied_checksum = ?, config_state = ?, config_error = ?, capabilities = COALESCE(?, capabilities) WHERE connection_id = ?')
            ->execute([$applied, $sum, $state, $err, $caps, $conn]);
        if (is_array($in['released'] ?? null) && array_is_list($in['released']) && count($in['released']) <= 50) {
            $list = [];
            foreach ($in['released'] as $r) {
                if (is_array($r) && is_string($r['key'] ?? null) && is_int($r['epoch'] ?? null) && preg_match(self::KEY, $r['key']) === 1) {
                    $list[] = ['key' => $r['key'], 'epoch' => $r['epoch']];
                }
            }
            $this->markReleased($conn, $list);
        }
        $cur = $this->current($conn);
        $full = ($cfg['full'] ?? false) === true;
        if (!$full && $applied === $cur['version'] && $sum === $cur['checksum']) {
            return null;
        }
        return $cur;
    }
}
