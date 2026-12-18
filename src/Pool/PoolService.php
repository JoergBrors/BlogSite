<?php
declare(strict_types=1);

namespace BlogSite\Pool;

use BlogSite\Agents\McpServers;
use PDO;

/**
 * KI-Agent-Pool (ADR-INFRA-006). Der Blog-Server hält die Konfiguration je Agent verschlüsselt (ConfigVault) und liefert sie
 * ausschließlich age-verschlüsselt an den Empfänger des Agenten aus. Private age-Schlüssel kennt er nie.
 */
final class PoolService
{
    public const KINDS = ['research', 'mcp', 'crawler'];

    public function __construct(private readonly PDO $pdo, private readonly ConfigVault $vault, private readonly \Closure $now)
    {
    }

    /**
     * Prüft die Konfiguration streng (Deny by Default). Erlaubt: topic, instructions, provider, model, sources_allowlist, refresh_minutes, tools.
     * @param array<string,mixed> $c @return array<string,mixed> @throws \InvalidArgumentException
     */
    public static function validateConfig(array $c, string $kind): array
    {
        $allowed = ['topic', 'instructions', 'provider', 'model', 'sources_allowlist', 'refresh_minutes', 'tools'];
        if (array_diff(array_keys($c), $allowed) !== []) {
            throw new \InvalidArgumentException('Unbekannte Konfigurationsfelder: ' . implode(', ', array_diff(array_keys($c), $allowed)));
        }
        $out = [];
        foreach (['topic' => 120, 'instructions' => 4000, 'model' => 80] as $k => $max) {
            if (isset($c[$k])) {
                if (!is_string($c[$k]) || mb_strlen($c[$k]) > $max || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $c[$k])) {
                    throw new \InvalidArgumentException("{$k}: Text bis {$max} Zeichen ohne Steuerzeichen.");
                }
                $out[$k] = $c[$k];
            }
        }
        if (isset($c['provider'])) {
            if (!in_array($c['provider'], ['anthropic', 'openai', 'mock'], true)) {
                throw new \InvalidArgumentException('provider: anthropic, openai oder mock.');
            }
            $out['provider'] = $c['provider'];
        }
        if (isset($c['sources_allowlist'])) {
            $hosts = $c['sources_allowlist'];
            if (!is_array($hosts) || count($hosts) > 30) {
                throw new \InvalidArgumentException('sources_allowlist: höchstens 30 Hostnamen.');
            }
            foreach ($hosts as $h) {
                if (!is_string($h) || !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $h)) {
                    throw new \InvalidArgumentException('Quell-Host ungültig (öffentliche Domain mit TLD): ' . (is_string($h) ? $h : '?'));
                }
            }
            $out['sources_allowlist'] = array_values(array_unique($hosts));
        }
        if (isset($c['refresh_minutes'])) {
            if (!is_int($c['refresh_minutes']) || $c['refresh_minutes'] < 15 || $c['refresh_minutes'] > 10080) {
                throw new \InvalidArgumentException('refresh_minutes: 15–10080.');
            }
            $out['refresh_minutes'] = $c['refresh_minutes'];
        }
        if (isset($c['tools'])) {
            if (!is_array($c['tools']) || count($c['tools']) > 30 || array_filter($c['tools'], static fn($t) => !is_string($t) || preg_match('/^[a-z0-9][a-z0-9._-]{0,59}$/i', $t) !== 1)) {
                throw new \InvalidArgumentException('tools: bis zu 30 Namen.');
            }
            $out['tools'] = array_values(array_unique($c['tools']));
        }
        if ($kind === 'research' && (empty($out['topic']) || empty($out['instructions']))) {
            throw new \InvalidArgumentException('Recherche-Agenten brauchen topic und instructions.');
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $config @param list<array{kind:string,name:string}> $members
     * @return int Agent-ID @throws \InvalidArgumentException
     */
    public function save(string $name, string $kind, string $url, string $audience, ?string $machineOid, string $recipient, array $config, array $members, ?string $byOid): int
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $name) !== 1 || !in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Name: 2–40 Zeichen a–z, 0–9, Bindestrich; Art: research, mcp oder crawler.');
        }
        // Gleiche URL-Regeln wie bei MCP-Servern (https, Port 443, öffentlicher Host).
        McpServers::validate($name, $url, '', 'x');
        if (preg_match('#^(api://[A-Za-z0-9._-]{1,80}|https://[A-Za-z0-9._/-]{1,100})$#', $audience) !== 1) {
            throw new \InvalidArgumentException('audience: api://… oder https://… (Entra-App-ID-URI).');
        }
        if ($machineOid !== null && $machineOid !== '' && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $machineOid) !== 1) {
            throw new \InvalidArgumentException('Objekt-ID der Managed Identity ungültig (GUID).');
        }
        Age::decodeRecipient($recipient);
        $cfg = self::validateConfig($config, $kind);
        $existing = $this->idOf($name);
        $this->checkMembers($name, $members);
        $now = ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $oid = $machineOid === '' ? null : $machineOid;
        $this->pdo->beginTransaction();
        try {
            if ($existing === null) {
                $this->pdo->prepare('INSERT INTO pool_agents (name, kind, url, audience, machine_oid, age_recipient, config_cipher, config_version, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$name, $kind, $url, $audience, $oid, $recipient, '', 1, $byOid, $now, $now]);
                $id = (int) $this->pdo->lastInsertId();
                $version = 1;
            } else {
                $id = $existing;
                $vs = $this->pdo->prepare('SELECT config_version FROM pool_agents WHERE id = ?');
                $vs->execute([$id]);
                $version = (int) $vs->fetchColumn() + 1;
                $this->pdo->prepare('UPDATE pool_agents SET kind=?, url=?, audience=?, machine_oid=?, age_recipient=?, config_version=?, updated_at=? WHERE id=?')
                    ->execute([$kind, $url, $audience, $oid, $recipient, $version, $now, $id]);
            }
            $this->pdo->prepare('UPDATE pool_agents SET config_cipher = ? WHERE id = ?')
                ->execute([$this->vault->seal(json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $name), $id]);
            $this->pdo->prepare('DELETE FROM pool_members WHERE agent_id = ?')->execute([$id]);
            $ins = $this->pdo->prepare('INSERT INTO pool_members (agent_id, member_kind, member_name) VALUES (?,?,?)');
            foreach ($members as $m) {
                $ins->execute([$id, $m['kind'], $m['name']]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e instanceof \PDOException && str_contains($e->getMessage(), '1062') ? new \InvalidArgumentException('Name oder Identität sind bereits vergeben.') : $e;
        }
        return $id;
    }

    /** @param list<array{kind:string,name:string}> $members @throws \InvalidArgumentException */
    private function checkMembers(string $self, array $members): void
    {
        if (count($members) > 20) {
            throw new \InvalidArgumentException('Höchstens 20 Mitglieder.');
        }
        foreach ($members as $m) {
            if (!in_array($m['kind'], ['mcp', 'agent'], true) || preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $m['name']) !== 1) {
                throw new \InvalidArgumentException('Mitglied ungültig.');
            }
            if ($m['kind'] === 'mcp') {
                $st = $this->pdo->prepare('SELECT 1 FROM mcp_servers WHERE name = ? AND enabled = 1');
                $st->execute([$m['name']]);
                if ($st->fetchColumn() === false) {
                    throw new \InvalidArgumentException('MCP-Server „' . $m['name'] . '“ ist nicht registriert oder deaktiviert.');
                }
            } else {
                if ($m['name'] === $self || $this->idOf($m['name']) === null) {
                    throw new \InvalidArgumentException('Pool-Agent „' . $m['name'] . '“ existiert nicht (oder verweist auf sich selbst).');
                }
                if ($this->reaches($m['name'], $self)) {
                    throw new \InvalidArgumentException('Zyklus: „' . $m['name'] . '“ nutzt bereits „' . $self . '“.');
                }
            }
        }
    }

    /** Erreicht $from über Agent-Mitglieder den Agenten $target? */
    private function reaches(string $from, string $target, int $depth = 0): bool
    {
        if ($depth > 10) {
            return true; // zu tief verschachtelt gilt als Zyklus
        }
        $st = $this->pdo->prepare("SELECT m.member_name FROM pool_members m JOIN pool_agents a ON a.id = m.agent_id WHERE a.name = ? AND m.member_kind = 'agent'");
        $st->execute([$from]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) {
            if ($n === $target || $this->reaches((string) $n, $target, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    private function idOf(string $name): ?int
    {
        $st = $this->pdo->prepare('SELECT id FROM pool_agents WHERE name = ?');
        $st->execute([$name]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int) $v;
    }

    /** @return list<array<string,mixed>> Übersicht ohne Konfigurationsinhalt */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT id, name, kind, url, audience, machine_oid, age_recipient, age_recipient_next, next_confirmed, config_version, enabled, last_fetch_at FROM pool_agents ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['fingerprint'] = Age::fingerprint($r['age_recipient']);
            $r['next_fingerprint'] = $r['age_recipient_next'] ? Age::fingerprint($r['age_recipient_next']) : null;
            $st = $this->pdo->prepare('SELECT member_kind, member_name FROM pool_members WHERE agent_id = ? ORDER BY member_kind, member_name');
            $st->execute([$r['id']]);
            $r['members'] = $st->fetchAll(PDO::FETCH_ASSOC);
        }
        return $rows;
    }

    public function setEnabled(int $id, bool $on): void
    {
        $this->pdo->prepare('UPDATE pool_agents SET enabled = ? WHERE id = ?')->execute([$on ? 1 : 0, $id]);
    }

    public function delete(int $id): void
    {
        $st = $this->pdo->prepare('SELECT name FROM pool_agents WHERE id = ?');
        $st->execute([$id]);
        $name = $st->fetchColumn();
        $use = $this->pdo->prepare("SELECT a.name FROM pool_members m JOIN pool_agents a ON a.id = m.agent_id WHERE m.member_kind = 'agent' AND m.member_name = ?");
        $use->execute([(string) $name]);
        if (($u = $use->fetchColumn()) !== false) {
            throw new \InvalidArgumentException('Der Agent wird von „' . $u . '“ als Quelle genutzt.');
        }
        $this->pdo->prepare('DELETE FROM pool_agents WHERE id = ?')->execute([$id]);
    }

    /**
     * Konfigurationspaket für die Maschinenidentität: JSON, age-verschlüsselt an den aktuellen (und – während eines Austauschs und nach
     * Bestätigung – den neuen) Empfänger. Null, wenn die Identität keinem aktiven Agenten zugeordnet ist.
     * @return array{ciphertext:string,version:int,recipients:int}|null
     */
    public function bundleFor(string $machineOid): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM pool_agents WHERE machine_oid = ? AND enabled = 1');
        $st->execute([$machineOid]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if ($a === false) {
            return null;
        }
        $cfg = json_decode($this->vault->open($a['config_cipher'], $a['name']), true, 8, JSON_THROW_ON_ERROR);
        $members = [];
        $mst = $this->pdo->prepare('SELECT member_kind, member_name FROM pool_members WHERE agent_id = ?');
        $mst->execute([$a['id']]);
        foreach ($mst->fetchAll(PDO::FETCH_ASSOC) as $m) {
            if ($m['member_kind'] === 'mcp') {
                $s = $this->pdo->prepare('SELECT name, url, allowed_tools FROM mcp_servers WHERE name = ? AND enabled = 1');
                $s->execute([$m['member_name']]);
                if ($r = $s->fetch(PDO::FETCH_ASSOC)) {
                    $members[] = ['kind' => 'mcp', 'name' => $r['name'], 'url' => $r['url'], 'tools' => json_decode($r['allowed_tools'], true), 'auth' => 'none'];
                }
            } else {
                $s = $this->pdo->prepare('SELECT name, url, audience FROM pool_agents WHERE name = ? AND enabled = 1');
                $s->execute([$m['member_name']]);
                if ($r = $s->fetch(PDO::FETCH_ASSOC)) {
                    $members[] = ['kind' => 'agent', 'name' => $r['name'], 'url' => $r['url'], 'audience' => $r['audience'], 'auth' => 'entra'];
                }
            }
        }
        $payload = ['name' => $a['name'], 'kind' => $a['kind'], 'version' => (int) $a['config_version'], 'issued_at' => ($this->now)()->format(DATE_ATOM), 'config' => (object) $cfg, 'members' => $members];
        $rcp = [$a['age_recipient']];
        if ($a['age_recipient_next'] !== null && (int) $a['next_confirmed'] === 1) {
            $rcp[] = $a['age_recipient_next']; // Übergang: beide Schlüssel können lesen, bis der Agent den Wechsel bestätigt
        }
        $this->pdo->prepare('UPDATE pool_agents SET last_fetch_at = ? WHERE id = ?')->execute([($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $a['id']]);
        return ['ciphertext' => base64_encode(Age::encrypt(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $rcp)), 'version' => (int) $a['config_version'], 'recipients' => count($rcp)];
    }

    // ---- Schlüsselaustausch: Agent schlägt vor → Mensch bestätigt Fingerabdruck → Agent bestätigt Besitz → Promotion ----

    /** Vom Agenten: neuen Empfänger vorschlagen. Setzt eine vorherige Bestätigung zurück. @throws \InvalidArgumentException */
    public function proposeKey(string $machineOid, string $newRecipient): string
    {
        Age::decodeRecipient($newRecipient);
        $st = $this->pdo->prepare('UPDATE pool_agents SET age_recipient_next = ?, next_confirmed = 0 WHERE machine_oid = ? AND enabled = 1 AND age_recipient <> ?');
        $st->execute([$newRecipient, $machineOid, $newRecipient]);
        if ($st->rowCount() !== 1) {
            throw new \InvalidArgumentException('Kein Agent für diese Identität oder Schlüssel unverändert.');
        }
        return Age::fingerprint($newRecipient);
    }

    /** Vom Menschen: Fingerabdruck des vorgeschlagenen Schlüssels abgleichen und bestätigen. @throws \InvalidArgumentException */
    public function confirmNextKey(int $id, string $fingerprint): void
    {
        $st = $this->pdo->prepare('SELECT age_recipient_next FROM pool_agents WHERE id = ?');
        $st->execute([$id]);
        $next = $st->fetchColumn();
        if (!is_string($next) || !hash_equals(Age::fingerprint($next), preg_replace('/\s+/', ' ', trim(strtolower($fingerprint))))) {
            throw new \InvalidArgumentException('Fingerabdruck stimmt nicht mit dem vorgeschlagenen Schlüssel überein.');
        }
        $this->pdo->prepare('UPDATE pool_agents SET next_confirmed = 1 WHERE id = ?')->execute([$id]);
    }

    /** Vom Menschen: Vorschlag verwerfen. */
    public function cancelNextKey(int $id): void
    {
        $this->pdo->prepare('UPDATE pool_agents SET age_recipient_next = NULL, next_confirmed = 0 WHERE id = ?')->execute([$id]);
    }

    /** Vom Agenten: Besitz des neuen Schlüssels bestätigt (er hat das Paket mit dem neuen Schlüssel gelesen) → neuer Schlüssel wird aktiv. */
    public function promoteKey(string $machineOid, string $fingerprint): bool
    {
        $st = $this->pdo->prepare('SELECT id, age_recipient_next, next_confirmed FROM pool_agents WHERE machine_oid = ? AND enabled = 1');
        $st->execute([$machineOid]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if ($a === false || (int) $a['next_confirmed'] !== 1 || !is_string($a['age_recipient_next']) || !hash_equals(Age::fingerprint($a['age_recipient_next']), preg_replace('/\s+/', ' ', trim(strtolower($fingerprint))))) {
            return false;
        }
        $this->pdo->prepare('UPDATE pool_agents SET age_recipient = age_recipient_next, age_recipient_next = NULL, next_confirmed = 0, config_version = config_version + 1 WHERE id = ?')->execute([$a['id']]);
        return true;
    }

    /** Schlüsselring rotiert: alle Konfigurationen mit dem aktiven Schlüssel neu verschlüsseln. @return int Anzahl */
    public function reencryptAll(): int
    {
        $n = 0;
        foreach ($this->pdo->query('SELECT id, name, config_cipher FROM pool_agents')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($this->vault->needsRotation($r['config_cipher'])) {
                $this->pdo->prepare('UPDATE pool_agents SET config_cipher = ? WHERE id = ?')->execute([$this->vault->reencrypt($r['config_cipher'], $r['name']), $r['id']]);
                $n++;
            }
        }
        return $n;
    }
}
