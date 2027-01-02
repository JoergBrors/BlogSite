<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

use BlogSite\Connect\AgentPush;

/**
 * Agent-Server-Integration des Engineering-Workflows (ADR-CATALOG-030, AP11).
 * Der Server ruft nichts ab: ein Auftrag wird einer Runtime zugewiesen (Befehl engineering.run), der Agent übernimmt ihn per Lease (claim),
 * meldet Fortschritt (heartbeat), lädt Entwurf und Berichte hash-gebunden und idempotent hoch (draft, report) und schließt ab (finish).
 * Jede Methode arbeitet nur auf der authentifizierten Verbindung und nur auf dem ihr zugewiesenen Auftrag.
 */
final class EngineeringJobs
{
    public const LEASE_SECONDS = 120;
    public const MAX_ATTEMPTS = 3;
    private const KINDS = ['dryrun', 'quality', 'security'];
    private EngineeringStore $store;

    /** @param callable():\DateTimeImmutable $now */
    public function __construct(private \PDO $pdo, private $now)
    {
        $this->store = new EngineeringStore($pdo, $now);
    }

    /** Zusätzliche Telemetrie des Agents (getrennt vom Budget): nur wachsend, begrenzt. */
    public const MAX_FINDINGS = 500;
    public const TELEMETRY = ['fixtureHits', 'cacheHits', 'wallMs', 'cycles'];

    /**
     * Fortschritt passend zum Auftragszustand: ein abgeschlossener oder pausierter Auftrag zeigt nie „running“ (auch bei älteren Zeilen und verspäteten Heartbeats).
     * @param array<string,mixed>|null $progress @return array<string,mixed>|null
     */
    public static function progressFor(?array $progress, string $state): ?array
    {
        if ($progress === null) {
            return null;
        }
        if (in_array($state, ['done', 'failed', 'cancelled', 'exhausted', 'paused'], true) && ($progress['status'] ?? null) !== $state) {
            $progress['status'] = $state;
            $progress['final'] = true;
        }
        return $progress;
    }

    /** @param array<string,mixed> $u @param array<string,mixed> $in @return array<string,mixed> */
    private function mergeUsed(array $u, array $in): array
    {
        foreach (['requests', 'seconds', 'iterations'] as $k) {
            $u[$k] = max((int) ($u[$k] ?? 0), min(10000000, max(0, (int) ($in[$k] ?? 0)))); // nur wachsend: keine Rückstellung des Budgets
        }
        foreach (self::TELEMETRY as $k) {
            $u[$k] = max((int) ($u[$k] ?? 0), min(1000000000, max(0, (int) ($in[$k] ?? 0))));
        }
        return $u;
    }

    private function ts(?\DateTimeImmutable $t = null): string
    {
        return ($t ?? ($this->now)())->format('Y-m-d H:i:s');
    }

    /** @return array<string,mixed> */
    private function row(string $runId, int $conn): array
    {
        $st = $this->pdo->prepare('SELECT * FROM eng_runs WHERE id = ? AND dispatch_conn = ?'); // fremde Verbindung = unbekannt
        $st->execute([$runId, $conn]);
        $r = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$r) {
            throw new \InvalidArgumentException('Auftrag nicht gefunden.');
        }
        return $r;
    }

    private function holds(array $r, string $token): bool
    {
        return $r['claim_token'] !== null && hash_equals((string) $r['claim_token'], $token) && $r['lease_until'] !== null && $r['lease_until'] > $this->ts();
    }

    /** Auftrag einer Runtime zuweisen und den Befehl einstellen. Idempotent: bereits zugewiesene Läufe bleiben bei ihrer Verbindung. @param array<string,mixed> $input @return array<string,mixed> */
    public function dispatch(string $runId, string $owner, int $conn, array $input, bool $again = false): array
    {
        $r = $this->store->run($runId, $owner);
        $json = (string) json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 2_600_000) { // Fixtures bis 2 000 000 Zeichen (MCP-Grenze) plus Eingaben; Spalte eng_runs.input ist MEDIUMTEXT (Migration 069)
            throw new \InvalidArgumentException('Eingabe zu groß.');
        }
        $st = $this->pdo->prepare('SELECT dispatch_conn, claim_token, lease_until FROM eng_runs WHERE id = ?');
        $st->execute([$runId]);
        $cur = $st->fetch(\PDO::FETCH_ASSOC);
        if ($cur['dispatch_conn'] !== null && !$again) {
            return ['runId' => $runId, 'dispatched' => false, 'state' => $r['state']];
        }
        if ($again) { // erneute Zuweisung (erneut testen/fortsetzen): nur wenn kein Agent den Auftrag gerade hält und der Lauf nicht endgültig beendet ist
            if ($cur['claim_token'] !== null && $cur['lease_until'] > $this->ts()) {
                throw new \InvalidArgumentException('Der Auftrag wird gerade vom Agent bearbeitet.');
            }
            if (!in_array($r['state'], ['queued', 'done', 'failed', 'paused'], true)) {
                throw new \InvalidArgumentException('Lauf ist beendet (' . $r['state'] . '): neuen Lauf starten.');
            }
            $this->pdo->prepare("UPDATE eng_runs SET state = 'queued', claim_token = NULL, lease_until = NULL, attempts = 0, cancel_flag = 0, finding = NULL, updated_at = ? WHERE id = ?")->execute([$this->ts(), $runId]);
        }
        $this->pdo->prepare('UPDATE eng_runs SET input = ?, dispatch_conn = ?, updated_at = ? WHERE id = ?')->execute([$json, $conn, $this->ts(), $runId]);
        $cmd = (new AgentPush($this->pdo, $this->now))->enqueueCommand($conn, null, 'engineering.run', $owner, ['runId' => $runId]);
        return ['runId' => $runId, 'dispatched' => true, 'commandId' => $cmd, 'state' => $r['state']];
    }

    /** Auftrag übernehmen (Lease). Gleicher Agent darf nach Ablauf wieder übernehmen (Wiederaufnahme); parallele Übernahme wird abgelehnt. @return array<string,mixed> */
    public function claim(int $conn, string $runId, string $agentVersion): array
    {
        $r = $this->row($runId, $conn);
        if (in_array($r['state'], ['done', 'failed', 'cancelled', 'exhausted'], true)) {
            return ['status' => 'closed', 'state' => $r['state']];
        }
        if ($r['cancel_flag']) {
            return ['status' => 'cancelled'];
        }
        if ($r['claim_token'] !== null && $r['lease_until'] > $this->ts()) {
            return ['status' => 'held']; // Lease eines anderen (oder desselben, noch laufenden) Prozesses
        }
        if ((int) $r['attempts'] >= self::MAX_ATTEMPTS) {
            $this->pdo->prepare("UPDATE eng_runs SET state = 'failed', finding = ?, claim_token = NULL, updated_at = ? WHERE id = ? AND state IN ('queued','running','paused')")->execute(['too_many_attempts: Der Agent hat den Auftrag mehrfach nicht abgeschlossen.', $this->ts(), $runId]);
            return ['status' => 'closed', 'state' => 'failed'];
        }
        $token = bin2hex(random_bytes(8));
        $u = $this->pdo->prepare("UPDATE eng_runs SET claim_token = ?, lease_until = ?, heartbeat_at = ?, agent_version = ?, attempts = attempts + 1, state = IF(state IN ('queued','paused','failed'), 'running', state), updated_at = ?
            WHERE id = ? AND dispatch_conn = ? AND (claim_token IS NULL OR lease_until <= ?)"); // atomar: nur ein Gewinner
        $now = ($this->now)();
        $u->execute([$token, $this->ts($now->modify('+' . self::LEASE_SECONDS . ' seconds')), $this->ts($now), substr($agentVersion, 0, 40), $this->ts($now), $runId, $conn, $this->ts($now)]);
        if ($u->rowCount() !== 1) {
            return ['status' => 'held'];
        }
        $r = $this->row($runId, $conn);
        $drafts = $this->pdo->prepare('SELECT version, config_hash, status FROM eng_drafts WHERE run_id = ? ORDER BY version DESC LIMIT 1');
        $drafts->execute([$runId]);
        $in = json_decode((string) ($r['input'] ?? '{}'), true) ?: [];
        return ['seed' => $this->seed($runId, $in), 'status' => 'claimed', 'token' => $token, 'leaseSeconds' => self::LEASE_SECONDS, 'runId' => $runId, 'goal' => $r['goal'], 'budget' => json_decode((string) $r['budget'], true), 'used' => json_decode((string) $r['used'], true),
            'input' => json_decode((string) ($r['input'] ?? '{}'), true) ?: new \stdClass(), 'progress' => json_decode((string) ($r['progress'] ?? 'null'), true), 'attempt' => (int) $r['attempts'], 'latestDraft' => $drafts->fetch(\PDO::FETCH_ASSOC) ?: null];
    }

    /** Ausgangskonfiguration des Auftrags: eine Entwurfsversion dieses Laufs oder die aktive (öffentliche) Definition eines Catalogs. Private Catalogs werden nie zentral ausgeliefert. @param array<string,mixed> $in @return array<string,mixed>|null */
    private function seed(string $runId, array $in): ?array
    {
        if (($in['seedVersion'] ?? 0) > 0) {
            try {
                return (array) $this->store->draftBy($runId, (int) $in['seedVersion'])['config'];
            } catch (\InvalidArgumentException) {
                return null;
            }
        }
        if (is_string($in['seedCatalog'] ?? null) && preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $in['seedCatalog']) === 1) {
            $g = (new CatalogRepository($this->pdo, $this->now))->get($in['seedCatalog']);
            return $g && ($g['definition']['visibility'] ?? '') === 'public' ? (array) $g['definition'] : null;
        }
        return null;
    }

    /** Lebenszeichen mit Fortschritt; verlängert die Lease und meldet Abbruch/Pause. Verbrauch wird absolut gesetzt (idempotent), nie nur addiert. @param array<string,mixed> $in @return array<string,mixed> */
    public function heartbeat(int $conn, string $runId, string $token, array $in): array
    {
        $r = $this->row($runId, $conn);
        if (!$this->holds($r, $token)) {
            return ['stop' => 'lease_lost'];
        }
        if (isset($in['steps']) && is_array($in['steps']) && array_is_list($in['steps'])) {
            $this->store->syncSteps($runId, $in['steps']);
        }
        $b = json_decode((string) $r['budget'], true);
        $u = json_decode((string) $r['used'], true);
        $u = $this->mergeUsed($u, (array) ($in['used'] ?? []));
        $prog = isset($in['progress']) && is_array($in['progress']) ? mb_substr((string) json_encode($in['progress']), 0, 4000) : $r['progress'];
        $now = ($this->now)();
        $this->pdo->prepare('UPDATE eng_runs SET used = ?, iteration = ?, progress = ?, heartbeat_at = ?, lease_until = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($u), $u['iterations'], $prog, $this->ts($now), $this->ts($now->modify('+' . self::LEASE_SECONDS . ' seconds')), $this->ts($now), $runId]);
        $stop = null;
        if ($r['cancel_flag']) {
            $stop = 'cancel';
        } elseif ($r['state'] === 'paused') {
            $stop = 'pause';
        } elseif ($u['requests'] > $b['maxRequests'] || $u['seconds'] > $b['maxSeconds'] || $u['iterations'] > $b['maxIterations']) {
            $stop = 'budget';
        }
        return ['stop' => $stop, 'leaseSeconds' => self::LEASE_SECONDS];
    }

    /** Entwurf des Agents speichern (Validierung und Versionierung wie bei MCP). @param array<string,mixed> $config @return array<string,mixed> */
    public function draft(int $conn, string $runId, string $token, string $target, array $config): array
    {
        $r = $this->row($runId, $conn);
        if (!$this->holds($r, $token)) {
            throw new \InvalidArgumentException('lease_lost');
        }
        $d = $this->store->saveDraft($runId, (string) $r['owner'], 'catalog', $target, $config);
        return ['version' => (int) $d['version'], 'configHash' => $d['config_hash']];
    }

    /**
     * Bericht des Agents: gebunden an Entwurfsversion und deren Hash; idempotent über den Schlüssel; Herkunft „agent“, simulierte Anteile gekennzeichnet.
     * @param array<string,mixed> $metrics @param list<array<string,mixed>> $findings @return array<string,mixed>
     */
    public function report(int $conn, string $runId, string $token, int $version, string $configHash, string $kind, array $metrics, array $findings, bool $simulated, string $idemKey): array
    {
        $r = $this->row($runId, $conn);
        if (!$this->holds($r, $token)) {
            throw new \InvalidArgumentException('lease_lost');
        }
        if (!in_array($kind, self::KINDS, true) || preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $idemKey) !== 1) {
            throw new \InvalidArgumentException('Bericht ungültig.');
        }
        $d = $this->store->draftBy($runId, $version);
        if (!hash_equals((string) $d['config_hash'], $configHash)) {
            throw new \InvalidArgumentException('stale_draft: Der Bericht gehört nicht zur aktuellen Entwurfsversion.'); // Versionsbindung
        }
        $key = hash('sha256', $idemKey);
        $ex = $this->pdo->prepare('SELECT report_hash, verdict FROM eng_reports WHERE draft_id = ? AND idem_key = ?');
        $ex->execute([(int) $d['id'], $key]);
        if ($row = $ex->fetch(\PDO::FETCH_ASSOC)) {
            return ['stored' => true, 'duplicate' => true, 'reportHash' => $row['report_hash'], 'verdict' => $row['verdict']];
        }
        $clean = [];
        foreach (array_slice($findings, 0, self::MAX_FINDINGS) as $f) {
            $row = ['id' => mb_substr((string) ($f['id'] ?? ''), 0, 80), 'verdict' => (string) ($f['verdict'] ?? ''), 'critical' => !empty($f['critical']), 'detail' => mb_substr((string) ($f['detail'] ?? ''), 0, 300)];
            if (isset($f['scope']) && is_string($f['scope'])) {
                $row['scope'] = mb_substr($f['scope'], 0, 80);
            }
            if (in_array($f['severity'] ?? null, ['critical', 'error', 'warning', 'info'], true)) {
                $row['severity'] = $f['severity'];
            }
            foreach (['value', 'threshold'] as $k) { // Messwert und Grenzwert: nur Skalare
                if (isset($f[$k]) && (is_int($f[$k]) || is_float($f[$k]) || is_bool($f[$k]))) {
                    $row[$k] = $f[$k];
                } elseif (isset($f[$k]) && is_string($f[$k])) {
                    $row[$k] = mb_substr($f[$k], 0, 80);
                }
            }
            if (in_array($f['op'] ?? null, ['min', 'max', 'zero'], true)) {
                $row['op'] = $f['op'];
            }
            if (isset($f['evidence']) && is_array($f['evidence'])) { // konkrete Belege: höchstens 3, je Beleg begrenzt
                $row['evidence'] = array_map(static fn($e) => self::boundedJson($e, 1500), array_slice(array_values($f['evidence']), 0, 3)); // immer gültiges JSON, nie mitten im Text gekürzt
            }
            $clean[] = $row;
        }
        $metrics = self::cleanEvidence($metrics);
        $metrics += ['findingsReceived' => count($findings), 'findingsStored' => count($clean), 'findingsTruncatedServer' => count($findings) > count($clean)];
        $rep = $this->store->saveReport((int) $d['id'], $kind, $metrics + ['simulated' => $simulated], $clean);
        $this->pdo->prepare("UPDATE eng_reports SET origin = 'agent', simulated = ?, idem_key = ? WHERE draft_id = ? AND report_hash = ? AND idem_key IS NULL ORDER BY id DESC LIMIT 1")->execute([$simulated ? 1 : 0, $key, (int) $d['id'], $rep['reportHash']]);
        return ['stored' => true, 'duplicate' => false, 'reportHash' => $rep['reportHash'], 'verdict' => $rep['verdict']];
    }

    public const MAX_EVIDENCE_ITEMS = 60;
    public const MAX_EVIDENCE_ITEM_BYTES = 16000;

    /** Gültiges JSON mit Größenbegrenzung: zu große Werte werden durch eine strukturierte Zusammenfassung ersetzt (nie abgeschnittener Text). */
    public static function boundedJson(mixed $v, int $max): string
    {
        $j = (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (strlen($j) <= $max) {
            return $j;
        }
        return (string) json_encode(['_truncated' => true, 'originalBytes' => strlen($j), 'keys' => is_array($v) ? array_slice(array_map('strval', array_keys($v)), 0, 12) : [], 'hint' => 'vollständig über engineering_evidence abrufbar'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Strukturierte Evidence des Agents (metrics.evidence.classification / factSamples): nur diese Listen, höchstens 60 Einträge, je Eintrag höchstens 16 KB gültiges JSON;
     * zu große Einträge werden durch eine gültige Zusammenfassung mit Adresse und Status ersetzt.
     * @param array<string,mixed> $metrics @return array<string,mixed>
     */
    public static function cleanEvidence(array $metrics): array
    {
        if (!isset($metrics['evidence'])) {
            return $metrics;
        }
        $in = is_array($metrics['evidence']) ? $metrics['evidence'] : [];
        $out = [];
        foreach (['classification', 'factSamples'] as $k) {
            $list = [];
            foreach (array_slice(array_values((array) ($in[$k] ?? [])), 0, self::MAX_EVIDENCE_ITEMS) as $e) {
                if (!is_array($e)) {
                    continue;
                }
                $j = (string) json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
                $list[] = strlen($j) <= self::MAX_EVIDENCE_ITEM_BYTES ? $e : ['url' => mb_substr((string) ($e['url'] ?? ''), 0, 300), 'status' => (string) ($e['status'] ?? $e['type'] ?? ''), '_truncated' => true, 'originalBytes' => strlen($j)];
            }
            $out[$k] = $list;
        }
        $metrics['evidence'] = $out;
        return $metrics;
    }

    /** Isolierter Replay der Daten eines Dry-Runs gegen den Entwurf dieser Version (Server-Code, Rollback; AP12). @param list<array<string,mixed>> $records @param list<array<string,mixed>> $enrich @return array<string,mixed> */
    public function replay(int $conn, string $runId, string $token, int $version, array $records, array $enrich, array $documents = [], array $documentFailures = [], array $facts = []): array
    {
        $r = $this->row($runId, $conn);
        if (!$this->holds($r, $token)) {
            throw new \InvalidArgumentException('lease_lost');
        }
        $d = $this->store->draftBy($runId, $version);
        return (new EngineeringReplay($this->pdo, $this->now))->run((array) $d['config'], $records, $enrich, $documents, $documentFailures, $facts);
    }

    /** Abschluss: done/failed/exhausted/paused/cancelled; Lease wird freigegeben. @return array<string,mixed> */
    public function finish(int $conn, string $runId, string $token, string $state, ?string $finding, ?array $used = null, ?array $progress = null, ?array $steps = null): array
    {
        $r = $this->row($runId, $conn);
        if (!$this->holds($r, $token)) {
            return ['applied' => false, 'reason' => 'lease_lost'];
        }
        if (!in_array($state, ['done', 'failed', 'exhausted', 'paused', 'cancelled'], true)) {
            throw new \InvalidArgumentException('Zustand ungültig.');
        }
        if ($r['cancel_flag']) {
            $state = 'cancelled';
        }
        // Zustand, Verbrauch und finaler Fortschritt in EINER Anweisung: nie „running“ bei abgeschlossenem Auftrag.
        $u = $this->mergeUsed((array) json_decode((string) $r['used'], true), $used ?? []);
        $p = self::progressFor($progress ?? (json_decode((string) ($r['progress'] ?? 'null'), true) ?: ['status' => $state]), $state) ?? ['status' => $state];
        $p['status'] = $state;
        $p['final'] = true;
        $this->pdo->prepare("UPDATE eng_runs SET state = ?, finding = ?, used = ?, iteration = ?, progress = ?, claim_token = NULL, lease_until = NULL, updated_at = ? WHERE id = ? AND state IN ('running','queued','paused')")
            ->execute([$state, $finding !== null ? mb_substr($finding, 0, 500) : null, json_encode($u), (int) ($u['iterations'] ?? 0), mb_substr((string) json_encode($p), 0, 4000), $this->ts(), $runId]);
        if ($steps !== null) {
            $this->store->syncSteps($runId, $steps); // Schritte bleiben auch bei vorzeitigem Abbruch erhalten
        }
        $added = in_array($state, ['failed', 'exhausted', 'cancelled'], true) ? $this->store->ensureTerminalReports($runId, $state) : [];
        return ['applied' => true, 'state' => $state] + ($added !== [] ? ['placeholderReports' => $added] : []);
    }

    /** Abbruch durch den Besitzer: Flag für den Agenten (beim nächsten Heartbeat) und sofort für nicht übernommene Aufträge. */
    public function requestCancel(string $runId, string $owner): void
    {
        $this->store->run($runId, $owner);
        $this->pdo->prepare('UPDATE eng_runs SET cancel_flag = 1, updated_at = ? WHERE id = ?')->execute([$this->ts(), $runId]);
    }

    /** Verwaiste Aufträge (Lease abgelaufen, nicht abgeschlossen) wieder übernehmbar machen bzw. nach zu vielen Versuchen beenden. @return int Anzahl */
    public function reapExpired(): int
    {
        $st = $this->pdo->prepare("UPDATE eng_runs SET claim_token = NULL, state = IF(attempts >= ?, 'failed', state), finding = IF(attempts >= ?, 'too_many_attempts: Lease mehrfach abgelaufen.', finding), updated_at = ?
            WHERE claim_token IS NOT NULL AND lease_until <= ? AND state IN ('queued','running','paused')");
        $t = $this->ts();
        $st->execute([self::MAX_ATTEMPTS, self::MAX_ATTEMPTS, $t, $t]);
        return $st->rowCount();
    }
}
