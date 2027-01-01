<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

use BlogSite\Connect\{AgentPush, RuntimeAssessment};
use PDO;

/**
 * Verbindungs- und Berechtigungsdiagnose (ADR-CONNECT-020). Klassifiziert eindeutig; „bereit“ nur mit Nachweis.
 * Unbekanntes oder nicht prüfbares ist nie READY. Gibt nie Tokens, Secrets oder Rechte fremder Clients aus.
 */
final class Diagnostics
{
    public const READY = 'READY';
    /** Verständliche Bezeichnungen der Zustände für Oberflächen (technischer Code bleibt zusätzlich sichtbar). */
    public const LABELS = ['READY' => 'Bereit', 'CONFIGURATION_REQUIRED' => 'Einrichtung erforderlich', 'SCOPE_MISSING' => 'Berechtigung fehlt (Scope)', 'ROLE_MISSING' => 'Berechtigung fehlt (App-Rolle)', 'CLIENT_APPROVAL_REQUIRED' => 'Administrative Freigabe fehlt', 'TOOL_DISABLED' => 'Werkzeuge deaktiviert', 'REAUTH_REQUIRED' => 'Neuautorisierung erforderlich', 'RUNTIME_UNAVAILABLE' => 'Runtime nicht erreichbar', 'VERSION_MISMATCH' => 'Version inkompatibel', 'BLOCKED' => 'Blockiert', 'UNKNOWN' => 'Prüfung noch nicht durchgeführt'];
    public const STATES = ['READY', 'CONFIGURATION_REQUIRED', 'SCOPE_MISSING', 'ROLE_MISSING', 'CLIENT_APPROVAL_REQUIRED', 'TOOL_DISABLED', 'REAUTH_REQUIRED', 'RUNTIME_UNAVAILABLE', 'VERSION_MISMATCH', 'BLOCKED'];
    /** Reihenfolge der Schwere (höher = gewichtiger); der schlechteste Befund bestimmt das Gesamturteil, kein Durchschnitt. */
    private const SEVERITY = ['READY' => 0, 'VERSION_MISMATCH' => 1, 'TOOL_DISABLED' => 2, 'RUNTIME_UNAVAILABLE' => 3, 'RUNTIME_CAPABILITY_MISSING' => 3, 'REAUTH_REQUIRED' => 4, 'CLIENT_APPROVAL_REQUIRED' => 5, 'SCOPE_MISSING' => 6, 'ROLE_MISSING' => 7, 'CONFIGURATION_REQUIRED' => 8, 'BLOCKED' => 9];
    /** Erste Agent-Version mit Befehl engineering.run (Auftragsverarbeitung); frühere Versionen ignorieren engineering-Aufträge. */
    public const MIN_ENGINEERING_AGENT = '0.2.7';

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now, private readonly string $baseUrl)
    {
    }

    /** @return array{id:string,label:string,state:string,detail:string,action:string,optional:bool} */
    private static function check(string $id, string $label, string $state, string $detail = '', string $action = '', bool $optional = false): array
    {
        return ['id' => $id, 'label' => $label, 'state' => $state, 'detail' => $detail, 'action' => $action, 'optional' => $optional];
    }

    /** Gesamturteil: der schlechteste nicht-optionale Befund; optionale zählen nur, wenn nichts anderes vorliegt, höchstens als READY. @param list<array<string,mixed>> $checks */
    public static function overall(array $checks): string
    {
        $worst = 'READY';
        foreach ($checks as $c) {
            if (!empty($c['optional'])) {
                continue;
            }
            if (self::SEVERITY[$c['state']] > self::SEVERITY[$worst]) {
                $worst = $c['state'];
            }
        }
        return $worst;
    }

    private function now(): \DateTimeImmutable
    {
        return ($this->now)();
    }

    /** @return list<array<string,mixed>> Systemprüfungen für ein Profil (Setup, Upgrade-Dialog, Cockpit). @param \Closure(string):bool $granted */
    public function system(string $profileId, \Closure $granted): array
    {
        $p = Profiles::get($profileId);
        if ($p === null) {
            return [self::check('profile', 'Profil', 'BLOCKED', 'Unbekanntes Profil.')];
        }
        if ($profileId === 'off') {
            return [self::check('off', 'MCP', 'READY', 'MCP ist bewusst deaktiviert; es sind keine Werkzeuge freigegeben.')];
        }
        $c = [];
        $base = rtrim($this->baseUrl, '/');
        $https = str_starts_with($base, 'https://');
        $local = (bool) preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#', $base);
        $c[] = self::check('https', 'HTTPS und kanonische Endpunkt-URL', $https ? 'READY' : ($local ? 'CONFIGURATION_REQUIRED' : 'CONFIGURATION_REQUIRED'), $https ? $base . '/mcp' : 'APP_URL ist nicht https: ' . ($base === '' ? 'leer' : $base), $https ? '' : 'APP_URL in der Konfiguration auf die öffentliche https-Adresse setzen (Einstellungen / config/.env). KI-Clients verlangen HTTPS.');
        if (!empty($p['publicMcp'])) {
            $c[] = self::check('public', 'Öffentlicher MCP-Endpunkt', 'READY', $base . '/mcp/public (nur veröffentlichte Inhalte, nur lesend)');
            return $c;
        }
        $m = (new OAuthServer($this->pdo, $this->now, new Tokens($this->pdo, $this->now), $base))->authorizationServerMetadata();
        $oauthScopes = array_diff($p['scopes'], Profiles::PERSONAL_ONLY);
        if (in_array('oauth', $p['auth'], true)) {
            $missing = array_diff($oauthScopes, $m['scopes_supported']);
            $c[] = self::check('oauth', 'OAuth-Metadaten und Resource Binding', $missing === [] ? 'READY' : 'CONFIGURATION_REQUIRED', 'resource = ' . $base . '/mcp; Scopes: ' . implode(' ', $m['scopes_supported']), $missing === [] ? '' : 'Scopes fehlen in den Metadaten: ' . implode(', ', $missing));
        }
        // Rollen: mindestens eine Person mit den nötigen App-Rollen hat sich angemeldet (Nachweis aus dem Anmeldeverzeichnis).
        foreach (Profiles::rolesByScope($p) as $scope => $roles) {
            $found = false;
            foreach ($this->pdo->query('SELECT roles FROM known_users')->fetchAll(PDO::FETCH_COLUMN) as $r) {
                if (array_intersect(explode(',', (string) $r), $roles)) {
                    $found = true;
                    break;
                }
            }
            $c[] = self::check('role.' . $scope, 'Entra-App-Rolle für ' . $scope, $found ? 'READY' : 'ROLE_MISSING', $found ? 'Mindestens eine angemeldete Person hat eine passende Rolle.' : 'Noch niemand mit einer der Rollen angemeldet: ' . implode(', ', $roles), $found ? '' : 'Entra Admin Center → Enterprise applications → BlogSite → Users and groups: Rolle ' . $roles[0] . ' zuweisen; die Person danach in BlogSite neu anmelden.');
        }
        if ($p['clientApproval'] && !in_array('personal', $p['auth'], true)) {
            $n = (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_clients WHERE enabled = 1 AND engineering_approved = 1')->fetchColumn();
            $c[] = self::check('client', 'Für Engineering freigegebener OAuth-Client', $n > 0 ? 'READY' : 'CLIENT_APPROVAL_REQUIRED', $n . ' freigegeben', $n > 0 ? '' : 'MCP-Plattform → OAuth-Clients: Client anlegen und für Engineering freigeben.');
        } elseif ($p['clientApproval']) {
            $n = (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_clients WHERE enabled = 1 AND engineering_approved = 1')->fetchColumn();
            $c[] = self::check('client', 'Für Engineering freigegebener OAuth-Client', $n > 0 ? 'READY' : 'CLIENT_APPROVAL_REQUIRED', $n > 0 ? $n . ' freigegeben' : 'keiner (persönliche Tokens funktionieren auch ohne)', 'Nur nötig, wenn ein Client sich per OAuth verbinden soll: MCP-Plattform → OAuth-Clients → für Engineering freigeben.', true);
        }
        $tools = Profiles::toolsOf($profileId);
        $off = array_values(array_filter($tools, static fn(string $t) => !$granted($t)));
        $c[] = self::check('tools', 'Werkzeuge verfügbar und freigegeben', $tools === [] ? 'CONFIGURATION_REQUIRED' : ($off === [] ? 'READY' : 'TOOL_DISABLED'), ($tools === [] ? 'keine Werkzeuge im Profil' : (count($tools) - count($off)) . ' von ' . count($tools) . ' freigegeben'), $off === [] ? '' : 'MCP-Plattform → Werkzeuge: Gruppe(n) ' . implode(', ', array_unique(array_map(static fn($t) => Profiles::THEME_OF[$t] ?? 'Sonstige', $off))) . ' einschalten, oder das Profil im Einrichtungsassistenten anwenden.');
        if (in_array('drafts:write', $p['scopes'], true)) {
            $g = $this->pdo->query('SELECT COUNT(*) FROM processing_groups WHERE mcp_enabled = 1 AND mcp_component IS NOT NULL AND mcp_component <> \'\'')->fetchColumn();
            $c[] = self::check('group', 'Verarbeitungsgruppe für MCP-Aufträge', (int) $g > 0 ? 'READY' : 'CONFIGURATION_REQUIRED', (int) $g > 0 ? 'eingerichtet' : 'keine Gruppe mit Komponente', (int) $g > 0 ? '' : 'MCP-Plattform → Aufträge: Verarbeitungsgruppe und Komponente festlegen.');
        }
        if (in_array('engineering:propose', $p['scopes'], true)) {
            $c = array_merge($c, $this->engineering());
        }
        return $c;
    }

    /** Engineering-Voraussetzungen (nur Datenbank, keine externen Aufrufe). @return list<array<string,mixed>> */
    /**
     * Adapter-Werkzeuge einzeln: Ausschlussgrund je Werkzeug (Scope, Profilgruppe, Freigabe) und Runtime-Fähigkeit adapter.test für Ausführungen.
     * Stimmt mit tools/list überein, weil beide Toolallowed/Freigabe verwenden. Ändert nichts.
     * @param list<string> $effective @return array{tools:array<string,array<string,mixed>>,check:array<string,mixed>}
     */
    private function adapterTools(array $effective, string $profileId, \Closure $granted): array
    {
        $scopes = Profiles::effectiveScopes($effective);
        $inProfile = Profiles::toolsOf($profileId);
        $out = [];
        $bad = 0;
        foreach (array_merge(AdapterTools::TOOLS, AdapterExecTools::TOOLS) as $t) {
            $need = McpServer::catalog()[$t][2];
            if (!Profiles::toolAllowed($t, $need, $scopes)) {
                $why = ['state' => 'SCOPE_MISSING', 'requiredScope' => $need, 'alternativeScopes' => Profiles::TOOL_ALT_SCOPES[$t] ?? [], 'action' => $need === 'adapter:test' ? 'Neues persönliches Token mit Profil „Adapter Test Engineer“ (Scope adapter:test; nie über OAuth).' : 'Token mit Scope ' . $need . ' oder engineering:propose verwenden.'];
            } elseif (!in_array($t, $inProfile, true)) {
                $why = ['state' => 'NOT_IN_PROFILE', 'requiredScope' => $need, 'action' => 'Das gewählte Profil enthält die Gruppe „' . (Profiles::THEME_OF[$t] ?? '') . '“ nicht.'];
            } elseif (!$granted($t)) {
                $why = ['state' => 'TOOL_DISABLED', 'requiredScope' => $need, 'action' => 'Administrator: MCP-Plattform → Werkzeuge: Gruppe „' . (Profiles::THEME_OF[$t] ?? '') . '“ einschalten, danach den Client neu verbinden.'];
            } else {
                $why = ['state' => 'READY', 'requiredScope' => $need];
            }
            $bad += $why['state'] === 'READY' ? 0 : 1;
            $out[$t] = $why;
        }
        $runtime = null;
        if (in_array('adapter:test', $scopes, true)) {
            $rows = array_values(array_filter((new AgentPush($this->pdo, $this->now))->overview(), static fn($a) => ($a['status'] ?? '') === 'active'));
            $n = RuntimeAssessment::counts((new RuntimeAssessment($this->now))->assessAll($rows, 'adapter'));
            $runtime = $n['ready'] > 0 ? 'READY' : 'RUNTIME_CAPABILITY_MISSING';
        }
        $detail = (count($out) - $bad) . ' von ' . count($out) . ' Adapter-Werkzeugen nutzbar' . ($runtime === 'RUNTIME_CAPABILITY_MISSING' ? '; keine Runtime meldet adapter.test (Agent aktualisieren)' : '');
        $state = $runtime === 'RUNTIME_CAPABILITY_MISSING' ? 'RUNTIME_CAPABILITY_MISSING' : ($bad === 0 ? 'READY' : 'TOOL_DISABLED');
        $relevant = array_intersect(array_merge(AdapterTools::TOOLS, AdapterExecTools::TOOLS), $inProfile) !== []; // nur relevant, wenn das Profil Adapter-Werkzeuge vorsieht
        return ['tools' => $out, 'check' => self::check('adapter.tools', 'Adapter-Werkzeuge', $state, $detail, $state === 'READY' ? '' : 'Je Werkzeug siehe adapterTools (Grund und Maßnahme).', !$relevant)];
    }

    public function engineering(): array
    {
        $c = [];
        $has = (bool) $this->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('eng_runs','eng_drafts','eng_reports','eng_approvals')")->fetchColumn();
        $c[] = self::check('eng.tables', 'Engineering-Auftragsverarbeitung und Freigabeprozess', $has ? 'READY' : 'CONFIGURATION_REQUIRED', $has ? 'Aufträge, Entwürfe, Berichte und Freigaben vorhanden; Freigabe nur im Cockpit (/admin/freigaben).' : 'Datenbankstruktur fehlt', $has ? '' : 'Datenbank-Migrationen ausführen (Einrichtungsassistent Schritt „Sicherheitsprüfung und Migrationen“).');
        $cat = (int) $this->pdo->query('SELECT COUNT(*) FROM catalogs WHERE enabled = 1 AND is_template = 0')->fetchColumn();
        $c[] = self::check('eng.catalog', 'Catalogs und Knowledge Store', $cat > 0 ? 'READY' : 'CONFIGURATION_REQUIRED', $cat . ' aktive(r) Catalog(s)', $cat > 0 ? '' : 'Mindestens einen Catalog aus einer Vorlage anlegen und aktivieren (Administration → Catalogs).');
        $rows = (new AgentPush($this->pdo, $this->now))->overview();
        $runtimes = array_values(array_filter($rows, static fn($a) => ($a['status'] ?? '') === 'active'));
        $ra = new RuntimeAssessment($this->now);
        $assessed = $ra->assessAll($runtimes, 'engineering');
        $n = RuntimeAssessment::counts($assessed);
        $summary = $n['coupled'] . ' gekoppelt, ' . $n['reachable'] . ' erreichbar, ' . $n['compatible'] . ' kompatibel, ' . $n['eligible'] . ' geeignet, ' . $n['ready'] . ' ausführungsbereit';
        $why = implode('; ', array_map(static fn($a) => $a['name'] . ': ' . implode(',', $a['reasonCodes']) . ($a['heartbeatAgeSeconds'] !== null ? ' (Heartbeat vor ' . $a['heartbeatAgeSeconds'] . ' s)' : ''), array_slice($assessed, 0, 5)));
        $todo = implode(' ', array_values(array_unique(array_filter(array_map(static fn($a) => $a['recommendation'], $assessed)))));
        if ($runtimes === []) {
            $c[] = self::check('eng.runtime', 'Agent-Runtime', 'RUNTIME_UNAVAILABLE', 'keine aktive Runtime gekoppelt', 'Administration → Verbindungen: Runtime koppeln und bestätigen (Funktion agent.sync).');
        } elseif ($n['ready'] > 0) {
            $c[] = self::check('eng.runtime', 'Agent-Runtime und Version', 'READY', $summary . ' (Fähigkeit engineering.run)');
        } elseif ($n['reachable'] === 0) {
            $c[] = self::check('eng.runtime', 'Agent-Runtime', 'RUNTIME_UNAVAILABLE', $summary . ' – ' . $why, $todo !== '' ? $todo : 'Agent auf dem Betreiber-Host starten und Verbindung prüfen.');
        } elseif ($n['eligible'] === 0) {
            $c[] = self::check('eng.runtime', 'Agent-Version', 'VERSION_MISMATCH', $summary . ' – ' . $why, $todo);
        } else {
            $c[] = self::check('eng.runtime', 'Agent-Runtime', 'RUNTIME_UNAVAILABLE', $summary . ' – ' . $why, $todo);
        }
        return $c;
    }

    /**
     * Diagnose des eigenen authentifizierten Zugangs (MCP-Werkzeug mcp_diagnose). Enthält nur Angaben zu diesem Token/Client.
     * @param array{oid:string,scopes:list<string>,client_id:?string,kind:string} $auth bereits rollengeprüft (effektive Scopes) @param list<string> $tokenScopes
     * @param \Closure(string):bool $granted @return array<string,mixed>
     */
    public function forAuth(array $auth, array $tokenScopes, string $profileId, \Closure $granted): array
    {
        $p = Profiles::get($profileId) ?? Profiles::get('research_reader');
        $auth += ['client_id' => null, 'kind' => 'personal'];
        $effective = array_values($auth['scopes']);
        $checks = [];
        $lostByRole = array_values(array_diff($tokenScopes, $effective));
        $missing = array_values(array_diff($p['scopes'], $tokenScopes));
        $clientApproved = null;
        $approvedForClient = [];
        if ($auth['client_id'] !== null) {
            $st = $this->pdo->prepare('SELECT engineering_approved, admin_scopes FROM mcp_clients WHERE client_id = ?');
            $st->execute([$auth['client_id']]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $approvedForClient = OAuthServer::approvedScopes($row);
            $clientApproved = (int) ($row['engineering_approved'] ?? 0) === 1;
        }
        $checks[] = self::check('auth', 'Authentifizierung', 'READY', ($auth['kind'] === 'personal' ? 'persönliches Token' : 'OAuth-Zugriff') . ' gültig');
        if ($lostByRole) {
            $need = [];
            foreach (Profiles::rolesByScope(['scopes' => $lostByRole]) as $sc => $roles) {
                $need[] = $sc . ' → eine der App-Rollen ' . implode(', ', $roles);
            }
            $checks[] = self::check('roles', 'App-Rollen', 'ROLE_MISSING', 'Rolle fehlt für: ' . implode('; ', $need) . (\BlogSite\Auth\Authorization::config() !== \BlogSite\Auth\IamConfig::empty() ? ' (Hinweis: Eine eigene IAM-Konfiguration ist aktiv.)' : ''), 'Administrator bitten, in Entra die genannte App-Rolle zuzuweisen (oder unter Administration → Identity und Access das Mapping und den Simulator prüfen); danach neu anmelden.');
        }
        $affected = static function (string $sc) use ($p): string {
            $n = array_keys(array_filter(McpServer::catalog(), static fn($d, $k) => $d[2] === $sc && in_array(Profiles::THEME_OF[$k] ?? '', $p['groups'], true), ARRAY_FILTER_USE_BOTH));
            return $n ? ' Betroffene Werkzeuge: ' . implode(', ', array_slice($n, 0, 8)) . (count($n) > 8 ? ' …' : '') . '.' : '';
        };
        foreach ($missing as $s) {
            if ($s === 'engineering:propose' && $clientApproved === false) {
                $checks[] = self::check('scope.' . $s, 'Scope ' . $s, 'CLIENT_APPROVAL_REQUIRED', 'Dieser OAuth-Client ist nicht für Engineering freigegeben.', 'Administrator: MCP-Plattform → OAuth-Clients → Engineering freigeben; danach Verbindung neu autorisieren.');
            } elseif ($auth['client_id'] !== null && in_array($s, Profiles::ADMIN_CLIENT_SCOPES, true) && !in_array($s, $approvedForClient, true)) {
                $checks[] = self::check('scope.' . $s, 'Scope ' . $s, 'CLIENT_APPROVAL_REQUIRED', 'Dieser OAuth-Client ist nicht für ' . $s . ' freigegeben.', 'Administrator: MCP-Plattform → OAuth-Clients → „Administrative Scopes freigeben“ (' . $s . '); danach Verbindung neu autorisieren und den Scope bei der Zustimmung ausdrücklich erteilen.');
            } elseif ($auth['client_id'] !== null && !in_array($s, Profiles::PERSONAL_ONLY, true)) {
                $checks[] = self::check('scope.' . $s, 'Scope ' . $s, 'REAUTH_REQUIRED', 'Scope nicht im aktuellen Zugriff.', 'Verbindung im Client trennen und neu autorisieren (bestehende Zugriffe werden nie erweitert).');
            } else {
                $checks[] = self::check('scope.' . $s, 'Scope ' . $s, 'SCOPE_MISSING', 'Nicht im Token enthalten.' . $affected($s), $s === 'catalog:admin' ? 'Nur als persönliches Token (Administrator) möglich, nie über OAuth.' : 'Neues persönliches Token mit diesem Recht erzeugen.');
            }
        }
        $tools = Profiles::toolsOf($profileId);
        $avail = array_values(array_filter($tools, static fn(string $t) => Profiles::toolAllowed($t, McpServer::catalog()[$t][2], Profiles::effectiveScopes($effective)) && $granted($t)));
        $off = array_values(array_filter($tools, static fn(string $t) => Profiles::toolAllowed($t, McpServer::catalog()[$t][2], Profiles::effectiveScopes($effective)) && !$granted($t)));
        $checks[] = self::check('tools', 'Werkzeuge', $off ? 'TOOL_DISABLED' : 'READY', count($avail) . ' nutzbar' . ($off ? ', ' . count($off) . ' nicht freigegeben' : ''), $off ? 'Administrator: MCP-Plattform → Werkzeuge: Gruppe einschalten (' . implode(', ', array_slice($off, 0, 5)) . (count($off) > 5 ? ' …' : '') . ').' : '');
        if (in_array('engineering:propose', $effective, true)) {
            $rt = array_values(array_filter($this->engineering(), static fn($x) => $x['id'] === 'eng.runtime'));
            $checks[] = $rt[0];
        }
        $adapter = $this->adapterTools($effective, $profileId, $granted);
        $checks[] = $adapter['check'];
        return ['state' => self::overall($checks), 'profile' => $profileId, 'tokenScopes' => $tokenScopes, 'effectiveScopes' => $effective, 'missingScopes' => $missing, 'tools' => ['available' => $avail, 'notEnabled' => $off], 'adapterTools' => $adapter['tools'], 'checks' => $checks];
    }

    /**
     * Lifecycle-Überwachung für das Cockpit: Probleme mit Handlungsempfehlung. Verändert nie Rechte.
     * @return list<array{level:string,text:string,link:string}>
     */
    public function lifecycle(): array
    {
        $out = [];
        $now = $this->now()->setTimezone(new \DateTimeZone('UTC'));
        $ts = static fn(\DateTimeImmutable $t): string => $t->format('Y-m-d H:i:s');
        $n = fn(string $sql, array $params = []): int => (function () use ($sql, $params): int {
            $st = $this->pdo->prepare($sql);
            $st->execute($params);
            return (int) $st->fetchColumn();
        })();
        $soon = $n("SELECT COUNT(*) FROM mcp_tokens WHERE kind = 'personal' AND revoked_at IS NULL AND expires_at > ? AND expires_at < ?", [$ts($now), $ts($now->modify('+2 days'))]);
        $expired = $n("SELECT COUNT(*) FROM mcp_tokens WHERE kind = 'personal' AND revoked_at IS NULL AND expires_at <= ? AND expires_at > ?", [$ts($now), $ts($now->modify('-7 days'))]);
        if ($soon > 0) {
            $out[] = ['level' => 'info', 'text' => $soon . ' persönliche(s) MCP-Token laufen in weniger als 2 Tagen ab. Neu erzeugen, falls der Zugang weiter gebraucht wird.', 'link' => '/admin/mcp-plattform'];
        }
        if ($expired > 0) {
            $out[] = ['level' => 'info', 'text' => $expired . ' persönliche(s) MCP-Token sind in den letzten 7 Tagen abgelaufen.', 'link' => '/admin/mcp-plattform'];
        }
        // Besitzer ohne passende Rolle: Token wirkungslos
        $q = $this->pdo->prepare("SELECT DISTINCT owner_oid, scopes FROM mcp_tokens WHERE kind IN ('personal','access') AND revoked_at IS NULL AND expires_at > ?");
        $q->execute([$ts($now)]);
        $rows = $q->fetchAll();
        $tokens = new Tokens($this->pdo, $this->now);
        $lost = 0;
        foreach ($rows as $r) {
            $sc = explode(' ', (string) $r['scopes']);
            if (array_diff($sc, $tokens->ownerScopes(['oid' => (string) $r['owner_oid'], 'scopes' => $sc])) !== []) {
                $lost++;
            }
        }
        if ($lost > 0) {
            $out[] = ['level' => 'warn', 'text' => $lost . ' aktive(s) MCP-Token haben Rechte, für die dem Besitzer die App-Rolle fehlt (wirkungslos). Rolle in Entra prüfen oder Token widerrufen.', 'link' => '/admin/mcp-plattform'];
        }
        $eng = (int) $this->pdo->query("SELECT COUNT(*) FROM mcp_clients WHERE enabled = 1 AND engineering_approved = 1")->fetchColumn();
        $grantOn = (int) $this->pdo->query("SELECT COUNT(*) FROM mcp_tool_grants WHERE enabled = 1 AND tool IN ('engineering_start','engineering_overview')")->fetchColumn();
        if ($eng > 0 && $grantOn === 0) {
            $out[] = ['level' => 'warn', 'text' => $eng . ' OAuth-Client(s) sind für Engineering freigegeben, aber die Engineering-Werkzeuge sind ausgeschaltet.', 'link' => '/admin/mcp-plattform#werkzeuge'];
        }
        if ($grantOn > 0) {
            foreach ($this->engineering() as $c) {
                if ($c['state'] !== 'READY' && $c['id'] === 'eng.runtime') {
                    $out[] = ['level' => 'warn', 'text' => 'Engineering ist freigeschaltet, aber: ' . $c['detail'] . '. ' . $c['action'], 'link' => '/admin/verbindungen'];
                }
            }
            $fail = $n("SELECT COUNT(*) FROM eng_runs WHERE state = 'failed' AND updated_at > ?", [$ts($now->modify('-7 days'))]);
            if ($fail > 0) {
                $out[] = ['level' => 'warn', 'text' => $fail . ' Engineering-Auftrag/-Aufträge der letzten 7 Tage sind fehlgeschlagen.', 'link' => '/admin/freigaben'];
            }
        }
        // Zählt erst ab dem letzten „Cockpit zurücksetzen“ (Quittierung), höchstens 24 Stunden zurück; nichts wird gelöscht.
        $since = $ts($now->modify('-1 day'));
        $rs = $this->pdo->query("SELECT MAX(at_utc) FROM audit_events WHERE type = 'cockpit.reset' AND outcome = 'success'")->fetchColumn();
        if (is_string($rs) && $rs > $since) {
            $since = $rs;
        }
        $denied = $n("SELECT COUNT(*) FROM audit_events WHERE type = 'mcp.call' AND outcome = 'denied' AND at_utc > ?", [$since]);
        if ($denied >= 20) {
            $out[] = ['level' => 'warn', 'text' => $denied . ' abgelehnte MCP-Aufrufe in 24 Stunden (Scope/Freigabe/Anmeldung). Zugang des betroffenen Clients mit der Verbindungsdiagnose prüfen.', 'link' => '/admin/mcp-plattform'];
        }
        return $out;
    }

    /**
     * Übersicht je OAuth-Client für die Verwaltung: Status, gewährte/fehlende Scopes, Werkzeuge, letzte Nutzung, Ablauf, Engineering-Freigabe, Neuautorisierung.
     * Enthält keine Token-Werte. @param \Closure(string):bool $granted @return list<array<string,mixed>>
     */
    public function clients(\Closure $granted): array
    {
        $now = $this->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $out = [];
        $rows = $this->pdo->query('SELECT client_id, name, redirect_uris, source, enabled, created_at, engineering_approved, admin_scopes FROM mcp_clients ORDER BY created_at DESC LIMIT 50')->fetchAll();
        $tk = $this->pdo->prepare("SELECT kind, scopes, expires_at, last_used_at FROM mcp_tokens WHERE client_id = ? AND revoked_at IS NULL AND expires_at > ? AND kind IN ('access','refresh')");
        foreach ($rows as $c) {
            $tk->execute([$c['client_id'], $now]);
            $granted_ = [];
            $connected = false;
            $last = null;
            $expires = null;
            foreach ($tk->fetchAll() as $t) {
                $granted_ = array_merge($granted_, explode(' ', (string) $t['scopes']));
                $connected = $connected || $t['kind'] === 'refresh';
                $last = $t['last_used_at'] !== null && ($last === null || $t['last_used_at'] > $last) ? $t['last_used_at'] : $last;
                $expires = $expires === null || $t['expires_at'] > $expires ? $t['expires_at'] : $expires;
            }
            $granted_ = array_values(array_unique($granted_));
            sort($granted_);
            $approved = OAuthServer::approvedScopes($c) !== [];
            $wanted = array_values(array_unique(array_merge(Tokens::oauthScopes(), OAuthServer::approvedScopes($c))));
            $missing = $connected ? array_values(array_diff($wanted, $granted_)) : [];
            $tools = array_values(array_filter(array_keys(McpServer::catalog()), static fn(string $t) => Profiles::toolAllowed($t, McpServer::catalog()[$t][2], $granted_)));
            $enabled = array_values(array_filter($tools, $granted));
            $c['connected'] = $connected;
            $c['grantedScopes'] = $granted_;
            $c['missingScopes'] = $missing;
            $c['toolsGranted'] = count($enabled);
            $c['toolsPossible'] = count($tools);
            $c['toolsEffective'] = (int) $c['enabled'] === 1 ? count($enabled) : 0;
            $c['lastUsed'] = $last;
            $c['expires'] = $expires;
            $c['reauth'] = $connected && (int) $c['enabled'] === 1 && array_intersect($missing, Profiles::CLIENT_APPROVED) !== [];
            $out[] = $c;
        }
        return $out;
    }
}
