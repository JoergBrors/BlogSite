<?php
declare(strict_types=1);

namespace BlogSite\Connect;

/**
 * Zentrale Bewertung einer Runtime (ADR-CONNECT-021). Bewertet nur, was bereits gemeldet oder gespeichert ist (Reuse von AgentPush::overview());
 * es werden keine Daten doppelt gehalten. Dieselbe Bewertung nutzen MCP-Diagnose, Engineering-Dispatch, Cockpit und Catalog-Ausführung.
 * Unbekanntes bleibt `unknown` und gilt nie als bereit (ADR-AI-004).
 */
final class RuntimeAssessment
{
    public const PROTOCOL = 2;
    public const STALE_SECONDS = 180;      // wie AgentPush::health()
    public const OFFLINE_SECONDS = 3600;   // darüber gilt die Runtime als offline statt nur veraltet
    public const SKEW_WARN = 120;
    public const SKEW_BLOCK = 600;

    public const DIMENSIONS = ['connectivity', 'health', 'readiness', 'compatibility', 'capabilities', 'authorization', 'assignment', 'capacity'];

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly \Closure $now)
    {
    }

    /**
     * @param array<string,mixed> $rt Zeile aus AgentPush::overview() @param string $need Zweck (Capabilities::REQUIRES) oder ''.
     * @return array<string,mixed>
     */
    public function assess(array $rt, string $need = 'engineering'): array
    {
        $codes = [];
        $dim = array_fill_keys(self::DIMENSIONS, 'ready');
        $rec = [];
        $health = (string) ($rt['health'] ?? 'unsynced');
        $age = null;
        if (!empty($rt['reported_at'])) {
            $age = max(0, ($this->now)()->getTimestamp() - (new \DateTimeImmutable((string) $rt['reported_at'], new \DateTimeZone('UTC')))->getTimestamp());
        }
        // Verbindung / Erreichbarkeit
        if (($rt['status'] ?? '') === 'disabled') {
            $dim['authorization'] = 'unavailable';
            $dim['connectivity'] = 'unavailable';
            $codes[] = 'PERMISSION_DENIED';
            $rec[] = 'Verbindung ist gesperrt oder widerrufen: unter Administration → Verbindungen prüfen und ggf. neu koppeln.';
        } elseif (($rt['status'] ?? '') === 'pending') {
            $dim['authorization'] = 'unavailable';
            $dim['connectivity'] = 'unavailable';
            $codes[] = 'NOT_ASSIGNED';
            $rec[] = 'Kopplung noch nicht bestätigt: Verbindung im Cockpit bestätigen.';
        }
        if ($health === 'unsynced') {
            $dim['connectivity'] = 'unavailable';
            $codes[] = 'UNSYNCED';
            $rec[] = 'Der Agent hat noch nie synchronisiert: Agent starten und Verbindung prüfen.';
        } elseif ($health === 'offline') {
            $dim['connectivity'] = 'unavailable';
            $codes[] = ($age !== null && $age > self::OFFLINE_SECONDS) ? 'RUNTIME_OFFLINE' : 'HEARTBEAT_STALE';
            $rec[] = 'Letzter Heartbeat ' . ($age === null ? 'unbekannt' : 'vor ' . self::human($age)) . ': Agent auf dem Betreiber-Host starten, Netzwerk und Uhrzeit prüfen.';
        } elseif ($health === 'paused') {
            $dim['readiness'] = 'unavailable';
            $codes[] = 'PAUSED';
            $rec[] = 'Die Runtime ist pausiert: im Cockpit fortsetzen.';
        } elseif ($health === 'cert_expired') {
            $dim['authorization'] = 'unavailable';
            $codes[] = 'CERT_EXPIRED';
            $rec[] = 'Zertifikat der Verbindung abgelaufen: Zertifikat erneuern.';
        } elseif ($health === 'error') {
            $dim['health'] = 'unavailable';
            $state = (string) ($rt['scheduler_state'] ?? '');
            if ($state === 'grant_expired') {
                $dim['authorization'] = 'unavailable';
                $codes[] = 'PERMISSION_DENIED';
                $rec[] = 'Ausführungsfreigabe abgelaufen: Agent muss erfolgreich synchronisieren (Netzwerk, Uhrzeit).';
            } elseif ($state === 'outbox_full') {
                $dim['capacity'] = 'unavailable';
                $codes[] = 'QUEUE_FULL';
                $rec[] = 'Ausgangswarteschlange voll: Verbindung zum Server prüfen, Übertragungen abwarten.';
            } elseif ($state !== 'running') {
                $codes[] = 'SCHEDULER_STOPPED';
                $rec[] = 'Der Scheduler läuft nicht (Zustand ' . ($state === '' ? 'unbekannt' : $state) . '): Agent neu starten.';
            }
            if ((int) ($rt['outbox_failed'] ?? 0) > 0) {
                $dim['capacity'] = 'degraded';
                $codes[] = 'OUTBOX_FAILED';
                $rec[] = (int) $rt['outbox_failed'] . ' fehlgeschlagene Übertragung(en): im Cockpit „Fehlgeschlagene zurücksetzen“ bzw. Ursache beheben.';
            }
        }
        // Zeit
        $skew = isset($rt['clock_skew_s']) ? (int) $rt['clock_skew_s'] : null;
        if ($skew !== null && abs($skew) >= self::SKEW_WARN) {
            $dim['health'] = abs($skew) >= self::SKEW_BLOCK ? 'unavailable' : ($dim['health'] === 'ready' ? 'degraded' : $dim['health']);
            $codes[] = 'CLOCK_SKEW';
            $rec[] = 'Uhrzeit des Agents weicht um ' . abs($skew) . ' s vom Server ab: Zeitsynchronisation am Betreiber-Host prüfen.';
        }
        // Protokoll und Version
        $proto = isset($rt['protocol_version']) ? (int) $rt['protocol_version'] : null;
        if ($proto !== null && $proto > self::PROTOCOL) {
            $dim['compatibility'] = 'unavailable';
            $codes[] = 'PROTOCOL_INCOMPATIBLE';
            $rec[] = 'Der Agent spricht ein neueres Protokoll (' . $proto . '): Server aktualisieren.';
        }
        // Fähigkeiten: Meldung des Agents, sonst abgeleitet nach Version (nur Engineering)
        $reported = Capabilities::normalize(($rt['runtime_caps'] ?? '') !== '' ? $rt['runtime_caps'] : ($rt['commands_supported'] ?? ''));
        $have = Capabilities::expand($reported);
        $missing = [];
        $derived = false;
        $required = Capabilities::REQUIRES[$need] ?? [];
        if ($required !== []) {
            if ($reported === []) {
                $derived = true;
                $codes[] = 'CAPABILITY_UNKNOWN';
                $ok = $need === 'engineering' && version_compare((string) ($rt['agent_version'] ?? '0'), Capabilities::MIN_ENGINEERING_AGENT, '>=');
                if ($ok) {
                    $dim['capabilities'] = 'unknown';
                    $rec[] = 'Der Agent meldet keine Fähigkeiten; nach Version gilt ' . $need . ' als wahrscheinlich unterstützt. Agent aus dem aktuellen Stand neu starten, damit er sie meldet.';
                } else {
                    $dim['capabilities'] = 'unavailable';
                    $dim['compatibility'] = $dim['compatibility'] === 'ready' ? 'unavailable' : $dim['compatibility'];
                    $codes[] = 'VERSION_INCOMPATIBLE';
                    $missing = $required;
                    $rec[] = 'Agent ohne Fähigkeitsmeldung und Version ' . ($rt['agent_version'] ?? '?') . ': auf ein Release mit ' . implode(', ', $required) . ' aktualisieren (frühestens ' . Capabilities::MIN_ENGINEERING_AGENT . ').';
                }
            } else {
                $missing = array_values(array_diff($required, $have));
                if ($missing !== []) {
                    $dim['capabilities'] = 'unavailable';
                    $codes[] = 'MISSING_CAPABILITY';
                    $rec[] = 'Fehlende Fähigkeit: ' . implode(', ', $missing) . '. Agent aus dem aktuellen Stand neu starten bzw. auf ein passendes Release aktualisieren.';
                }
            }
        }
        // Konfigurationsstand
        if (isset($rt['config_outdated']) && $rt['config_outdated'] === true) {
            $codes[] = 'CONFIG_OUTDATED';
            $dim['readiness'] = $dim['readiness'] === 'ready' ? 'degraded' : $dim['readiness'];
            $rec[] = 'Konfiguration noch nicht synchron: nächsten Sync abwarten.';
        }
        // Komponenten aus V2-Health
        $comp = self::components($rt);
        foreach ($comp as $c => $s) {
            if ($s === 'unavailable' && in_array($c, ['storage', 'scheduler'], true)) {
                $dim['health'] = 'unavailable';
                $codes[] = $c === 'storage' ? 'STORAGE_UNAVAILABLE' : 'SCHEDULER_STOPPED';
                $rec[] = 'Komponente ' . $c . ' beim Agent nicht verfügbar: Diagnose im lokalen Agent-Cockpit ansehen.';
            }
            if ($s === 'unavailable' && $c === 'provider') {
                $dim['health'] = $dim['health'] === 'ready' ? 'degraded' : $dim['health'];
                $codes[] = 'PROVIDER_UNAVAILABLE';
                $rec[] = 'KI-Provider zuletzt nicht erreichbar (letzter bekannter Zustand): Schlüssel und Provider prüfen.';
            }
        }
        // Bereitschaft = keine Dimension unavailable; unknown zählt nur bei Fähigkeit als bereit (abgeleitet), sonst nicht
        $blocked = array_keys(array_filter($dim, static fn($s) => $s === 'unavailable'));
        $dim['readiness'] = $dim['readiness'] === 'ready' && $blocked !== [] ? 'unavailable' : $dim['readiness'];
        $reachable = $dim['connectivity'] === 'ready' && in_array($health, ['online', 'error', 'paused'], true);
        $eligible = $dim['compatibility'] !== 'unavailable' && $dim['capabilities'] !== 'unavailable';
        $ready = $blocked === [] && $dim['readiness'] !== 'unavailable';
        $codes = array_values(array_unique($codes));
        if ($ready && $codes === []) {
            $codes = ['READY'];
        }
        return [
            'connectionId' => (int) ($rt['id'] ?? 0), 'name' => (string) ($rt['name'] ?? ''), 'dimensions' => $dim,
            'reachable' => $reachable, 'compatible' => $dim['compatibility'] !== 'unavailable', 'eligible' => $eligible, 'ready' => $ready,
            'reasonCodes' => $codes, 'missingCapabilities' => $missing, 'capabilitiesDerived' => $derived,
            'capabilities' => $reported, 'components' => $comp, 'heartbeatAgeSeconds' => $age, 'clockSkewSeconds' => $skew,
            'agentVersion' => $rt['agent_version'] ?? null, 'protocolVersion' => $proto,
            'recommendation' => implode(' ', $rec),
        ];
    }

    /** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    public function assessAll(array $rows, string $need = 'engineering'): array
    {
        return array_map(fn($r) => $this->assess($r, $need), $rows);
    }

    /** Beste Runtime für den Zweck: bereit vor eingeschränkt, neuester Heartbeat zuerst. @param list<array<string,mixed>> $rows */
    public function pick(array $rows, string $need = 'engineering'): ?array
    {
        $ok = array_values(array_filter($this->assessAll($rows, $need), static fn($a) => $a['ready']));
        usort($ok, static fn($a, $b) => ($a['heartbeatAgeSeconds'] ?? PHP_INT_MAX) <=> ($b['heartbeatAgeSeconds'] ?? PHP_INT_MAX));
        return $ok[0] ?? null;
    }

    /** Zähler und Gesamturteil für die Diagnose. @param list<array<string,mixed>> $assessed @return array<string,int> */
    public static function counts(array $assessed): array
    {
        return [
            'coupled' => count($assessed),
            'reachable' => count(array_filter($assessed, static fn($a) => $a['reachable'])),
            'compatible' => count(array_filter($assessed, static fn($a) => $a['compatible'])),
            'eligible' => count(array_filter($assessed, static fn($a) => $a['eligible'])),
            'ready' => count(array_filter($assessed, static fn($a) => $a['ready'])),
        ];
    }

    /** Komponentenzustände aus dem gespeicherten V2-Health-Block (nur bekannte Schlüssel und Werte). @param array<string,mixed> $rt @return array<string,string> */
    public static function components(array $rt): array
    {
        $j = $rt['health_json'] ?? null;
        $d = is_string($j) && $j !== '' ? json_decode($j, true) : null;
        $out = [];
        if (is_array($d['components'] ?? null)) {
            foreach ($d['components'] as $k => $v) {
                if (is_string($k) && preg_match('/^[a-z_]{2,30}$/', $k) === 1 && is_string($v) && in_array($v, ['ready', 'degraded', 'unavailable', 'unknown', 'not_applicable'], true)) {
                    $out[$k] = $v;
                }
            }
        }
        return $out;
    }

    private static function human(int $s): string
    {
        return $s < 120 ? $s . ' s' : ($s < 7200 ? intdiv($s, 60) . ' min' : intdiv($s, 3600) . ' h');
    }
}
