<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

use PDO;

/**
 * Einrichtung eines MCP-Berechtigungsprofils (Setup-Assistent, Upgrade-Dialog, Cockpit). Gemeinsame Logik für alle drei Wege.
 * Nur Werkzeugfreigaben werden geändert, und nur additiv (Ausnahme: „MCP deaktiviert“). Es werden nie Tokens ausgestellt, Clients freigegeben,
 * Rollen vergeben oder bestehende Freigaben anderer Werkzeuge entzogen. Erhöhte Rechte nur mit ausdrücklicher Bestätigung. Idempotent.
 */
final class ProfileSetup
{
    /** Stand der MCP-Funktionen; steigt mit neuen Scopes/Profilen und löst den Einrichtungsdialog bei bestehenden Installationen aus. */
    public const SETUP_VERSION = 1;

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return \Closure(string):bool */
    public function granted(): \Closure
    {
        $rows = [];
        foreach ($this->pdo->query('SELECT tool, enabled FROM mcp_tool_grants')->fetchAll() as $r) {
            $rows[$r['tool']] = (int) $r['enabled'] === 1;
        }
        return static fn(string $t): bool => $rows[$t] ?? (McpServer::catalog()[$t][3] ?? false);
    }

    public function get(string $key): ?string
    {
        $st = $this->pdo->prepare('SELECT v FROM mcp_settings WHERE k = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    private function set(string $key, string $value, ?string $by): void
    {
        $this->pdo->prepare('INSERT INTO mcp_settings (k, v, updated_by, updated_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)')->execute([$key, $value, $by, $this->ts()]);
    }

    /** @return array{profile:?string,version:int,appliedAt:?string} */
    public function current(): array
    {
        $st = $this->pdo->prepare("SELECT k, v, updated_at FROM mcp_settings WHERE k IN ('profile','setup_version')");
        $st->execute();
        $m = [];
        $at = null;
        foreach ($st->fetchAll() as $r) {
            $m[$r['k']] = $r['v'];
            $at = $r['k'] === 'profile' ? $r['updated_at'] : $at;
        }
        return ['profile' => $m['profile'] ?? null, 'version' => (int) ($m['setup_version'] ?? 0), 'appliedAt' => $at];
    }

    /** Bestehende Installation mit neuen, noch nicht durchgesehenen MCP-Funktionen. */
    public function needsReview(): bool
    {
        return $this->current()['version'] < self::SETUP_VERSION;
    }

    /**
     * Vorschau: was würde sich ändern? Ändert nichts.
     * @return array{profile:string,label:string,description:string,scopes:list<string>,roles:array<string,list<string>>,enable:list<string>,already:list<string>,disable:list<string>,needsConfirm:bool,restrictions:list<string>,runtime:list<string>,external:list<array{title:string,how:string}>,auth:list<string>}
     */
    public function plan(string $profileId, string $baseUrl): array
    {
        $p = Profiles::get($profileId);
        if ($p === null) {
            throw new \InvalidArgumentException('Unbekanntes Profil.');
        }
        $granted = $this->granted();
        $tools = Profiles::toolsOf($profileId);
        $enable = array_values(array_filter($tools, static fn(string $t) => !$granted($t)));
        $already = array_values(array_diff($tools, $enable));
        $disable = [];
        if ($profileId === 'off') {
            $disable = array_values(array_filter(array_keys(McpServer::catalog()), static fn(string $t) => $granted($t)));
        }
        $roles = Profiles::rolesByScope($p);
        $ext = [];
        foreach ($roles as $scope => $rs) {
            $ext[] = ['title' => 'Entra: App-Rolle für ' . $scope . ' zuweisen', 'how' => 'Entra Admin Center → Enterprise applications → BlogSite → Users and groups → Add user/group → Person wählen → Rolle „' . implode('“ oder „', $rs) . '“ → Assign. Die Person meldet sich danach in BlogSite neu an.'];
        }
        $b = rtrim($baseUrl, '/');
        if (in_array('oauth', $p['auth'], true)) {
            $ext[] = ['title' => 'MCP-Client: Verbindung herstellen (OAuth)', 'how' => 'Im Client (z. B. Claude oder ChatGPT) den Server ' . $b . '/mcp hinzufügen und der Anmeldung folgen. Der Client braucht einen Eintrag unter MCP-Plattform → OAuth-Clients (oder darf sich selbst registrieren).' . ($p['clientApproval'] ? ' Für ' . implode(', ', $p['clientApproval']) . ' zusätzlich die Freigabe des Clients durch einen Administrator.' : '')];
        }
        if (in_array('personal', $p['auth'], true) && $p['scopes'] !== []) {
            $ext[] = ['title' => 'Persönliches Token erzeugen', 'how' => 'MCP-Plattform → Persönliches Token erzeugen → Profil „' . $p['label'] . '“ wählen. Das Token wird nur einmal angezeigt; im Client als Authorization: Bearer eintragen.'];
        }
        return ['profile' => $profileId, 'label' => (string) ($p['setupLabel'] ?? $p['label']), 'description' => (string) $p['description'], 'scopes' => $p['scopes'], 'roles' => $roles, 'enable' => $enable, 'already' => $already, 'disable' => $disable,
            'needsConfirm' => (bool) $p['privileged'] || $profileId === 'off', 'restrictions' => $p['restrictions'], 'runtime' => $p['runtime'], 'external' => $ext, 'auth' => $p['auth']];
    }

    /**
     * Profil anwenden: Werkzeugfreigaben setzen (additiv), Stand merken, Änderung für den Rückbau sichern, auditieren.
     * @param \Closure(string,string,?string,?string,?string):void|null $audit
     * @return array{changed:int,profile:string}
     */
    public function apply(string $profileId, bool $confirm, ?string $byOid, ?\Closure $audit = null): array
    {
        $plan = $this->plan($profileId, '');
        if ($plan['needsConfirm'] && !$confirm) {
            throw new \InvalidArgumentException('Dieses Profil erweitert Rechte bzw. schaltet Freigaben ab und braucht eine ausdrückliche Bestätigung. Es wurde nichts geändert.');
        }
        $before = [];
        $this->pdo->beginTransaction();
        try {
            foreach ($plan['enable'] as $t) {
                $before[$t] = 0;
                $this->pdo->prepare('INSERT INTO mcp_tool_grants (tool, enabled) VALUES (?,1) ON DUPLICATE KEY UPDATE enabled = 1')->execute([$t]);
            }
            foreach ($plan['disable'] as $t) {
                $before[$t] = 1;
                $this->pdo->prepare('INSERT INTO mcp_tool_grants (tool, enabled) VALUES (?,0) ON DUPLICATE KEY UPDATE enabled = 0')->execute([$t]);
            }
            $this->set('last_changes', json_encode($before, JSON_UNESCAPED_SLASHES) ?: '{}', $byOid);
            $this->set('last_profile_before', (string) ($this->current()['profile'] ?? ''), $byOid);
            $this->set('profile', $profileId, $byOid);
            $this->set('setup_version', (string) self::SETUP_VERSION, $byOid);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        if ($audit !== null) {
            $audit('mcp.setup.apply', 'success', $byOid, $profileId, count($before) . ' Freigaben geändert');
        }
        return ['changed' => count($before), 'profile' => $profileId];
    }

    /** Einrichtungsdialog bewusst überspringen (nichts ändern), damit er nicht wiederkehrt, bis neue Funktionen kommen. */
    public function dismiss(?string $byOid): void
    {
        $this->set('setup_version', (string) self::SETUP_VERSION, $byOid);
    }

    /** Letzte Anwendung zurücknehmen (Rollback der Werkzeugfreigaben). @return int Anzahl zurückgesetzter Freigaben */
    public function rollback(?string $byOid, ?\Closure $audit = null): int
    {
        $raw = $this->get('last_changes');
        $before = $raw !== null ? json_decode($raw, true) : null;
        if (!is_array($before) || $before === []) {
            return 0;
        }
        $this->pdo->beginTransaction();
        try {
            foreach ($before as $t => $v) {
                if (isset(McpServer::catalog()[(string) $t])) {
                    $this->pdo->prepare('INSERT INTO mcp_tool_grants (tool, enabled) VALUES (?,?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)')->execute([(string) $t, (int) $v]);
                }
            }
            $prev = $this->get('last_profile_before');
            $prev === null || $prev === '' ? $this->pdo->prepare("DELETE FROM mcp_settings WHERE k = 'profile'")->execute() : $this->set('profile', $prev, $byOid);
            $this->set('last_changes', '{}', $byOid);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        if ($audit !== null) {
            $audit('mcp.setup.rollback', 'success', $byOid, null, count($before) . ' Freigaben zurückgesetzt');
        }
        return count($before);
    }
}
