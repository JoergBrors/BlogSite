<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

use BlogSite\Connect\AgentPush;

/**
 * Administratives Reenrichment (ADR-CATALOG-031, M2). Der Server plant, beauftragt und protokolliert; abgerufen und ausgewertet wird ausschließlich am Agent
 * (Befehl enrichment.run). Nur öffentliche, aktive V2-Catalogs mit Anreicherung (wie der Nachlauf); höchstens ein offener Lauf je Catalog; idempotent;
 * Budget hart begrenzt. Ein Abbruch verhindert die Meldung, stoppt aber einen bereits gestarteten, begrenzten Durchgang am Agent nicht.
 */
final class EnrichmentRuns
{
    public const MODES = ['dry_run', 'stale_only', 'from_cache', 'force_fetch', 'retry_failed', 'full'];
    public const MAX_LIMIT = 500;
    public const EXPIRE_SECONDS = 86400;
    private const SCOPE = ['source' => '/^[a-z0-9][a-z0-9-]{1,38}$/', 'rule' => '/^[a-z][a-z0-9-]{1,38}$/', 'record' => '/^[a-z0-9][a-z0-9._:-]{0,127}$/i', 'adapter' => '/^[a-z][a-z0-9-]{1,38}$/', 'evaluatedConfigHash' => '/^[0-9a-f]{16}$/'];
    private const COUNTERS = ['inScope', 'selected', 'processed', 'ok', 'failed', 'deferred', 'requests', 'cacheHits', 'bytes', 'ms', 'overBudget', 'stored', 'docsPersisted', 'docsPersistFailed', 'factsInserted', 'factsUpdated'];
    private CatalogRepository $repo;

    /** @param callable():\DateTimeImmutable $now */
    public function __construct(private \PDO $pdo, private $now)
    {
        $this->repo = new CatalogRepository($pdo, $now);
    }

    /**
     * Lauf beauftragen (mode dry_run = Plan). @param array<string,mixed> $scope @return array<string,mixed>
     */
    public function request(string $catalog, string $mode, array $scope, int $limit, string $by, ?string $idem = null, ?int $proposalId = null, ?int $version = null, ?string $planHash = null): array
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('Modus unbekannt (erlaubt: ' . implode(', ', self::MODES) . ').');
        }
        $c = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $catalog) === 1 ? $this->repo->get($catalog) : null;
        if (!$c || !$c['enabled'] || (int) ($c['definition']['schemaVersion'] ?? 1) !== 2 || empty($c['definition']['enrichment']['enabled']) || ($c['definition']['visibility'] ?? 'public') !== 'public') {
            throw new \InvalidArgumentException('Reenrichment nur für aktive öffentliche Catalogs mit aktiver Anreicherung.');
        }
        $clean = self::cleanScope($scope);
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $key = hash('sha256', json_encode([$catalog, $mode, $clean, $limit, $idem], JSON_UNESCAPED_SLASHES));
        $this->expire();
        $open = $this->pdo->prepare("SELECT * FROM enrichment_runs WHERE catalog_key = ? AND state = 'queued' ORDER BY created_at DESC LIMIT 1");
        $open->execute([$catalog]);
        if (($row = $open->fetch()) !== false) {
            if ((string) $row['idem_key'] === $key) {
                return $this->view($row) + ['reused' => true];
            }
            throw new \InvalidArgumentException('Für diesen Catalog läuft bereits ein Auftrag (' . $row['id'] . '); erst Ergebnis abwarten oder abbrechen.');
        }
        // Nur eine aktive Runtime, die den Befehl meldet (ältere Agents kennen enrichment.run nicht): nie an eine Runtime senden, die ihn ablehnen würde
        $rt = $this->pdo->query("SELECT c.id FROM connect_connections c JOIN connect_runtime rt ON rt.connection_id = c.id WHERE c.status = 'active' AND FIND_IN_SET('agent.sync', c.scopes) > 0 AND FIND_IN_SET('enrichment.run', rt.commands_supported) > 0 ORDER BY c.name LIMIT 1")->fetchColumn();
        if ($rt === false) {
            throw new \InvalidArgumentException('Keine aktive Runtime mit Fähigkeit enrichment.run (Agent aktualisieren).');
        }
        $rt = (int) $rt;
        $id = self::ulid();
        $now = ($this->now)()->format('Y-m-d H:i:s');
        $cmd = (new AgentPush($this->pdo, $this->now))->enqueueCommand($rt, null, 'enrichment.run', $by, ['runId' => $id, 'catalog' => $catalog, 'mode' => $mode, 'scope' => $clean === [] ? new \stdClass() : $clean, 'limit' => $limit]);
        $this->pdo->prepare('INSERT INTO enrichment_runs (id, catalog_key, mode, scope, budget, state, idem_key, connection_id, command_id, created_by, created_at, proposal_id, catalog_version, plan_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $catalog, $mode, (string) json_encode($clean === [] ? new \stdClass() : $clean), (string) json_encode(['records' => $limit]), 'queued', $key, $rt, $cmd, substr($by, 0, 64), $now, $proposalId, $version, $planHash]);
        $st = $this->pdo->prepare('SELECT * FROM enrichment_runs WHERE id = ?');
        $st->execute([$id]);
        return $this->view((array) $st->fetch()) + ['reused' => false];
    }

    /** Scope strikt prüfen (nur bekannte Schlüssel, feste Muster). @param array<string,mixed> $scope @return array<string,string> */
    public static function cleanScope(array $scope): array
    {
        $clean = [];
        foreach ($scope as $k => $v) {
            if (!isset(self::SCOPE[$k]) || !is_string($v) || preg_match(self::SCOPE[$k], $v) !== 1) {
                throw new \InvalidArgumentException('Scope ungültig: ' . (string) $k);
            }
            $clean[$k] = $v;
        }
        ksort($clean);
        return $clean;
    }

    /** Was der Server sicher weiß: Zahl gespeicherter Ergebnisse und wie viele ihren Auswertungsstand kennen (NULL = unbekannt, nie „aktuell“ geraten). @return array<string,mixed> */
    public function serverView(string $catalog): array
    {
        $st = $this->pdo->prepare('SELECT e.rule_id, COUNT(*) AS n, SUM(e.evaluated_config_hash IS NOT NULL) AS known FROM catalog_enrichment_results e JOIN catalogs c ON c.id = e.catalog_id WHERE c.catalog_key = ? GROUP BY e.rule_id ORDER BY e.rule_id');
        $st->execute([$catalog]);
        $rules = [];
        foreach ($st->fetchAll() as $r) {
            $rules[(string) $r['rule_id']] = ['results' => (int) $r['n'], 'evaluationKnown' => (int) $r['known'], 'evaluationUnknown' => (int) $r['n'] - (int) $r['known']];
        }
        return ['rules' => $rules];
    }

    /** @return array<string,mixed> */
    public function status(string $runId): array
    {
        $this->expire();
        $st = $this->pdo->prepare('SELECT * FROM enrichment_runs WHERE id = ?');
        $st->execute([$runId]);
        $r = $st->fetch();
        if ($r === false) {
            throw new \InvalidArgumentException('Lauf unbekannt.');
        }
        return $this->view($r);
    }

    /** @return list<array<string,mixed>> */
    public function recent(string $catalog, int $limit = 10): array
    {
        $this->expire();
        $st = $this->pdo->prepare('SELECT * FROM enrichment_runs WHERE catalog_key = ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(50, $limit)));
        $st->execute([$catalog]);
        return array_map(fn(array $r): array => $this->view($r), $st->fetchAll());
    }

    /** @return array<string,mixed> */
    public function cancel(string $runId, string $by): array
    {
        $r = $this->status($runId);
        if ($r['state'] !== 'queued') {
            return $r + ['cancelled' => false];
        }
        $this->pdo->prepare("UPDATE enrichment_runs SET state = 'cancelled', finished_at = ? WHERE id = ? AND state = 'queued'")->execute([($this->now)()->format('Y-m-d H:i:s'), $runId]);
        return $this->status($runId) + ['cancelled' => true, 'note' => 'Ein bereits gestarteter, begrenzter Durchgang am Agent endet von selbst; seine Meldung wird verworfen.'];
    }

    /**
     * Meldung des Agents (Zähler, keine Inhalte). Nur auf dem zugewiesenen Lauf und nur solange er offen ist. @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function agentReport(int $conn, array $in): array
    {
        $id = (string) ($in['runId'] ?? '');
        $st = $this->pdo->prepare('SELECT * FROM enrichment_runs WHERE id = ? AND connection_id = ?');
        $st->execute([$id, $conn]);
        $r = $st->fetch();
        if ($r === false || (string) $r['catalog_key'] !== (string) ($in['catalog'] ?? '')) {
            return ['accepted' => false, 'reason' => 'run_not_found'];
        }
        if ($r['state'] !== 'queued') {
            return ['accepted' => false, 'reason' => 'run_' . $r['state']];
        }
        $state = ($in['state'] ?? '') === 'completed' ? 'completed' : 'failed';
        $raw = is_array($in['counters'] ?? null) ? $in['counters'] : [];
        $c = [];
        foreach (self::COUNTERS as $k) {
            if (isset($raw[$k]) && is_int($raw[$k]) && $raw[$k] >= 0) {
                $c[$k] = min($raw[$k], 2000000000);
            }
        }
        foreach (['byReason', 'byRule'] as $m) {
            foreach (array_slice(is_array($raw[$m] ?? null) ? $raw[$m] : [], 0, 40, true) as $k => $v) {
                if (is_string($k) && preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $k) === 1 && is_int($v) && $v >= 0) {
                    $c[$m][$k] = $v;
                }
            }
        }
        if (is_string($raw['code'] ?? null) && preg_match('/^[a-z0-9_]{1,40}$/', $raw['code']) === 1) {
            $c['code'] = $raw['code'];
        }
        if (is_string($raw['aborted'] ?? null) && preg_match('/^[A-Za-z0-9_]{1,40}$/', $raw['aborted']) === 1) {
            $c['aborted'] = $raw['aborted'];
        }
        $c['dryRun'] = ($raw['dryRun'] ?? false) === true;
        $this->pdo->prepare("UPDATE enrichment_runs SET state = ?, counters = ?, finished_at = ? WHERE id = ? AND state = 'queued'")->execute([$state, (string) json_encode($c), ($this->now)()->format('Y-m-d H:i:s'), $id]);
        if ($state === 'completed' && !$c['dryRun']) { // Scope-Abgleich nach einem echten Lauf: nicht mehr zulässige Dokumente werden markiert, nie gelöscht
            try {
                (new EnrichmentPlanner($this->pdo, $this->now))->reconcileScope((string) $r['catalog_key']);
            } catch (\Throwable) {
                // Markierung ist ergänzend; der gemeldete Lauf bleibt gültig und der nächste Plan zeigt den Stand
            }
        }
        return ['accepted' => true];
    }

    private function expire(): void
    {
        // Agent hat den Befehl abgelehnt (älterer Agent ohne enrichment.run, ungültige Parameter): ehrlich als fehlgeschlagen ausweisen statt 24 h zu warten
        $rej = $this->pdo->query("SELECT r.id, c.result_code FROM enrichment_runs r JOIN connect_commands c ON c.id = r.command_id WHERE r.state = 'queued' AND c.result_code IN ('unsupported','invalid')");
        foreach ($rej ? $rej->fetchAll() : [] as $x) {
            $this->pdo->prepare("UPDATE enrichment_runs SET state = 'failed', counters = ?, finished_at = ? WHERE id = ? AND state = 'queued'")->execute([(string) json_encode(['code' => 'command_' . $x['result_code'], 'dryRun' => false]), ($this->now)()->format('Y-m-d H:i:s'), $x['id']]);
        }
        $t = ($this->now)()->modify('-' . self::EXPIRE_SECONDS . ' seconds')->format('Y-m-d H:i:s');
        $this->pdo->prepare("UPDATE enrichment_runs SET state = 'expired', finished_at = ? WHERE state = 'queued' AND created_at < ?")->execute([($this->now)()->format('Y-m-d H:i:s'), $t]);
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private function view(array $r): array
    {
        return ['runId' => $r['id'], 'catalog' => $r['catalog_key'], 'mode' => $r['mode'], 'state' => $r['state'], 'scope' => json_decode((string) $r['scope'], true) ?: new \stdClass(), 'budget' => json_decode((string) $r['budget'], true),
            'counters' => $r['counters'] !== null ? json_decode((string) $r['counters'], true) : null, 'createdAt' => $r['created_at'], 'finishedAt' => $r['finished_at'],
            'binding' => ['proposalId' => $r['proposal_id'] ?? null, 'catalogVersion' => $r['catalog_version'] ?? null, 'planHash' => $r['plan_hash'] ?? null]];
    }

    private static function ulid(): string
    {
        $c = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $s = '';
        for ($i = 0; $i < 26; $i++) {
            $s .= $c[random_int(0, 31)];
        }
        return $s;
    }
}
