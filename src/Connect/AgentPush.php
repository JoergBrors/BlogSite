<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use BlogSite\Editorial\DraftRepository;
use PDO;

/**
 * Push-Schnittstelle autonomer Agenten (ADR-CONNECT-009). Der Agent ist führend (Definitionen, Zeitplan, Läufe); BlogSite spiegelt nur Gemeldetes,
 * nimmt Ergebnisse idempotent an (vorhandene Tabellen agent_jobs/agent_results/review_tasks) und liefert Steuerbefehle aus.
 * Jede Methode arbeitet ausschließlich auf der übergebenen, bereits authentifizierten Verbindung (Objektzugehörigkeit).
 */
final class AgentPush
{
    public const GRANT_HOURS = 72;
    public const MAX_RESULT_BYTES = 8 * 1024 * 1024;
    public const KINDS = ['run_now', 'pause', 'resume', 'cancel_run', 'refresh_status', 'request_diagnostics', 'publish_definition', 'provider.models', 'azure.cert', 'probe', 'catalog.fetch', 'catalog.backfill', 'enrichment.run', 'catalog.probe', 'engineering.run', 'adapter.test'];
    public const COMMAND_TTL = 86400;
    private const KEY = '/^[a-z0-9][a-z0-9-]{1,27}$/';
    private const SCHEDULES = ['manual', 'interval', 'daily', 'weekly', 'cron', 'event'];
    private const SCHED_STATES = ['running', 'paused', 'grant_expired', 'outbox_full', 'stopped'];

    public function __construct(private readonly PDO $pdo, private readonly \Closure $now, private readonly int $grantHours = self::GRANT_HOURS)
    {
    }

    private function ts(?\DateTimeImmutable $t = null): string
    {
        return ($t ?? ($this->now)())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** ISO-8601 in UTC („…Z“) → DATETIME oder null. @throws \InvalidArgumentException bei ungültiger Angabe */
    private static function utc(mixed $v, bool $nullable = true): ?string
    {
        if ($v === null && $nullable) {
            return null;
        }
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,3})?Z$/', $v)) {
            throw new \InvalidArgumentException('time');
        }
        return (new \DateTimeImmutable($v))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function int(mixed $v, int $max): int
    {
        if (!is_int($v) || $v < 0 || $v > $max) {
            throw new \InvalidArgumentException('int');
        }
        return $v;
    }

    /** Adapter-Meldung des Agents streng validieren und kompakt als JSON speichern (max. 40 Adapter; unbekannte Felder verworfen). Ungültig ⇒ null (ignoriert, nie „bereit“). */
    public static function adapters(mixed $a): ?string
    {
        if (!is_array($a) || !is_array($a['items'] ?? null)) {
            return null;
        }
        $id = static fn($v, string $re): ?string => is_string($v) && preg_match($re, $v) === 1 ? $v : null;
        $items = [];
        foreach (array_slice(array_values($a['items']), 0, 40) as $i) {
            if (!is_array($i) || ($aid = $id($i['id'] ?? null, '/^[a-z][a-z0-9._-]{1,48}$/')) === null) {
                continue;
            }
            $items[] = ['id' => $aid, 'type' => $id($i['type'] ?? null, '/^[a-z_]{2,20}$/') ?? 'unknown', 'version' => $id($i['version'] ?? null, '/^[A-Za-z0-9._+-]{1,40}$/'), 'supported' => ($i['supported'] ?? false) === true,
                'health' => in_array($i['health'] ?? '', ['ready', 'degraded', 'unsupported', 'unknown'], true) ? $i['health'] : 'unknown',
                'binding' => in_array($i['binding'] ?? '', ['available', 'planned', 'none'], true) ? $i['binding'] : 'none',
                'kinds' => array_values(array_filter(array_slice((array) ($i['kinds'] ?? []), 0, 8), static fn($k) => in_array($k, ['fixture', 'contract', 'integration', 'live', 'parity', 'regression', 'fault'], true))),
                'caps' => max(0, min(99, (int) ($i['caps'] ?? 0))), 'cost' => ($i['cost'] ?? false) === true];
        }
        if ($items === []) {
            return null;
        }
        return json_encode(['v' => max(1, min(99, (int) ($a['v'] ?? 1))), 'agent' => $id($a['agent'] ?? null, '/^[A-Za-z0-9._+-]{1,40}$/'), 'build' => $id($a['build'] ?? null, '/^[A-Za-z0-9._+-]{1,40}$/'),
            'engineRev' => $id($a['engineRev'] ?? null, '/^[A-Za-z0-9._+-]{1,40}$/'), 'transportRev' => $id($a['transportRev'] ?? null, '/^[A-Za-z0-9._+-]{1,40}$/'),
            'testKinds' => array_values(array_filter(array_slice((array) ($a['testKinds'] ?? []), 0, 8), static fn($k) => is_string($k) && preg_match('/^[a-z]{3,12}$/', $k) === 1)), 'items' => $items], JSON_THROW_ON_ERROR);
    }

    private static function str(mixed $v, string $re, bool $nullable = false): ?string
    {
        if ($v === null && $nullable) {
            return null;
        }
        if (!is_string($v) || !preg_match($re, $v)) {
            throw new \InvalidArgumentException('str');
        }
        return $v;
    }

    /** Spiegelzeile im Register (nicht führend). Schlüssel c{Verbindung}-{lokaler Schlüssel}. */
    private function ensureAgent(int $conn, string $local, int $version, string $summary = '{}'): int
    {
        $st = $this->pdo->prepare('SELECT id FROM agents WHERE connection_id = ? AND local_key = ?');
        $st->execute([$conn, $local]);
        $id = $st->fetchColumn();
        $t = $this->ts();
        if ($id === false) {
            $this->pdo->prepare('INSERT INTO agents (agent_key, enabled, current_version, created_at, connection_id, local_key) VALUES (?,1,?,?,?,?)')->execute(["c{$conn}-{$local}", $version, $t, $conn, $local]);
            $id = (int) $this->pdo->lastInsertId();
        }
        $id = (int) $id;
        $this->pdo->prepare('INSERT IGNORE INTO agent_versions (agent_id, version_no, definition, created_by, created_at) VALUES (?,?,?,?,?)')->execute([$id, $version, $summary, 'connect:' . $conn, $t]);
        return $id;
    }

    /**
     * Registrierung/Abgleich + Heartbeat. @param array<string,mixed> $in
     * @return array<string,mixed> @throws \InvalidArgumentException
     */
    public function sync(int $conn, array $in): array
    {
        $sch = $in['scheduler'] ?? null;
        $agents = $in['agents'] ?? null;
        if (!is_array($sch) || !is_array($agents) || !array_is_list($agents) || count($agents) > 50) {
            throw new \InvalidArgumentException('shape');
        }
        $state = self::str($sch['state'] ?? null, '/^[a-z_]{3,20}$/');
        if (!in_array($state, self::SCHED_STATES, true)) {
            throw new \InvalidArgumentException('state');
        }
        $ver = self::str($in['agent_version'] ?? null, '/^[A-Za-z0-9._+-]{1,40}$/', true);
        $caps = is_array($in['commands'] ?? null) ? implode(',', array_slice(array_values(array_filter($in['commands'], static fn($x) => is_string($x) && preg_match('/^[a-z_.]{2,30}$/', $x) === 1)), 0, 30)) : null; // Fähigkeiten: nur bekannte Form, höchstens 30
        $now = ($this->now)();
        $t = $this->ts($now);
        $grantUntil = $this->ts($now->modify("+{$this->grantHours} hours"));
        $seen = [];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT INTO connect_runtime (connection_id, reported_at, agent_version, commands_supported, scheduler_state, outbox_pending, outbox_failed, grant_valid_until) VALUES (?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE reported_at = VALUES(reported_at), agent_version = VALUES(agent_version), commands_supported = VALUES(commands_supported), scheduler_state = VALUES(scheduler_state), outbox_pending = VALUES(outbox_pending), outbox_failed = VALUES(outbox_failed), grant_valid_until = VALUES(grant_valid_until)')
                ->execute([$conn, $t, $ver, $caps, $state, self::int($sch['outbox_pending'] ?? 0, 1000000), self::int($sch['outbox_failed'] ?? 0, 1000000), $grantUntil]);
            foreach ($agents as $a) {
                if (!is_array($a)) {
                    throw new \InvalidArgumentException('agent');
                }
                $key = self::str($a['key'] ?? null, self::KEY);
                $v = self::int($a['config_version'] ?? null, 1000000);
                $kind = self::str($a['schedule'] ?? null, '/^[a-z]{3,12}$/');
                if ($v < 1 || !in_array($kind, self::SCHEDULES, true) || !is_bool($a['paused'] ?? null)) {
                    throw new \InvalidArgumentException('agent');
                }
                $provider = self::str($a['provider'] ?? null, '/^[a-z0-9-]{2,30}$/', true);
                $model = self::str($a['model'] ?? null, '/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,79}$/', true);
                $summary = json_encode(['provider' => $provider, 'model' => $model, 'schedule' => ['kind' => $kind]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $id = $this->ensureAgent($conn, $key, $v, $summary);
                $this->pdo->prepare('UPDATE agents SET enabled = 1, current_version = ? WHERE id = ?')->execute([$v, $id]);
                $this->pdo->prepare('INSERT INTO connect_agent_status (agent_id, connection_id, reported_at, paused, schedule_kind, provider, next_run_at, last_started_at, last_success_at, last_error_code, running_count, pending_transfers)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE reported_at = VALUES(reported_at), paused = VALUES(paused), schedule_kind = VALUES(schedule_kind), provider = VALUES(provider), next_run_at = VALUES(next_run_at),
                    last_started_at = VALUES(last_started_at), last_success_at = VALUES(last_success_at), last_error_code = VALUES(last_error_code), running_count = VALUES(running_count), pending_transfers = VALUES(pending_transfers)')
                    ->execute([$id, $conn, $t, $a['paused'] ? 1 : 0, $kind, $provider, self::utc($a['next_run_utc'] ?? null), self::utc($a['last_started_utc'] ?? null), self::utc($a['last_success_utc'] ?? null),
                        self::str($a['last_error'] ?? null, '/^[a-z0-9_.:-]{1,40}$/', true), self::int($a['running'] ?? 0, 255), self::int($a['pending_transfers'] ?? 0, 1000000)]);
                $seen[] = $id;
            }
            // lokal entfernte Agenten: Spiegel deaktivieren (Historie bleibt)
            $q = $this->pdo->prepare('SELECT id FROM agents WHERE connection_id = ? AND enabled = 1');
            $q->execute([$conn]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $existing) {
                if (!in_array((int) $existing, $seen, true)) {
                    $this->pdo->prepare('UPDATE agents SET enabled = 0 WHERE id = ?')->execute([(int) $existing]);
                    $this->pdo->prepare('DELETE FROM connect_agent_status WHERE agent_id = ?')->execute([(int) $existing]);
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        try { // Messwerte sind optional und dürfen die Synchronisation nie stören
            (new Metrics($this->pdo, $this->now))->record($conn, $in['metrics'] ?? null, self::int($sch['outbox_pending'] ?? 0, 1000000), self::int($sch['outbox_failed'] ?? 0, 1000000));
        } catch (\Throwable) {
        }
        $out = ['api' => ConnectApi::SERVER_API, 'server_time' => gmdate('Y-m-d\TH:i:s\Z'), 'grant' => ['valid_until' => str_replace(' ', 'T', $grantUntil) . 'Z'], 'commands' => $this->deliverCommands($conn)];
        $out += $this->healthV2($conn, $in, $now); // Runtime Health Protocol V2 (ADR-CONNECT-021): rückwärtskompatibel, alte Agents ignorieren die Zusatzfelder
        $desired = $this->config()->onSync($conn, $in); // Control Plane (ADR-PLATFORM-004): nur bei Abweichung
        if ($desired !== null) {
            $out['desired'] = $desired;
        }
        return $out;
    }

    /**
     * Health V2: Angaben des Agents validiert speichern und die Bewertung dieser einen Runtime zurückgeben. Nie ein Fehler für die Synchronisation;
     * unbekannte oder fehlerhafte Angaben werden ignoriert (nie als „bereit“ gewertet).
     * @param array<string,mixed> $in @return array<string,mixed>
     */
    private function healthV2(int $conn, array $in, \DateTimeImmutable $now): array
    {
        try {
            $proto = isset($in['protocol']) && is_int($in['protocol']) && $in['protocol'] >= 1 && $in['protocol'] <= 99 ? $in['protocol'] : null;
            $build = self::str($in['build'] ?? null, '/^[A-Za-z0-9._+-]{1,40}$/', true);
            $caps = array_key_exists('capabilities', $in) ? implode(',', Capabilities::normalize($in['capabilities'])) : null;
            $agentTime = null;
            $skew = null;
            if (isset($in['time_utc'])) {
                $agentTime = self::utc($in['time_utc']);
                $skew = (int) (new \DateTimeImmutable($agentTime, new \DateTimeZone('UTC')))->getTimestamp() - $now->getTimestamp();
            }
            $health = null;
            $rev = null;
            if (is_array($in['health'] ?? null) && is_array($in['health']['components'] ?? null)) {
                $comp = [];
                foreach ($in['health']['components'] as $k => $v) {
                    if (count($comp) < 30 && is_string($k) && preg_match('/^[a-z_]{2,30}$/', $k) === 1 && is_string($v) && in_array($v, ['ready', 'degraded', 'unavailable', 'unknown', 'not_applicable'], true)) {
                        $comp[$k] = $v;
                    }
                }
                if ($comp !== []) {
                    ksort($comp);
                    $health = json_encode(['components' => $comp], JSON_THROW_ON_ERROR);
                    $rev = substr(hash('sha256', $health), 0, 16);
                }
            }
            $adapters = self::adapters($in['adapters'] ?? null);
            $t = $this->ts($now);
            if ($adapters !== null) {
                $this->pdo->prepare('UPDATE connect_runtime SET adapters_json = ?, adapters_at = ? WHERE connection_id = ?')->execute([$adapters, $t, $conn]);
            }
            $this->pdo->prepare('UPDATE connect_runtime SET protocol_version = ?, build = ?, runtime_caps = COALESCE(?, runtime_caps), agent_time_utc = COALESCE(?, agent_time_utc), clock_skew_s = COALESCE(?, clock_skew_s),
                health_json = COALESCE(?, health_json), health_rev = COALESCE(?, health_rev), health_at = IF(? IS NULL, health_at, ?) WHERE connection_id = ?')
                ->execute([$proto, $build, $caps, $agentTime, $skew, $health, $rev, $rev, $t, $conn]);
            $row = null;
            foreach ($this->overview($conn) as $r) {
                if ((int) $r['id'] === $conn) {
                    $row = $r;
                }
            }
            $assess = $row === null ? null : (new RuntimeAssessment($this->now))->assess($row, 'engineering');
            $same = isset($in['health_rev']) && is_string($in['health_rev']) && $row !== null && hash_equals((string) ($row['health_rev'] ?? ''), $in['health_rev']);
            $lock = is_file(dirname(__DIR__, 2) . '/config/deploy.lock');
            return [
                'server' => ['schemaVersion' => 2, 'protocolVersion' => RuntimeAssessment::PROTOCOL, 'timeUtc' => gmdate('Y-m-d\TH:i:s\Z'), 'status' => $lock ? 'maintenance' : 'operational', 'maintenance' => $lock,
                    'capabilityRegister' => Capabilities::VERSION],
                'runtimeAssessment' => $assess === null ? null : [
                    'unchanged' => $same, 'eligible' => $assess['eligible'], 'ready' => $assess['ready'], 'reasonCodes' => $assess['reasonCodes'],
                    'missingCapabilities' => $assess['missingCapabilities'], 'recommendation' => $assess['recommendation'], 'healthRev' => $row['health_rev'] ?? null,
                ],
                'polling' => ['nextSyncSeconds' => $lock ? 60 : 20],
            ];
        } catch (\Throwable) {
            return [];
        }
    }

    private function config(): ConfigService
    {
        return new ConfigService($this->pdo, $this->now);
    }

    /** Ausstehende Befehle ausliefern (abgelaufene werden nie ausgeliefert, sondern als abgelaufen markiert). @return list<array<string,mixed>> */
    private function deliverCommands(int $conn): array
    {
        $t = $this->ts();
        $this->pdo->prepare("UPDATE connect_commands SET status = 'expired' WHERE connection_id = ? AND status IN ('pending','delivered') AND expires_at <= ?")->execute([$conn, $t]);
        $st = $this->pdo->prepare("SELECT id, agent_key, kind, params, expires_at FROM connect_commands WHERE connection_id = ? AND status IN ('pending','delivered') ORDER BY created_at LIMIT 50");
        $st->execute([$conn]);
        $rows = $st->fetchAll();
        if ($rows) {
            $this->pdo->prepare("UPDATE connect_commands SET status = 'delivered', delivered_at = COALESCE(delivered_at, ?) WHERE connection_id = ? AND status = 'pending'")->execute([$t, $conn]);
        }
        return array_map(static fn($r) => ['id' => $r['id'], 'agent_key' => $r['agent_key'], 'kind' => $r['kind'], 'params' => json_decode((string) $r['params'], true) ?: new \stdClass(), 'expires_at' => str_replace(' ', 'T', (string) $r['expires_at']) . 'Z'], $rows);
    }

    /** Idempotenzschlüssel ausschließlich serverseitig (verbindungsgebunden, ADR-CONNECT-009). */
    public static function runKey(int $conn, string $agent, int $version, string $trigger, ?string $windowUtc, ?string $triggerId): string
    {
        return hash('sha256', "blogsite-connect-run/1\n{$conn}\n{$agent}\n{$version}\n" . ($trigger === 'schedule' ? 'w:' . $windowUtc : 'm:' . $triggerId));
    }

    /** @param array<string,mixed> $e @return array{0:string,1:?string,2:string} [Trigger, Fenster (DATETIME)/null, Kennung] */
    private function runIdentity(array $e): array
    {
        $trigger = self::str($e['trigger'] ?? null, '/^(schedule|manual|command)$/');
        if ($trigger === 'schedule') {
            return [$trigger, self::utc($e['window_utc'] ?? null, false), ''];
        }
        return [$trigger, null, (string) self::str($e['trigger_id'] ?? null, '/^[A-Za-z0-9._:-]{1,64}$/')];
    }

    /**
     * Läufe beginnen/enden (Batch ≤ 50). @param array<string,mixed> $in @return array<string,mixed>
     * @throws \InvalidArgumentException
     */
    public function events(int $conn, array $in): array
    {
        $events = $in['events'] ?? null;
        if (!is_array($events) || !array_is_list($events) || $events === [] || count($events) > 50) {
            throw new \InvalidArgumentException('shape');
        }
        $n = 0;
        foreach ($events as $e) {
            if (!is_array($e)) {
                throw new \InvalidArgumentException('event');
            }
            $type = self::str($e['type'] ?? null, '/^run_(started|failed|cancelled|skipped)$/');
            $key = self::str($e['agent_key'] ?? null, self::KEY);
            $v = self::int($e['config_version'] ?? null, 1000000);
            [$trigger, $window, $tid] = $this->runIdentity($e);
            $at = self::utc($e['at'] ?? null, false);
            $code = self::str($e['code'] ?? null, '/^[a-z0-9_.:-]{1,40}$/', true);
            $attempt = isset($e['attempt']) ? self::int($e['attempt'], 100) : 1;
            if (!$this->config()->mayDeliver($conn, $key)) {
                throw new StaleAssignment();
            }
            $id = $this->ensureAgent($conn, $key, max(1, $v));
            $ik = self::runKey($conn, $key, $v, $trigger, $window, $tid);
            $kind = $trigger === 'schedule' ? 'schedule' : 'manual';
            $this->pdo->prepare("INSERT IGNORE INTO agent_jobs (agent_id, config_version, idempotency_key, trigger_kind, window_utc, state, attempts, max_attempts, available_at, worker_oid, created_at) VALUES (?,?,?,?,?,'queued',0,10,?,?,?)")
                ->execute([$id, $v, $ik, $kind, $window, $at, 'connect:' . $conn, $this->ts()]);
            // nie ein abgeschlossenes Ergebnis überschreiben; Zustand nur vorwärts
            if ($type === 'run_started') {
                $this->pdo->prepare("UPDATE agent_jobs SET state = 'running', attempts = GREATEST(attempts, ?), started_at = COALESCE(started_at, ?), error_code = NULL WHERE idempotency_key = ? AND state IN ('queued','running','retry_wait','failed')")->execute([$attempt, $at, $ik]);
            } else {
                $state = $type === 'run_failed' ? 'failed' : 'cancelled';
                $this->pdo->prepare('UPDATE agent_jobs SET state = ?, finished_at = ?, attempts = GREATEST(attempts, ?), error_code = ? WHERE idempotency_key = ? AND state IN (\'queued\',\'running\',\'retry_wait\')')->execute([$state, $at, $attempt, $type === 'run_skipped' ? 'missed' : ($code ?? 'runner_error'), $ik]);
            }
            ++$n;
        }
        return ['stored' => true, 'receipt' => 'ev-' . $n, 'count' => $n];
    }

    /**
     * Ergebnis idempotent speichern; Prüfaufgabe in derselben Transaktion (ADR-CONNECT-009).
     * @param array<string,mixed> $in @return array{0:int,1:array<string,mixed>} [HTTP-Status, Antwort]
     * @throws \InvalidArgumentException
     */
    public function result(int $conn, array $in): array
    {
        $key = self::str($in['agent_key'] ?? null, self::KEY);
        $v = self::int($in['config_version'] ?? null, 1000000);
        [$trigger, $window, $tid] = $this->runIdentity($in);
        $plain = is_string($in['plaintext_b64'] ?? null);
        $raw = is_string($in[$plain ? 'plaintext_b64' : 'ciphertext_b64'] ?? null) ? base64_decode($in[$plain ? 'plaintext_b64' : 'ciphertext_b64'], true) : false;
        if ($v < 1 || $raw === false || $raw === '') {
            throw new \InvalidArgumentException('shape');
        }
        if ($plain && (!$this->plainAllowed($conn, $tid, $key) || !mb_check_encoding($raw, 'UTF-8'))) {
            return [422, ['error' => 'plaintext_not_allowed']]; // Klartext nur für öffentliche MCP-Aufträge, wenn die Gruppe es erlaubt (ADR-CONNECT-013)
        }
        if (strlen($raw) > self::MAX_RESULT_BYTES || (!$plain && !DraftRepository::isAge($raw))) {
            return [422, ['error' => 'not_age_ciphertext']]; // privater Inhalt nie im Klartext
        }
        if (!$this->config()->mayDeliver($conn, $key)) {
            return [409, ['error' => 'not_assigned']]; // Runtime ist nicht (mehr) die aktive Zuweisung dieses Workloads
        }
        $hash = hash('sha256', $raw);
        if (!is_string($in['cipher_sha256'] ?? null) || !hash_equals($hash, $in['cipher_sha256'])) {
            return [422, ['error' => 'digest_mismatch']];
        }
        $cost = isset($in['cost_cents']) && is_int($in['cost_cents']) && $in['cost_cents'] >= 0 ? $in['cost_cents'] : null;
        $aiMode = in_array($in['ai_mode'] ?? null, ['live', 'batch', 'rules', 'reuse'], true) ? $in['ai_mode'] : null;
        $tokEst = isset($in['tokens_est']) && is_int($in['tokens_est']) && $in['tokens_est'] >= 0 && $in['tokens_est'] < 4000000 ? $in['tokens_est'] : null;
        $ctxItems = isset($in['context_items']) && is_int($in['context_items']) && $in['context_items'] >= 0 && $in['context_items'] < 60000 ? $in['context_items'] : null;
        $tok = static fn(string $k): ?int => isset($in[$k]) && is_int($in[$k]) && $in[$k] >= 0 && $in[$k] < 4000000 ? $in[$k] : null; // gemessene Token (ADR-AI-008), getrennt von der Schätzung
        $tokIn = $tok('tokens_in');
        $tokOut = $tok('tokens_out');
        $outLimit = $tok('out_limit');
        $run = is_string($in['provider_run_id'] ?? null) && preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $in['provider_run_id']) ? $in['provider_run_id'] : null;
        $fin = self::utc($in['finished_at'] ?? null, false);
        $ik = self::runKey($conn, $key, $v, $trigger, $window, $tid);
        $this->pdo->beginTransaction();
        try {
            $agentId = $this->ensureAgent($conn, $key, $v);
            $this->pdo->prepare("INSERT IGNORE INTO agent_jobs (agent_id, config_version, idempotency_key, trigger_kind, window_utc, state, attempts, max_attempts, available_at, worker_oid, created_at) VALUES (?,?,?,?,?,'running',1,10,?,?,?)")
                ->execute([$agentId, $v, $ik, $trigger === 'schedule' ? 'schedule' : 'manual', $window, $fin, 'connect:' . $conn, $this->ts()]);
            $st = $this->pdo->prepare('SELECT id, state FROM agent_jobs WHERE idempotency_key = ? FOR UPDATE');
            $st->execute([$ik]);
            $job = $st->fetch();
            $r = $this->pdo->prepare('SELECT id, cipher_sha256 FROM agent_results WHERE job_id = ?');
            $r->execute([$job['id']]);
            $existing = $r->fetch();
            if ($existing) { // Wiederholung: dieselbe Bestätigung; abweichender Inhalt = Konflikt, nichts wird verändert
                $this->pdo->rollBack();
                return hash_equals((string) $existing['cipher_sha256'], $hash)
                    ? [200, ['stored' => true, 'duplicate' => true, 'receipt' => 'res-' . $existing['id']]]
                    : [409, ['error' => 'conflict']];
            }
            $this->pdo->prepare('INSERT INTO agent_results (job_id, agent_id, ciphertext, cipher_sha256, is_plain, created_at) VALUES (?,?,?,?,?,?)')->execute([$job['id'], $agentId, $raw, $hash, $plain ? 1 : 0, $this->ts()]);
            $rid = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO review_tasks (result_id, agent_id, mcp_job_id, created_at) VALUES (?,?,?,?)')->execute([$rid, $agentId, preg_match('/^job-([0-9A-Z]{26})$/', $tid, $jm) === 1 ? $jm[1] : null, $this->ts()]);
            $this->pdo->prepare("UPDATE agent_jobs SET state = 'succeeded', finished_at = ?, provider_run_id = ?, cost_cents = ?, error_code = NULL WHERE id = ?")->execute([$fin, $run, $cost, $job['id']]);
            if ($aiMode !== null) {
                $this->pdo->prepare('INSERT IGNORE INTO ai_usage (job_id, agent_id, ai_mode, cost_cents, tokens_estimated, tokens_in, tokens_out, out_limit, items_in_context, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$job['id'], $agentId, $aiMode, $cost, $tokEst, $tokIn, $tokOut, $outLimit, $ctxItems, $this->ts()]);
            }
            $this->pdo->commit();
            return [201, ['stored' => true, 'duplicate' => false, 'receipt' => 'res-' . $rid]];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Klartext-Ergebnis nur für einen eigenen, angenommenen MCP-Auftrag einer Gruppe mit mcp_plain = 1 (ADR-CONNECT-013). */
    private function plainAllowed(int $conn, string $tid, string $key = ''): bool
    {
        if (preg_match('/^job-([0-9A-Z]{26})$/', $tid, $m) !== 1) {
            return $this->componentPlain($key);
        }
        $st = $this->pdo->prepare("SELECT g.mcp_plain FROM mcp_jobs j JOIN processing_groups g ON g.id = j.group_id WHERE j.id = ? AND j.claimed_by = ? AND j.operation IN ('article.draft.request','article.revise.request','article.review.request') AND j.state IN ('claimed','running','result_received')");
        $st->execute([$m[1], $conn]);
        $g = $st->fetchColumn();
        return $g !== false && (new \BlogSite\Editorial\EncryptionPolicy($this->pdo))->mcpPlain((int) $g === 1);
    }

    /** Komponenten mit Ergebnis-Zustellung „Klartext“ (delivery=plain): nur solange die Richtlinie „Agent-Ergebnis übernehmen“ Klartext erlaubt (ADR-CONNECT-015). */
    private function componentPlain(string $key): bool
    {
        if ($key === '') {
            return false;
        }
        $st = $this->pdo->prepare('SELECT v.definition FROM workloads w JOIN workload_versions v ON v.workload_id = w.id AND v.version_no = w.current_version WHERE w.workload_key = ?');
        $st->execute([$key]);
        $def = json_decode((string) $st->fetchColumn(), true);
        return is_array($def) && ($def['delivery'] ?? '') === 'plain' && (new \BlogSite\Editorial\EncryptionPolicy($this->pdo))->isPlain('result_import');
    }

    /** Befehlsbestätigungen (idempotent, nur eigene Befehle). @param array<string,mixed> $in @return array<string,mixed> */
    /**
     * Catalogs für den Agent (ADR-CATALOG-011): `list` liefert aktive Catalogs mit Definition; `ingest` übernimmt normalisierte Datensätze
     * öffentlicher Catalogs. Private Catalogs speichern nichts auf dem Server.
     * @param array<string,mixed> $in @return array<string,mixed> @throws \InvalidArgumentException
     */
    public function catalogs(int $conn, array $in): array
    {
        $repo = new \BlogSite\Catalog\CatalogRepository($this->pdo, $this->now);
        if (($in['op'] ?? '') === 'list') {
            $out = [];
            foreach ($repo->all() as $c) {
                if (!$c['enabled']) {
                    continue;
                }
                $g = $repo->get((string) $c['catalog_key']);
                if ($g) {
                    $out[] = ['key' => $c['catalog_key'], 'version' => $g['version_no'], 'visibility' => $c['visibility'], 'definition' => $g['definition']];
                }
            }
            return ['catalogs' => $out];
        }
        if (($in['op'] ?? '') === 'get') { // einzelne Definition (auch inaktiv) für Prüfungen vor der Aktivierung
            $g = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', (string) ($in['catalog'] ?? '')) === 1 ? $repo->get((string) $in['catalog']) : null;
            return $g ? ['catalog' => ['key' => (string) $in['catalog'], 'version' => $g['version_no'], 'visibility' => $g['definition']['visibility'] ?? 'public', 'definition' => $g['definition']]] : ['catalog' => null];
        }
        $kq = new \BlogSite\Knowledge\KnowledgeQuery($this->pdo, $this->now);
        $op = (string) ($in['op'] ?? '');
        $ckey = (string) ($in['catalog'] ?? '');
        $int = static fn(mixed $v): int => is_int($v) ? $v : (is_string($v) && ctype_digit($v) ? (int) $v : 0);
        switch ($op) { // Wissensbasis-Abfragen für Recherche-Werkzeuge (catalog.*) – nur öffentliche, aktive Catalogs
            case 'search':
                return ['results' => $kq->search((string) ($in['q'] ?? ''), preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $ckey) === 1 ? $ckey : '', $int($in['limit'] ?? 10) ?: 10)];
            case 'select':
                $keys = array_values(array_filter((array) ($in['catalogs'] ?? []), static fn($x) => is_string($x) && preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $x) === 1));
                return ['items' => $kq->select($keys, (string) ($in['since'] ?? ''), $int($in['limit'] ?? 25) ?: 25)];
            case 'attributions': // Quellenhinweise der aktiven Quellen (aus den Catalog-Metadaten, nie von der KI formuliert)
                $out = [];
                foreach (array_slice((array) ($in['catalogs'] ?? []), 0, 10) as $k) {
                    $g = is_string($k) && preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $k) === 1 ? $repo->get($k) : null;
                    foreach ((array) ($g['definition']['sources'] ?? []) as $s) {
                        if (!empty($s['enabled']) && !empty($s['attribution'])) {
                            $out[(string) $s['attribution']] = ['text' => (string) $s['attribution'], 'terms' => (string) ($s['terms_url'] ?? '')];
                        }
                    }
                }
                return ['attributions' => array_values($out)];
            case 'get_item':
                return ['item' => $kq->getItem($int($in['id'] ?? 0))];
            case 'get_evidence':
                return ['evidence' => $kq->getEvidence($int($in['id'] ?? 0))];
            case 'get_document':
                return ['document' => $kq->getDocument((string) ($in['url'] ?? ''))];
            case 'get_changes':
                return ['changes' => $kq->getChanges(preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $ckey) === 1 ? $ckey : '', (string) ($in['since'] ?? ''), $int($in['limit'] ?? 20) ?: 20)];
            case 'get_related':
                return ['related' => $kq->getRelated($int($in['id'] ?? 0))];
            case 'gaps':
                return ['gaps' => $kq->gaps(preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $ckey) === 1 ? $ckey : '')];
            case 'document': // Deep-Link-Dokument oder Wissenslücke ablegen; nur für freigegebene Hosts/Pfade des Catalogs
                $g = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $ckey) === 1 ? $repo->get($ckey) : null;
                $lp = $g['definition']['linkPolicy'] ?? null;
                if (!$g || !$g['enabled'] || ($g['definition']['visibility'] ?? '') !== 'public' || \BlogSite\Catalog\LinkPolicy::check($lp, (string) ($in['url'] ?? '')) !== null) {
                    throw new \InvalidArgumentException('host_not_allowed');
                }
                return ['result' => $kq->storeDocument((int) $g['id'], (string) ($in['source'] ?? ''), $in)];
        }
        if (($in['op'] ?? '') === 'enrich') { // Anreicherungsergebnisse eines öffentlichen V2-Catalogs ablegen (ADR-CATALOG-024); private nie
            return ['result' => (new \BlogSite\Catalog\EnrichmentStore($this->pdo, $this->now))->store($repo, $in)];
        }
        if (($in['op'] ?? '') === 'facts') { // strukturierte Fakten (ADR-CATALOG-031, M7): nur öffentliche aktive Catalogs; Schema und Schlüssel werden serverseitig neu geprüft
            $g = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', (string) ($in['catalog'] ?? '')) === 1 ? $repo->get((string) $in['catalog']) : null;
            if (!$g || !$g['enabled'] || ($g['definition']['visibility'] ?? '') !== 'public' || empty($g['definition']['factSchemas'])) {
                throw new \InvalidArgumentException('Fakten nur für öffentliche, aktive Catalogs mit Faktenschema.');
            }
            $cid = $this->pdo->prepare('SELECT id FROM catalogs WHERE catalog_key = ?');
            $cid->execute([(string) $in['catalog']]);
            $url = (string) ($in['url'] ?? '');
            if ($url !== '' && \BlogSite\Catalog\LinkPolicy::check($g['definition']['linkPolicy'] ?? null, $url) !== null) {
                throw new \InvalidArgumentException('host_not_allowed'); // Herkunftsdokument muss der Link-Richtlinie entsprechen
            }
            return ['result' => (new \BlogSite\Knowledge\FactStore($this->pdo, $this->now))->ingest((int) $cid->fetchColumn(), $g['definition'], (array) ($in['facts'] ?? []), ['source' => (string) ($in['source'] ?? ''), 'url' => $url])];
        }
        if (($in['op'] ?? '') === 'enrich_run') { // Zähler eines administrativen Reenrichment-Laufs (ADR-CATALOG-031): nur auf dem zugewiesenen, offenen Lauf
            return ['result' => (new \BlogSite\Catalog\EnrichmentRuns($this->pdo, $this->now))->agentReport($conn, $in)];
        }
        if (($in['op'] ?? '') === 'enrich_cached') { // frisches öffentliches Ergebnis zur selben Adresse und Regelkonfiguration
            return ['cached' => (new \BlogSite\Catalog\EnrichmentStore($this->pdo, $this->now))->cached((string) ($in['url'] ?? ''), (string) ($in['configHash'] ?? ''), (int) ($in['maxAgeDays'] ?? 7))];
        }
        if (in_array($in['op'] ?? '', ['run_start', 'run_end'], true)) { // Laufstatus: nur Zeitpunkt, keine Inhalte
            $name = $this->pdo->prepare('SELECT name FROM connect_connections WHERE id = ?');
            $name->execute([$conn]);
            $repo->activity((string) ($in['catalog'] ?? ''), (string) ($in['source'] ?? ''), (string) $name->fetchColumn(), $in['op'] === 'run_start');
            return ['result' => 'ok'];
        }
        if (($in['op'] ?? '') === 'pricing') { // Kostenmatrix (ADR-AI-007): nur Daten; der Agent meldet die Prüfsumme seines Stands
            return (new \BlogSite\Pricing\CostMatrix($this->pdo, $this->now))->forAgent($conn, (string) ($in['have'] ?? ''));
        }
        if (($in['op'] ?? '') === 'enrich_progress') { // Live-Status der Anreicherung: nur Zähler, keine Inhalte
            $g = $repo->get((string) ($in['catalog'] ?? ''));
            if (!$g) {
                throw new \InvalidArgumentException('catalog');
            }
            $name = $this->pdo->prepare('SELECT name FROM connect_connections WHERE id = ?');
            $name->execute([$conn]);
            (new \BlogSite\Catalog\EnrichmentProgress($this->pdo, $this->now))->report((int) $g['id'], (string) $name->fetchColumn(), $in);
            return ['result' => 'ok'];
        }
        if (($in['op'] ?? '') === 'ingest') {
            $name = $this->pdo->prepare('SELECT name FROM connect_connections WHERE id = ?');
            $name->execute([$conn]);
            $key = (string) ($in['catalog'] ?? '');
            if (preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $key) !== 1 || !is_array($in['records'] ?? null)) {
                throw new \InvalidArgumentException('catalog');
            }
            return ['result' => $repo->ingest($key, (string) ($in['source'] ?? ''), (string) $name->fetchColumn(), $in['records'], ($in['drift'] ?? false) === true, is_string($in['code'] ?? null) ? $in['code'] : 'ok', is_string($in['next'] ?? null) ? $in['next'] : null, is_array($in['info'] ?? null) ? $in['info'] : null)];
        }
        throw new \InvalidArgumentException('op');
    }

    public function ack(int $conn, array $in): array
    {
        $acks = $in['acks'] ?? null;
        if (!is_array($acks) || !array_is_list($acks) || count($acks) > 50) {
            throw new \InvalidArgumentException('shape');
        }
        $res = [];
        foreach ($acks as $a) {
            $id = is_array($a) ? self::str($a['id'] ?? null, '/^[0-9a-f]{26}$/') : throw new \InvalidArgumentException('ack');
            $code = self::str($a['code'] ?? 'ok', '/^[a-z0-9_.:-]{1,40}$/');
            $data = isset($a['data']) ? json_encode($a['data'], JSON_UNESCAPED_SLASHES) : null;
            if ($data !== null && strlen($data) > 2048) {
                throw new \InvalidArgumentException('data');
            }
            $u = $this->pdo->prepare("UPDATE connect_commands SET status = 'acknowledged', acked_at = COALESCE(acked_at, ?), result_code = COALESCE(result_code, ?), result_data = COALESCE(result_data, ?) WHERE id = ? AND connection_id = ? AND status IN ('pending','delivered','acknowledged')");
            $u->execute([$this->ts(), $code, $data, $id, $conn]);
            $res[$id] = $u->rowCount() > 0 || $this->commandExists($conn, $id) ? 'ok' : 'unknown'; // fremde/unbekannte IDs sind nicht unterscheidbar
            if ($u->rowCount() > 0 && is_array($a['data'] ?? null) && is_string($a['data']['thumbprint'] ?? null) && is_string($a['data']['notAfter'] ?? null) && $code === 'ok') {
                try { // Azure-Zertifikat der Runtime: nur öffentliche Angaben (Fingerabdruck, Ablauf)
                    $k = $this->pdo->prepare("SELECT 1 FROM connect_commands WHERE id = ? AND kind = 'azure.cert'");
                    $k->execute([$id]);
                    if ($k->fetchColumn()) {
                        (new \BlogSite\Azure\AzureConnections($this->pdo, $this->now))->reportCertificate($conn, $a['data']['thumbprint'], $a['data']['notAfter'], is_string($a['data']['cert'] ?? null) ? $a['data']['cert'] : null);
                    }
                } catch (\Throwable) {
                }
            }
        }
        return ['stored' => true, 'receipt' => 'ack-' . count($res), 'results' => $res];
    }

    /** Engineering-Auftragsprotokoll des Agents (ADR-CATALOG-030, AP11): claim, heartbeat, draft, report, finish; nur zugewiesene Aufträge der eigenen Verbindung. @param array<string,mixed> $in @return array<string,mixed> */
    public function engineering(int $conn, array $in): array
    {
        $j = new \BlogSite\Catalog\EngineeringJobs($this->pdo, $this->now);
        $run = self::str($in['runId'] ?? null, '/^[0-9A-HJKMNP-TV-Z]{26}$/');
        $tok = fn() => self::str($in['token'] ?? null, '/^[0-9a-f]{16}$/');
        switch ($in['op'] ?? '') {
            case 'claim':
                return $j->claim($conn, $run, (string) self::str($in['agent_version'] ?? '', '/^[A-Za-z0-9._+-]{0,40}$/', true));
            case 'heartbeat':
                return $j->heartbeat($conn, $run, $tok(), ['used' => is_array($in['used'] ?? null) ? $in['used'] : [], 'progress' => is_array($in['progress'] ?? null) ? $in['progress'] : null, 'steps' => is_array($in['steps'] ?? null) ? $in['steps'] : null]);
            case 'draft':
                return $j->draft($conn, $run, $tok(), (string) self::str($in['target'] ?? null, '/^[a-z0-9][a-z0-9.-]{2,59}$/'), is_array($in['config'] ?? null) ? $in['config'] : throw new \InvalidArgumentException('config'));
            case 'report':
                return $j->report($conn, $run, $tok(), self::int($in['version'] ?? null, 100000), (string) self::str($in['configHash'] ?? null, '/^[0-9a-f]{64}$/'), (string) ($in['kind'] ?? ''),
                    is_array($in['metrics'] ?? null) ? $in['metrics'] : [], is_array($in['findings'] ?? null) && array_is_list($in['findings']) ? $in['findings'] : [], ($in['simulated'] ?? true) !== false, (string) ($in['idempotencyKey'] ?? ''));
            case 'replay': // isolierter Server-Replay des Entwurfs (AP12): nichts wird gespeichert
                return $j->replay($conn, $run, $tok(), self::int($in['version'] ?? null, 100000), is_array($in['records'] ?? null) && array_is_list($in['records']) ? $in['records'] : [], is_array($in['enrichment'] ?? null) && array_is_list($in['enrichment']) ? $in['enrichment'] : [], is_array($in['documents'] ?? null) && array_is_list($in['documents']) ? $in['documents'] : [], is_array($in['documentFailures'] ?? null) && array_is_list($in['documentFailures']) ? $in['documentFailures'] : [], is_array($in['facts'] ?? null) && array_is_list($in['facts']) ? $in['facts'] : []);
            case 'finish':
                return $j->finish($conn, $run, $tok(), (string) ($in['state'] ?? ''), is_string($in['finding'] ?? null) ? $in['finding'] : null, is_array($in['used'] ?? null) ? $in['used'] : null, is_array($in['progress'] ?? null) ? $in['progress'] : null, is_array($in['steps'] ?? null) && array_is_list($in['steps']) ? $in['steps'] : null);
            default:
                throw new \InvalidArgumentException('op');
        }
    }

    private function commandExists(int $conn, string $id): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM connect_commands WHERE id = ? AND connection_id = ? AND status = \'acknowledged\'');
        $st->execute([$id, $conn]);
        return $st->fetchColumn() !== false;
    }

    // ---- Administration ------------------------------------------------------------------------------------------------------------------

    /**
     * Definitionsvorschlag einer Runtime (auf Anforderung): nur freigegebene Felder; wird nie automatisch übernommen (ADR-PLATFORM-002).
     * @param array<string,mixed> $in @return array<string,mixed> @throws \InvalidArgumentException
     */
    public function propose(int $conn, array $in): array
    {
        $key = self::str($in['agent_key'] ?? null, self::KEY);
        $v = self::int($in['config_version'] ?? null, 1000000);
        if (!is_array($in['definition'] ?? null) || array_is_list($in['definition'])) {
            throw new \InvalidArgumentException('definition');
        }
        $def = ConfigService::validateDefinition($in['definition']); // unbekannte Felder (z. B. publish, Schlüssel) → Ablehnung
        $json = ConfigService::canonical($def);
        $sum = hash('sha256', $json);
        $this->pdo->prepare("INSERT INTO workload_proposals (connection_id, local_key, config_version, definition, checksum, status, received_at) VALUES (?,?,?,?,?,'pending',?)
            ON DUPLICATE KEY UPDATE status = IF(checksum = VALUES(checksum), status, 'pending'), config_version = VALUES(config_version), definition = VALUES(definition), checksum = VALUES(checksum), received_at = VALUES(received_at)")
            ->execute([$conn, $key, max(1, $v), $json, $sum, $this->ts()]);
        return ['stored' => true, 'receipt' => 'def-' . substr($sum, 0, 12)];
    }

    /** @return string Befehls-ID @throws \InvalidArgumentException */
    public function enqueueCommand(int $conn, ?string $agentKey, string $kind, string $byOid, array $params = []): string
    {
        if (!in_array($kind, self::KINDS, true) || ($agentKey !== null && !preg_match(self::KEY, $agentKey))) {
            throw new \InvalidArgumentException('command');
        }
        $json = json_encode($params === [] ? new \stdClass() : $params, JSON_UNESCAPED_SLASHES);
        if (strlen((string) $json) > 1024) {
            throw new \InvalidArgumentException('params');
        }
        $now = ($this->now)();
        $id = sprintf('%010x', $now->getTimestamp()) . bin2hex(random_bytes(8));
        $this->pdo->prepare('INSERT INTO connect_commands (id, connection_id, agent_key, kind, params, expires_at, created_by, created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$id, $conn, $agentKey, $kind, $json, $this->ts($now->modify('+' . self::COMMAND_TTL . ' seconds')), $byOid, $this->ts($now)]);
        return $id;
    }

    /** @return list<array<string,mixed>> */
    public function commands(int $conn, int $limit = 20): array
    {
        $t = $this->ts();
        $this->pdo->prepare("UPDATE connect_commands SET status = 'expired' WHERE connection_id = ? AND status IN ('pending','delivered') AND expires_at <= ?")->execute([$conn, $t]);
        $st = $this->pdo->prepare('SELECT id, agent_key, kind, status, created_at, delivered_at, acked_at, result_code, expires_at FROM connect_commands WHERE connection_id = ? ORDER BY created_at DESC LIMIT ' . (int) $limit);
        $st->execute([$conn]);
        return $st->fetchAll();
    }

    /**
     * Gemeldete Laufzeitsicht (nur Tatsachen). Zustände: online, offline, paused, error, unsynced, cert_expired.
     * @return list<array<string,mixed>>
     */
    public function overview(?int $only = null): array
    {
        $now = ($this->now)();
        $out = [];
        $rows = $this->pdo->query("SELECT c.id, c.name, c.type, c.status, c.last_seen_at, rt.reported_at, rt.agent_version, rt.commands_supported, rt.protocol_version, rt.build, rt.runtime_caps, rt.health_json, rt.health_rev, rt.health_at, rt.clock_skew_s, rt.scheduler_state, rt.outbox_pending, rt.outbox_failed, rt.grant_valid_until, (SELECT MAX(k.not_after) FROM connect_certs k WHERE k.connection_id = c.id AND k.status = 'current') AS cert_not_after FROM connect_connections c LEFT JOIN connect_runtime rt ON rt.connection_id = c.id WHERE c.type != 'author_app' AND c.status IN ('active','pending','disabled') ORDER BY c.name")->fetchAll();
        $ackr = new CockpitAck($this->pdo, $this->now);
        $acks = $ackr->all();
        foreach ($rows as $c) {
            if ($only !== null && (int) $c['id'] !== $only) {
                continue; // nur die angefragte Verbindung aufbereiten (Sync bleibt klein)
            }
            $cid = (int) $c['id'];
            $c['outbox_failed_raw'] = (int) ($c['outbox_failed'] ?? 0); // Cockpit zurücksetzen: quittierter Stand zählt nicht mit
            $c['outbox_failed'] = $ackr->effective('outbox_failed:' . $cid, $c['outbox_failed_raw'], $acks);
            $st = $this->pdo->prepare('SELECT a.id, a.local_key, a.current_version, a.enabled, s.* FROM agents a LEFT JOIN connect_agent_status s ON s.agent_id = a.id WHERE a.connection_id = ? AND a.enabled = 1 ORDER BY a.local_key');
            $st->execute([$cid]);
            $cmd = $this->pdo->prepare("SELECT COUNT(*) FROM connect_commands WHERE connection_id = ? AND status IN ('pending','delivered') AND expires_at > ?");
            $cmd->execute([$cid, $this->ts($now)]);
            $rep = $c['reported_at'] ? new \DateTimeImmutable((string) $c['reported_at'], new \DateTimeZone('UTC')) : null;
            $out[] = $c + ['agents' => $st->fetchAll(), 'pending_commands' => (int) $cmd->fetchColumn(), 'commands' => $this->commands($cid, 10), 'health' => $this->health($c, $rep, $now)];
        }
        return $out;
    }

    /** @param array<string,mixed> $c */
    private function health(array $c, ?\DateTimeImmutable $reported, \DateTimeImmutable $now): string
    {
        if ($c['cert_not_after'] !== null && (string) $c['cert_not_after'] <= $this->ts($now)) {
            return 'cert_expired';
        }
        if ($reported === null) {
            return 'unsynced';
        }
        if ($c['status'] === 'disabled' || $c['scheduler_state'] === 'paused') {
            return 'paused';
        }
        if ($now->getTimestamp() - $reported->getTimestamp() > 180) {
            return 'offline';
        }
        return $c['scheduler_state'] === 'running' && (int) $c['outbox_failed'] === 0 ? 'online' : 'error';
    }
}
