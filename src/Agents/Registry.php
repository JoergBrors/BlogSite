<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use PDO;

/** Lesender Zugriff auf zentral geführte Agenten (Altbestand). Neue Agenten legt niemand mehr zentral an: Agenten werden gepusht (ADR-AGENT-003). */
final class Registry
{
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @return list<array{id:int,agent_key:string,enabled:int,current_version:int,definition:array<string,mixed>}> */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT a.id, a.agent_key, a.enabled, a.current_version, v.definition FROM agents a JOIN agent_versions v ON v.agent_id = a.id AND v.version_no = a.current_version WHERE a.connection_id IS NULL ORDER BY a.agent_key')->fetchAll(); // Spiegel autonomer Agenten (Connect) werden separat angezeigt
        return array_map(static fn($r) => [...$r, 'id' => (int) $r['id'], 'current_version' => (int) $r['current_version'], 'definition' => json_decode($r['definition'], true)], $rows);
    }

    /** @return array<string,mixed>|null */
    public function definition(int $agentId, int $version): ?array
    {
        $st = $this->pdo->prepare('SELECT definition FROM agent_versions WHERE agent_id = ? AND version_no = ?');
        $st->execute([$agentId, $version]);
        $d = $st->fetchColumn();
        return $d === false ? null : json_decode((string) $d, true);
    }
}
