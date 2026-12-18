<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use PDO;

/**
 * Freigabe-Registry für MCP-Server (ADR-INFRA-005). Deny by Default: Ein Agent darf nur registrierte, aktive Server nennen,
 * und je Server nur ausdrücklich erlaubte Werkzeuge. Die Registry speichert keine Zugangsdaten; sie wird beim Claim aufgelöst und
 * dem Runner übergeben, der Aufrufe außerhalb der Liste ablehnt. Ausgaben von MCP-Servern gelten als unvertrauenswürdig.
 */
final class McpServers
{
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @return array{name:string,url:string,description:string,tools:list<string>} @throws \InvalidArgumentException */
    public static function validate(string $name, string $url, string $description, string $toolsCsv): array
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $name) !== 1) {
            throw new \InvalidArgumentException('Name: 2–40 Zeichen a–z, 0–9, Bindestrich.');
        }
        $u = parse_url($url);
        $host = strtolower((string) ($u['host'] ?? ''));
        if (
            strlen($url) > 300 || $u === false || ($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['pass']) || isset($u['query']) || isset($u['fragment'])
            || (isset($u['port']) && $u['port'] !== 443) || !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host)
            || preg_match('/(^|\.)(localhost|local|internal|lan|home|corp|intranet)$/', $host) || !preg_match('#^(/[A-Za-z0-9._~/-]{0,200})?$#', (string) ($u['path'] ?? ''))
            || str_contains((string) ($u['path'] ?? ''), '..') || str_contains(substr($url, 8), '//')
        ) {
            throw new \InvalidArgumentException('URL: nur https, Port 443, öffentlicher Hostname (keine IP, keine lokalen Namen), kein Benutzerinfo/Query/Fragment.');
        }
        if (mb_strlen($description) > 200 || preg_match('/[\x00-\x1f\x7f<>]/', $description)) {
            throw new \InvalidArgumentException('Beschreibung: höchstens 200 Zeichen, ohne Steuerzeichen und spitze Klammern.');
        }
        $tools = array_values(array_unique(array_filter(array_map('trim', explode(',', $toolsCsv)), static fn($t) => $t !== '')));
        if ($tools === [] || count($tools) > 30 || array_filter($tools, static fn($t) => preg_match('/^[a-z0-9][a-z0-9._-]{0,59}$/i', $t) !== 1)) {
            throw new \InvalidArgumentException('Erlaubte Werkzeuge: 1–30 Namen, kommagetrennt (keine Platzhalter) – ohne Liste ist nichts erlaubt.');
        }
        return ['name' => $name, 'url' => $url, 'description' => $description, 'tools' => $tools];
    }

    /** @return int Server-ID @throws \InvalidArgumentException */
    public function save(string $name, string $url, string $description, string $toolsCsv, ?string $byOid): int
    {
        $v = self::validate($name, $url, $description, $toolsCsv);
        $ts = ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO mcp_servers (name, url, description, allowed_tools, enabled, created_by, created_at, updated_at) VALUES (?,?,?,?,1,?,?,?)
            ON DUPLICATE KEY UPDATE url = VALUES(url), description = VALUES(description), allowed_tools = VALUES(allowed_tools), updated_at = VALUES(updated_at)')
            ->execute([$v['name'], $v['url'], $v['description'], json_encode($v['tools']), $byOid, $ts, $ts]);
        $st = $this->pdo->prepare('SELECT id FROM mcp_servers WHERE name = ?');
        $st->execute([$name]);
        return (int) $st->fetchColumn();
    }

    public function setEnabled(int $id, bool $on): void
    {
        $this->pdo->prepare('UPDATE mcp_servers SET enabled = ? WHERE id = ?')->execute([$on ? 1 : 0, $id]);
    }

    /** Löschen nur, wenn kein Agent den Server nennt. @throws \InvalidArgumentException */
    public function delete(int $id): void
    {
        $st = $this->pdo->prepare('SELECT name FROM mcp_servers WHERE id = ?');
        $st->execute([$id]);
        $name = $st->fetchColumn();
        if ($name === false) {
            return;
        }
        foreach ((new Registry($this->pdo, $this->now))->all() as $a) {
            if (in_array($name, $a['definition']['mcp_servers'], true)) {
                throw new \InvalidArgumentException('Der Server wird von Agent „' . $a['agent_key'] . '“ verwendet.');
            }
        }
        $this->pdo->prepare('DELETE FROM mcp_servers WHERE id = ?')->execute([$id]);
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'url' => $r['url'], 'description' => $r['description'], 'tools' => json_decode($r['allowed_tools'], true) ?: [], 'enabled' => (int) $r['enabled'] === 1],
            $this->pdo->query('SELECT id, name, url, description, allowed_tools, enabled FROM mcp_servers ORDER BY name')->fetchAll());
    }

    /**
     * Prüft die Namen einer Agentendefinition: unbekannte oder deaktivierte Server sind nicht erlaubt.
     * @param list<string> $names @throws \InvalidArgumentException
     */
    public function assertUsable(array $names): void
    {
        if ($names === []) {
            return;
        }
        $active = array_column(array_filter($this->all(), static fn($s) => $s['enabled']), 'name');
        if ($missing = array_diff($names, $active)) {
            throw new \InvalidArgumentException('MCP-Server nicht freigegeben oder deaktiviert: ' . implode(', ', array_map(static fn($n) => substr($n, 0, 40), $missing)));
        }
    }

    /** Für den Claim: nur aktive, genannte Server mit ihren erlaubten Werkzeugen (keine Zugangsdaten). @param list<string> $names @return list<array{name:string,url:string,allowed_tools:list<string>}> */
    public function resolve(array $names): array
    {
        return array_values(array_map(static fn($s) => ['name' => $s['name'], 'url' => $s['url'], 'allowed_tools' => $s['tools']],
            array_filter($this->all(), static fn($s) => $s['enabled'] && in_array($s['name'], $names, true))));
    }
}
