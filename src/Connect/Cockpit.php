<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use PDO;

/**
 * Betriebsübersicht der Agentenplattform (ADR-UX-002): ausschließlich gemeldete bzw. gespeicherte Daten. Was nicht vorliegt, ist `null`
 * (wird als „nicht verfügbar“ angezeigt) und nie eine erfundene Null.
 */
final class Cockpit
{
    public const PERIODS = ['1h' => 3600, '24h' => 86400, '7d' => 7 * 86400, '30d' => 30 * 86400];

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(int $offset = 0): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->modify(($offset >= 0 ? '+' : '') . $offset . ' seconds')->format('Y-m-d H:i:s');
    }

    /** @return array<string,mixed> */
    public function data(string $period = '24h'): array
    {
        $secs = self::PERIODS[$period] ?? self::PERIODS['24h'];
        $since = $this->ts(-$secs);
        $cfg = new ConfigService($this->pdo, $this->now);
        $push = new AgentPush($this->pdo, $this->now);
        $rts = $push->overview();
        $desired = [];
        foreach ($cfg->runtimes() as $r) {
            $desired[(int) $r['id']] = $r;
        }
        $assign = $this->pdo->query("SELECT connection_id, COUNT(*) AS n FROM workload_assignments WHERE state IN ('active','handover') GROUP BY connection_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $runtimes = [];
        $counts = ['total' => 0, 'online' => 0, 'offline' => 0, 'deviation' => 0, 'cert_soon' => 0, 'cert_expired' => 0, 'transfers_pending' => 0, 'transfers_failed' => 0];
        $attention = [];
        $soon = $this->ts(30 * 86400);
        $ra = new RuntimeAssessment($this->now);
        foreach ($rts as $r) {
            $id = (int) $r['id'];
            $d = $desired[$id] ?? null;
            $health = (string) $r['health'];
            $counts['total']++;
            $health === 'online' ? $counts['online']++ : $counts['offline']++;
            $dev = $d !== null && $d['desired_version'] !== null && (int) $d['applied_version'] !== (int) $d['desired_version'];
            $dev ? $counts['deviation']++ : null;
            $certExp = $r['cert_not_after'] !== null && (string) $r['cert_not_after'] <= $this->ts();
            $certSoon = !$certExp && $r['cert_not_after'] !== null && (string) $r['cert_not_after'] <= $soon;
            $certExp ? $counts['cert_expired']++ : null;
            $certSoon ? $counts['cert_soon']++ : null;
            $counts['transfers_pending'] += (int) ($r['outbox_pending'] ?? 0);
            $counts['transfers_failed'] += (int) ($r['outbox_failed'] ?? 0);
            $as = $ra->assess($r, 'engineering'); // eine Bewertung für Cockpit, MCP-Diagnose und Dispatch (ADR-CONNECT-021)
            $runtimes[] = ['assessment' => $as, 'id' => $id, 'name' => $r['name'], 'type' => $r['type'], 'health' => $health, 'version' => $r['agent_version'], 'reported_at' => $r['reported_at'], 'workloads' => (int) ($assign[$id] ?? 0),
                'desired' => $d['desired_version'] ?? null, 'applied' => $d['applied_version'] ?? null, 'config_state' => $d['config_state'] ?? null, 'cert_not_after' => $r['cert_not_after'], 'running' => array_sum(array_map(static fn($a) => (int) ($a['running_count'] ?? 0), $r['agents']))];
            if (in_array($health, ['offline', 'unsynced'], true)) {
                $attention[] = ['level' => 'bad', 'text' => 'Runtime „' . $r['name'] . '“ ist ' . ($health === 'offline' ? 'nicht erreichbar' : 'noch nicht synchronisiert') . '.', 'link' => '/admin/verbindungen/' . $id];
            }
            if ($certExp || $certSoon) {
                $attention[] = ['level' => $certExp ? 'bad' : 'warn', 'text' => 'Zertifikat von „' . $r['name'] . '“ ' . ($certExp ? 'ist abgelaufen' : 'läuft in weniger als 30 Tagen ab') . '.', 'link' => '/admin/verbindungen/' . $id];
            }
            if ($dev && ($d['config_state'] ?? '') === 'pending_approval') {
                $attention[] = ['level' => 'warn', 'text' => 'Runtime „' . $r['name'] . '“ wartet auf lokale Freigabe einer Konfiguration.', 'link' => '/admin/verbindungen/' . $id];
            }
        }
        // Komponenten
        $wl = ['total' => 0, 'active' => 0, 'paused' => 0, 'setup' => 0, 'unassigned' => 0];
        foreach ($cfg->listWorkloads() as $w) {
            $wl['total']++;
            $def = json_decode((string) ($w['definition'] ?? ''), true) ?: [];
            if (!(int) $w['enabled']) {
                $wl['paused']++;
                continue;
            }
            if (Hints::health($def) !== []) {
                $wl['setup']++;
                $attention[] = ['level' => 'warn', 'text' => 'Komponente „' . $w['name'] . '“: ' . Hints::label(Hints::health($def)[0]) . '.', 'link' => '/admin/komponenten/' . $w['workload_key'] . '#konfiguration'];
                continue;
            }
            $w['active_conn'] ? $wl['active']++ : $wl['unassigned']++;
        }
        // Jobs im Zeitraum
        $js = $this->pdo->prepare("SELECT state, COUNT(*) AS n FROM agent_jobs WHERE created_at >= ? GROUP BY state");
        $js->execute([$since]);
        $jobs = ['running' => 0, 'succeeded' => 0, 'failed' => 0, 'queued' => 0, 'other' => 0];
        foreach ($js->fetchAll(PDO::FETCH_KEY_PAIR) as $s => $n) {
            $k = in_array($s, ['leased', 'running', 'retry_wait'], true) ? 'running' : (isset($jobs[$s]) ? $s : 'other');
            $jobs[$k] += (int) $n;
        }
        $running = $this->pdo->query("SELECT COUNT(*) FROM agent_jobs WHERE state IN ('leased','running')")->fetchColumn();
        // Verlauf: höchstens 24 Balken
        $bucket = max(60, intdiv($secs, 24));
        $series = array_fill(0, 24, ['ok' => 0, 'bad' => 0]);
        $sr = $this->pdo->prepare("SELECT state, TIMESTAMPDIFF(SECOND, ?, created_at) AS off FROM agent_jobs WHERE created_at >= ? AND state IN ('succeeded','failed')");
        $sr->execute([$since, $since]);
        foreach ($sr->fetchAll() as $row) {
            $i = min(23, max(0, intdiv((int) $row['off'], $bucket)));
            $series[$i][$row['state'] === 'succeeded' ? 'ok' : 'bad']++;
        }
        // Kosten: gemessen (Summe bekannter Werte) und unbekannt (Läufe ohne Kostenangabe)
        $cost = fn(string $from) => $this->pdo->prepare("SELECT COALESCE(SUM(cost_cents), 0) AS cents, SUM(cost_cents IS NULL) AS unknown, COUNT(*) AS n FROM agent_jobs WHERE state = 'succeeded' AND created_at >= ?");
        $c1 = $cost('');
        $c1->execute([substr($this->ts(), 0, 10) . ' 00:00:00']);
        $c2 = $cost('');
        $c2->execute([substr($this->ts(), 0, 7) . '-01 00:00:00']);
        $today = $c1->fetch();
        $month = $c2->fetch();
        $review = (new \BlogSite\Agents\Monitor($this->pdo, $this->now, new \DateTimeZone('UTC')))->reviewSummary();
        $ackr = new CockpitAck($this->pdo, $this->now);
        $acks = $ackr->all();
        $review['open_raw'] = (int) $review['open'];
        $review['open'] = $ackr->effective('review_open', $review['open_raw'], $acks);
        if ($review['open'] > 0) {
            $attention[] = ['level' => $review['overdue'] ? 'warn' : 'info', 'text' => $review['open'] . ' Ergebnis(se) warten auf Prüfung.', 'link' => '/workspace/pruefungen'];
        }
        if ($counts['transfers_failed'] > 0) {
            $attention[] = ['level' => 'warn', 'text' => $counts['transfers_failed'] . ' Übertragung(en) fehlgeschlagen.', 'link' => '/admin/agenten'];
        }
        try { // MCP-Lifecycle (Tokens, Rollen, Clientfreigaben, Engineering-Runtime): nur Hinweise mit Handlungsempfehlung, ändert nie Rechte
            foreach ((new \BlogSite\Mcp\Diagnostics($this->pdo, $this->now, ''))->lifecycle() as $m) {
                $attention[] = $m;
            }
        } catch (\Throwable) {
            // Tabellen noch nicht migriert: kein Hinweis
        }
        usort($attention, static fn($a, $b) => ['bad' => 0, 'warn' => 1, 'info' => 2][$a['level']] <=> ['bad' => 0, 'warn' => 1, 'info' => 2][$b['level']]);
        return ['period' => isset(self::PERIODS[$period]) ? $period : '24h', 'generated_at' => $this->ts(), 'runtimes' => $runtimes, 'counts' => $counts, 'workloads' => $wl,
            'jobs' => $jobs + ['now_running' => (int) $running], 'series' => $series, 'review' => $review, 'attention' => $attention, 'acked' => $acks ? ['at' => max(array_column($acks, 'at')), 'hidden' => (int) ($review['open_raw'] - $review['open']) + $this->hiddenFailed($rts)] : null,
            'cost' => ['today_cents' => (int) $today['cents'], 'today_unknown' => (int) $today['unknown'], 'month_cents' => (int) $month['cents'], 'month_unknown' => (int) $month['unknown']]];
    }

    /** Zahl der durch „Zurücksetzen“ ausgeblendeten fehlgeschlagenen Übertragungen. @param list<array<string,mixed>> $rts */
    private function hiddenFailed(array $rts): int
    {
        return array_sum(array_map(static fn($r) => max(0, (int) ($r['outbox_failed_raw'] ?? 0) - (int) ($r['outbox_failed'] ?? 0)), $rts));
    }

    /**
     * Läufe und Kosten je Komponente im Zeitraum, optional gefiltert (nur gemeldete Daten).
     * @return array{rows:list<array<string,mixed>>,components:list<string>,providers:list<string>}
     */
    public function jobsBy(string $period, string $component = '', string $provider = ''): array
    {
        $since = $this->ts(-(self::PERIODS[$period] ?? self::PERIODS['24h']));
        $st = $this->pdo->prepare("SELECT a.local_key AS comp, COALESCE(s.provider, '') AS provider, COUNT(*) AS n, SUM(j.state = 'succeeded') AS ok, SUM(j.state = 'failed') AS bad
            FROM agent_jobs j JOIN agents a ON a.id = j.agent_id LEFT JOIN connect_agent_status s ON s.agent_id = a.id
            WHERE j.created_at >= ? AND a.local_key IS NOT NULL AND (? = '' OR a.local_key = ?) AND (? = '' OR s.provider = ?)
            GROUP BY a.local_key, s.provider ORDER BY n DESC LIMIT 50");
        $st->execute([$since, $component, $component, $provider, $provider]);
        $cfg = new ConfigService($this->pdo, $this->now);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            $rows[] = ['component' => (string) $r['comp'], 'provider' => (string) $r['provider'], 'runs' => (int) $r['n'], 'ok' => (int) $r['ok'], 'failed' => (int) $r['bad'], 'cost' => $cfg->costSummary((string) $r['comp'], (string) $r['provider'], $since)];
        }
        $comps = array_map('strval', $this->pdo->query('SELECT DISTINCT local_key FROM agents WHERE local_key IS NOT NULL ORDER BY local_key')->fetchAll(PDO::FETCH_COLUMN));
        $provs = array_map('strval', $this->pdo->query("SELECT DISTINCT provider FROM connect_agent_status WHERE provider IS NOT NULL AND provider <> '' ORDER BY provider")->fetchAll(PDO::FETCH_COLUMN));
        return ['rows' => $rows, 'components' => $comps, 'providers' => $provs];
    }
}
