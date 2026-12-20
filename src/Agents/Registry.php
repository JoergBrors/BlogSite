<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use PDO;

/** Agenten und ihre versionierten Definitionen. Jede Änderung erzeugt eine neue Version; laufende Jobs behalten ihre Version. */
final class Registry
{
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @return array{id:int,version:int,created:bool} @throws \InvalidArgumentException */
    public function save(string $key, string $definitionJson, ?string $byOid): array
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{2,39}$/', $key) !== 1) {
            throw new \InvalidArgumentException('Agentenschlüssel: 3–40 Zeichen a–z, 0–9, Bindestrich.');
        }
        $def = AgentDefinition::validate($definitionJson);
        (new McpServers($this->pdo, $this->now))->assertUsable($def['mcp_servers']); // nur freigegebene, aktive MCP-Server
        $json = json_encode($def, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $ts = ($this->now)()->format('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT id, current_version FROM agents WHERE agent_key = ? FOR UPDATE');
            $st->execute([$key]);
            $row = $st->fetch();
            if ($row) {
                $id = (int) $row['id'];
                $v = (int) $row['current_version'] + 1;
                $this->pdo->prepare('UPDATE agents SET current_version = ? WHERE id = ?')->execute([$v, $id]);
            } else {
                $this->pdo->prepare('INSERT INTO agents (agent_key, enabled, current_version, created_at) VALUES (?,1,1,?)')->execute([$key, $ts]);
                $id = (int) $this->pdo->lastInsertId();
                $v = 1;
            }
            $this->pdo->prepare('INSERT INTO agent_versions (agent_id, version_no, definition, created_by, created_at) VALUES (?,?,?,?,?)')->execute([$id, $v, $json, $byOid, $ts]);
            $this->pdo->commit();
            return ['id' => $id, 'version' => $v, 'created' => $row === false];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function setEnabled(int $id, bool $on): void
    {
        $this->pdo->prepare('UPDATE agents SET enabled = ? WHERE id = ?')->execute([$on ? 1 : 0, $id]);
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
