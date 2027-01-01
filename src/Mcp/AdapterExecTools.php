<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

use BlogSite\Connect\AgentPush;
use BlogSite\Connect\RuntimeAssessment;

/**
 * Ausführende Adapter-Werkzeuge (ADR-PLATFORM-013, Scope adapter:test, nur persönliche Tokens von Administratoren, nie Public MCP/OAuth).
 * STRATO führt nichts aus: der Server legt nur den Befehl adapter.test für eine geeignete Runtime an; der Agent führt deklarative Fixture-Suites
 * lokal aus (kein Netz, keine Provider, keine KI) und quittiert kompakt. Live-Tests gibt es hier nicht; nie ein PASS ohne Ausführung.
 */
final class AdapterExecTools
{
    public const TOOLS = ['adapter_test', 'adapter_test_suite', 'adapter_test_status', 'adapter_test_report', 'adapter_compare', 'adapter_regression_list'];
    private const MAX_OPEN = 5;

    /** @param \Closure():\DateTimeImmutable $now @param \Closure(string,string,?string,?string,?string):void $audit */
    public function __construct(private readonly \PDO $pdo, private readonly \Closure $now, private readonly \Closure $audit)
    {
    }

    /** @param array<string,mixed> $a @param array<string,mixed> $auth @return array<string,mixed> */
    public function run(string $tool, array $a, array $auth): array
    {
        if (($auth['kind'] ?? '') !== 'personal') {
            throw new \InvalidArgumentException('not_authorized: Adapter-Tests gehen nur mit einem persönlichen Token eines Administrators (Scope adapter:test).');
        }
        $oid = (string) $auth['oid'];
        return match ($tool) {
            'adapter_test' => $this->enqueue($oid, ['adapter' => (string) ($a['adapterId'] ?? '')], $a, $tool),
            'adapter_test_suite' => $this->enqueue($oid, ['suite' => (string) ($a['suite'] ?? '')], $a, $tool),
            'adapter_test_status' => $this->read((string) ($a['executionId'] ?? ''), $oid, false),
            'adapter_test_report' => $this->read((string) ($a['executionId'] ?? ''), $oid, true),
            'adapter_compare' => $this->compare((string) ($a['fromExecutionId'] ?? ''), (string) ($a['toExecutionId'] ?? ''), $oid),
            'adapter_regression_list' => $this->regressions($oid, (int) ($a['limit'] ?? 20), (string) ($a['suite'] ?? '')),
            default => throw new \InvalidArgumentException('Werkzeug unbekannt.'),
        };
    }

    /** @param array<string,string> $params @param array<string,mixed> $a @return array<string,mixed> */
    private function enqueue(string $oid, array $params, array $a, string $tool): array
    {
        $k = array_key_first($params);
        if (preg_match($k === 'adapter' ? '/^[a-z0-9][a-z0-9._-]{1,64}$/' : '/^[a-z0-9][a-z0-9.-]{2,60}$/', $params[$k]) !== 1) {
            throw new \InvalidArgumentException(($k === 'adapter' ? 'adapterId' : 'suite') . ' ungültig.');
        }
        $open = $this->pdo->prepare("SELECT COUNT(*) FROM connect_commands WHERE kind = 'adapter.test' AND created_by = ? AND status IN ('pending','delivered')");
        $open->execute([$oid]);
        if ((int) $open->fetchColumn() >= self::MAX_OPEN) {
            throw new \InvalidArgumentException('rate_limited: Zu viele offene Adapter-Tests; erst Ergebnisse abwarten (adapter_test_status).');
        }
        $rt = $this->runtime(isset($a['runtime']) ? (int) $a['runtime'] : null);
        $id = (new AgentPush($this->pdo, $this->now))->enqueueCommand($rt, null, 'adapter.test', $oid, $params);
        ($this->audit)('adapter.' . $tool, 'success', 'mcp:' . substr($oid, 0, 30), $tool, null);
        return ['executionId' => $id, 'state' => 'queued', 'runtime' => $rt, 'mode' => 'fixture', 'note' => 'Am Agent angefordert (lokal, ohne Netz, ohne Provider, ohne KI; Live-Tests sind ausgeschlossen). Ergebnis mit adapter_test_status bzw. adapter_test_report.'];
    }

    private function runtime(?int $want): int
    {
        $rows = array_values(array_filter((new AgentPush($this->pdo, $this->now))->overview(), static fn($r) => ($r['status'] ?? '') === 'active'));
        $ra = new RuntimeAssessment($this->now);
        if ($want !== null) {
            foreach ($ra->assessAll($rows, 'adapter') as $x) {
                if ((int) $x['connectionId'] === $want) {
                    if (!$x['ready']) {
                        throw new \InvalidArgumentException('no_runtime: Runtime ' . $want . ' ist nicht bereit (' . implode(',', $x['reasonCodes']) . ').');
                    }
                    return $want;
                }
            }
            throw new \InvalidArgumentException('no_runtime: Runtime nicht gefunden.');
        }
        $best = $ra->pick($rows, 'adapter');
        if ($best === null) {
            $all = $ra->assessAll($rows, 'adapter');
            $why = implode('; ', array_map(static fn($x) => $x['name'] . ': ' . implode(',', $x['reasonCodes']), array_slice($all, 0, 5)));
            throw new \InvalidArgumentException('no_runtime: Keine Runtime mit Befehl adapter.test bereit' . ($why !== '' ? ' (' . $why . ')' : '') . '. Agent auf den aktuellen Stand bringen.');
        }
        return (int) $best['connectionId'];
    }

    /** Quittung eines eigenen, abgeschlossenen Tests oder null. @return array<string,mixed>|null */
    private function receipt(string $id, string $oid): ?array
    {
        $r = $this->read($id, $oid, true);
        return $r['state'] === 'done' && isset($r['report']) ? $r : null;
    }

    /** Vergleich zweier eigener Ausführungen derselben Suite: neue Fehler, behobene Fehler, Zählerdifferenz. Ohne Quittung kein Vergleich. @return array<string,mixed> */
    private function compare(string $from, string $to, string $oid): array
    {
        $a = $this->receipt($from, $oid);
        $b = $this->receipt($to, $oid);
        if ($a === null || $b === null) {
            return ['comparable' => false, 'reason' => 'Mindestens eine Ausführung ist noch nicht abgeschlossen oder ohne Quittung (adapter_test_status).'];
        }
        $fa = (array) $a['report']['failed'];
        $fb = (array) $b['report']['failed'];
        $same = ($a['report']['suites'] ?? null) === ($b['report']['suites'] ?? null);
        return ['comparable' => $same, 'sameSuites' => $same, 'sameSuiteVersion' => ($a['report']['suiteVersion'] ?? null) === ($b['report']['suiteVersion'] ?? null), 'from' => ['executionId' => $from, 'overall' => $a['overall'], 'counts' => $a['report']['counts'], 'runtime' => $a['report']['runtime']], 'to' => ['executionId' => $to, 'overall' => $b['overall'], 'counts' => $b['report']['counts'], 'runtime' => $b['report']['runtime']],
            'newFailures' => array_values(array_diff($fb, $fa)), 'fixed' => array_values(array_diff($fa, $fb)), 'regression' => array_diff($fb, $fa) !== [] || ($a['overall'] === 'PASS' && $b['overall'] !== 'PASS')];
    }

    /** Eigene letzte Ausführungen (neueste zuerst) mit Gesamtergebnis und neuen Fehlern gegenüber dem vorherigen Lauf derselben Suite. @return array<string,mixed> */
    private function regressions(string $oid, int $limit, string $suite): array
    {
        $limit = max(1, min(50, $limit ?: 20));
        $st = $this->pdo->prepare("SELECT id, status, result_code, result_data, params, created_at FROM connect_commands WHERE kind = 'adapter.test' AND created_by = ? ORDER BY created_at DESC, id DESC LIMIT 100");
        $st->execute([$oid]);
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $d = $r['status'] === 'acknowledged' && $r['result_code'] === 'ok' && $r['result_data'] ? json_decode((string) $r['result_data'], true) : null;
            $rows[] = ['executionId' => $r['id'], 'requestedAt' => $r['created_at'], 'state' => $r['status'] === 'acknowledged' ? 'done' : (string) $r['status'], 'suites' => is_array($d) ? ($d['s'] ?? null) : null, 'overall' => is_array($d) ? (string) ($d['o'] ?? 'UNKNOWN') : ($r['status'] === 'acknowledged' ? 'FAIL' : 'UNKNOWN'), 'failed' => is_array($d) ? (array) ($d['f'] ?? []) : []];
        }
        $out = [];
        foreach ($rows as $i => $r) {
            $prev = null;
            for ($j = $i + 1; $j < count($rows); $j++) {
                if ($rows[$j]['suites'] !== null && $rows[$j]['suites'] === $r['suites'] && $rows[$j]['state'] === 'done') {
                    $prev = $rows[$j];
                    break;
                }
            }
            $r['newFailuresVsPrevious'] = $prev === null || $r['suites'] === null ? null : array_values(array_diff($r['failed'], $prev['failed']));
            if ($suite === '' || $r['suites'] === $suite) {
                $out[] = $r;
            }
        }
        return ['executions' => array_slice($out, 0, $limit), 'note' => 'Nur eigene Ausführungen; Fixture-Läufe. Ein Lauf ohne Quittung ist UNKNOWN, nie PASS.'];
    }

    /** @return array<string,mixed> */
    private function read(string $id, string $oid, bool $full): array
    {
        if (preg_match('/^[0-9a-f]{26}$/', $id) !== 1) {
            throw new \InvalidArgumentException('executionId ungültig.');
        }
        $st = $this->pdo->prepare("SELECT status, result_code, result_data, params, created_at, acked_at FROM connect_commands WHERE id = ? AND kind = 'adapter.test' AND created_by = ?"); // nur eigene Aufträge
        $st->execute([$id, $oid]);
        $r = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$r) {
            throw new \InvalidArgumentException('Adapter-Test nicht gefunden.');
        }
        $done = $r['status'] === 'acknowledged';
        $d = $done && $r['result_data'] ? json_decode((string) $r['result_data'], true) : null;
        $ok = $done && $r['result_code'] === 'ok' && is_array($d);
        $out = ['executionId' => $id, 'state' => $done ? 'done' : (string) $r['status'], 'code' => $r['result_code'], 'requestedAt' => $r['created_at'], 'finishedAt' => $r['acked_at'], 'mode' => 'fixture',
            'overall' => $ok ? (string) ($d['o'] ?? 'UNKNOWN') : ($done ? 'FAIL' : 'UNKNOWN')]; // ohne Ergebnis nie PASS (ADR-AI-004)
        if ($done && !$ok) {
            $out['note'] = 'Der Agent hat den Test abgelehnt oder konnte ihn nicht ausführen (' . (string) $r['result_code'] . ').';
        }
        if ($full && $ok) {
            $out['report'] = ['agentExecutionId' => $d['x'] ?? null, 'suites' => $d['s'] ?? null, 'suiteVersion' => $d['sv'] ?? null, 'counts' => $d['c'] ?? null, 'durationMs' => $d['ms'] ?? null,
                'runtime' => ['agentVersion' => $d['v'] ?? null, 'build' => $d['b'] ?? null], 'failed' => $d['f'] ?? [], 'notRun' => $d['k'] ?? [],
                'note' => 'Kompakte Quittung; der vollständige Bericht liegt am Agent (adapter-reports/). Nur PASS zählt als bestanden; SKIPPED/NOT_APPLICABLE sind kein PASS.'];
        }
        return $out;
    }
}
