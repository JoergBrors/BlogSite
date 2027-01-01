<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use PDO;

/**
 * Lesende Sicht auf die von den Runtimes gemeldeten Adapter (ADR-PLATFORM-013). STRATO führt nichts aus und ruft nichts ab: die Daten stammen aus der
 * Selbstauskunft des Agents (Sync). Nicht gemeldete Angaben sind „unknown“, nie „ready“; veraltete Meldungen sind als stale gekennzeichnet.
 */
final class AdapterCatalog
{
    public const STALE_SECONDS = 900;

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @return list<array<string,mixed>> */
    private function rows(?int $runtime = null): array
    {
        $rows = $this->pdo->query("SELECT c.id, c.name, c.status, rt.agent_version, rt.build, rt.protocol_version, rt.runtime_caps, rt.reported_at, rt.adapters_json, rt.adapters_at
            FROM connect_connections c LEFT JOIN connect_runtime rt ON rt.connection_id = c.id WHERE c.type != 'author_app' AND c.status IN ('active','pending','disabled') ORDER BY c.name")->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        $now = ($this->now)()->getTimestamp();
        foreach ($rows as $r) {
            if ($runtime !== null && (int) $r['id'] !== $runtime) {
                continue;
            }
            $snap = $r['adapters_json'] !== null ? json_decode((string) $r['adapters_json'], true) : null;
            $at = $r['adapters_at'] !== null ? (new \DateTimeImmutable((string) $r['adapters_at'], new \DateTimeZone('UTC')))->getTimestamp() : null;
            $age = $at !== null ? max(0, $now - $at) : null;
            $out[] = ['runtime' => (int) $r['id'], 'name' => (string) $r['name'], 'status' => (string) $r['status'], 'agentVersion' => $r['agent_version'], 'build' => $r['build'], 'protocol' => $r['protocol_version'] !== null ? (int) $r['protocol_version'] : null,
                'capabilities' => $r['runtime_caps'] !== null && $r['runtime_caps'] !== '' ? explode(',', (string) $r['runtime_caps']) : [], 'reportedAt' => $r['reported_at'], 'snapshot' => is_array($snap) ? $snap : null,
                'adaptersAgeSeconds' => $age, 'stale' => $age === null || $age > self::STALE_SECONDS];
        }
        return $out;
    }

    private static function freshness(array $r): array
    {
        return ['reported' => $r['snapshot'] !== null, 'ageSeconds' => $r['adaptersAgeSeconds'], 'stale' => $r['stale'], 'note' => $r['snapshot'] === null ? 'unknown: Diese Runtime hat keine Adapter gemeldet (ältere Agent-Version oder noch kein Sync).' : ($r['stale'] ? 'Meldung veraltet: nicht als aktueller Stand verwenden.' : null)];
    }

    /** @param array<string,mixed> $f @return array<string,mixed> */
    public function list(array $f = []): array
    {
        $out = [];
        foreach ($this->rows(isset($f['runtime']) ? (int) $f['runtime'] : null) as $r) {
            $items = array_values(array_filter((array) ($r['snapshot']['items'] ?? []), static fn($i) => (!isset($f['type']) || $i['type'] === $f['type']) && (!isset($f['supported']) || $i['supported'] === (bool) $f['supported'])));
            $out[] = ['runtime' => $r['runtime'], 'name' => $r['name'], 'agentVersion' => $r['agentVersion'], 'build' => $r['snapshot']['build'] ?? $r['build'], 'adapters' => $items, 'meta' => self::freshness($r)];
        }
        return ['runtimes' => $out, 'note' => 'Selbstauskunft der Runtimes (nur lesend). Einzelne Adapter: adapter_get; Health: adapter_health.'];
    }

    /** @return array<string,mixed> */
    public function get(string $adapterId, ?int $runtime = null): array
    {
        $found = [];
        foreach ($this->rows($runtime) as $r) {
            foreach ((array) ($r['snapshot']['items'] ?? []) as $i) {
                if ($i['id'] === $adapterId) {
                    $found[] = ['runtime' => $r['runtime'], 'name' => $r['name'], 'adapter' => $i + ['build' => $r['snapshot']['build'] ?? null, 'agentVersion' => $r['snapshot']['agent'] ?? $r['agentVersion']], 'meta' => self::freshness($r)];
                }
            }
        }
        if ($found === []) {
            throw new \InvalidArgumentException('adapter_unknown: Kein gemeldeter Adapter mit dieser ID (adapter_list zeigt die gemeldeten).');
        }
        return ['adapterId' => $adapterId, 'runtimes' => $found, 'note' => 'Konfigurationsschemas und Suiten liegen im Repository (agent/suites, agent/schemas), nicht in der Meldung.'];
    }

    /** Zusammenfassung je Runtime: nie „ready“ ohne aktuelle Meldung. @param array<string,mixed> $f @return array<string,mixed> */
    public function health(array $f = []): array
    {
        $out = [];
        foreach ($this->rows(isset($f['runtime']) ? (int) $f['runtime'] : null) as $r) {
            $items = (array) ($r['snapshot']['items'] ?? []);
            $by = ['ready' => 0, 'degraded' => 0, 'unsupported' => 0, 'unknown' => 0];
            foreach ($items as $i) {
                $by[$i['health']] = ($by[$i['health']] ?? 0) + 1;
            }
            $state = $r['snapshot'] === null || $r['stale'] ? 'unknown' : ($by['degraded'] > 0 ? 'degraded' : 'ready');
            $out[] = ['runtime' => $r['runtime'], 'name' => $r['name'], 'health' => $state, 'counts' => $by, 'degraded' => array_values(array_map(static fn($i) => $i['id'], array_filter($items, static fn($i) => $i['health'] === 'degraded'))),
                'notBound' => array_values(array_map(static fn($i) => $i['id'], array_filter($items, static fn($i) => $i['supported'] && $i['binding'] !== 'available'))), 'meta' => self::freshness($r)];
        }
        return ['runtimes' => $out, 'note' => 'Health ist die statische Selbstbewertung (kein Netzabruf). „notBound“: Adapter ohne Testanbindung – nicht als getestet werten.'];
    }

    /** @param array<string,mixed> $f @return array<string,mixed> */
    public function runtimeInfo(array $f = []): array
    {
        $out = [];
        foreach ($this->rows(isset($f['runtime']) ? (int) $f['runtime'] : null) as $r) {
            $s = $r['snapshot'];
            $out[] = ['runtime' => $r['runtime'], 'name' => $r['name'], 'status' => $r['status'], 'agentVersion' => $s['agent'] ?? $r['agentVersion'], 'buildCommit' => $s['build'] ?? $r['build'], 'protocol' => $r['protocol'], 'capabilities' => $r['capabilities'],
                'registryVersion' => $s['v'] ?? null, 'engineRev' => $s['engineRev'] ?? null, 'transportRev' => $s['transportRev'] ?? null, 'testKinds' => $s['testKinds'] ?? [], 'lastContact' => $r['reportedAt'], 'meta' => self::freshness($r)];
        }
        return ['runtimes' => $out];
    }
}
