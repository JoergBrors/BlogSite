<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

use BlogSite\{ArticleRepository, Db, Env};
use BlogSite\Auth\Session;

/** HTTP-Anbindung des MCP-Endpunkts und der OAuth-Endpunkte (ADR-CONNECT-010/011); wird von ProtectedRoutes eingebunden. */
trait McpRoutes
{
    private function mcpBase(): string
    {
        return rtrim((string) Env::get('APP_URL', ''), '/');
    }

    /** Authorization-Header robust lesen: Auf Shared-Hosting (CGI/FPM) fehlt er oft in HTTP_AUTHORIZATION (ADR-CONNECT-010). */
    private function authorizationHeader(): string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) {
            if (!empty($_SERVER[$k]) && is_string($_SERVER[$k])) {
                return $_SERVER[$k];
            }
        }
        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $v) {
                if (strcasecmp((string) $name, 'Authorization') === 0 && is_string($v)) {
                    return $v;
                }
            }
        }
        return '';
    }

    private function mcpJson(int $status, ?array $body, array $headers = []): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        foreach ($headers as $h) {
            header($h);
        }
        http_response_code($status); // nach den Headern: PHP setzt bei WWW-Authenticate sonst selbst 401
        if ($body !== null) {
            echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
    }

    private function mcpTokens(): Tokens
    {
        return new Tokens(Db::pdo(), $this->clock());
    }

    private function mcpOAuth(): OAuthServer
    {
        $hosts = array_values(array_filter(array_map('trim', explode(',', (string) Env::get('MCP_REDIRECT_HOSTS', '')))));
        return new OAuthServer(Db::pdo(), $this->clock(), $this->mcpTokens(), $this->mcpBase(), $hosts ?: ['claude.ai', 'claude.com', 'chatgpt.com', 'chat.openai.com', 'grok.com']);
    }

    /** @return ?array{id:int,queue:?\BlogSite\Azure\QueueClient,name:?string,component:?string} */
    private function mcpGroup(): ?array
    {
        $r = Db::pdo()->query("SELECT a.*, g.id AS group_id, g.mcp_component, q.queue_name FROM processing_groups g JOIN azure_connections a ON a.id = g.azure_id LEFT JOIN queues q ON q.group_id = g.id AND q.purpose = 'jobs' WHERE g.mcp_enabled = 1 ORDER BY g.id LIMIT 1")->fetch();
        if (!$r || !$r['queue_name']) {
            return null;
        }
        return ['id' => (int) $r['group_id'], 'queue' => \BlogSite\Azure\QueueFactory::sender($r), 'name' => (string) $r['queue_name'], 'component' => $r['mcp_component']];
    }

    /** Opportunistisches Wiederholen fälliger Sendungen (kein Cron). */
    private function mcpRetry(): void
    {
        try {
            $pdo = Db::pdo();
            (new Jobs($pdo, $this->clock()))->retryDue(function (int $gid) use ($pdo): array {
                $st = $pdo->prepare("SELECT a.*, q.queue_name FROM processing_groups g JOIN azure_connections a ON a.id = g.azure_id JOIN queues q ON q.group_id = g.id AND q.purpose = 'jobs' WHERE g.id = ?");
                $st->execute([$gid]);
                $r = $st->fetch();
                return $r ? [\BlogSite\Azure\QueueFactory::sender($r), (string) $r['queue_name']] : [null, null];
            });
        } catch (\Throwable $e) {
            error_log('BlogSite mcp retry: ' . $e::class);
        }
    }

    private function mcpGranted(): \Closure
    {
        $pdo = Db::pdo();
        $rows = [];
        foreach ($pdo->query('SELECT tool, enabled FROM mcp_tool_grants')->fetchAll() as $r) {
            $rows[$r['tool']] = (int) $r['enabled'] === 1;
        }
        return static fn(string $t): bool => $rows[$t] ?? (McpServer::catalog()[$t][3] ?? false);
    }

    /** @return list<string> Bereiche der MCP-Plattform (URL-Parameter tab) */
    private function mcpTabs(): array
    {
        return ['uebersicht', 'clients', 'berechtigungen', 'diagnose', 'sicherheit', 'tokens'];
    }

    private function mcpEndpoint(string $method): void
    {
        $base = $this->mcpBase();
        $challenge = 'WWW-Authenticate: Bearer resource_metadata="' . $base . '/.well-known/oauth-protected-resource/mcp"';
        if ($method !== 'POST') {
            $this->mcpJson(405, ['error' => 'method_not_allowed'], ['Allow: POST']); // kein SSE, kein Dauerprozess
            return;
        }
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if (is_string($origin) && $origin !== $base && !preg_match('#^https://(claude\.ai|www\.claude\.ai|chatgpt\.com)$#', $origin)) {
            $this->mcpJson(403, ['error' => 'origin_not_allowed']); // DNS-Rebinding-Schutz
            return;
        }
        if (!$this->limiter()->allow('mcp-anon', $this->limiter()->subject(), 300, 60)) {
            $this->mcpJson(429, ['error' => 'rate_limited']);
            return;
        }
        $h = $this->authorizationHeader();
        $auth = preg_match('/^Bearer (\S{20,200})$/', $h, $m) === 1 ? $this->mcpTokens()->authenticate($m[1]) : null;
        if ($auth === null) {
            $this->audit()->log('mcp.auth', 'denied', null, null, $h === '' ? 'no_authorization_header' : (preg_match('/^Bearer /', $h) === 1 ? 'invalid_token' : 'bad_scheme'));
            $this->mcpJson(401, ['error' => 'unauthorized'], [$challenge]);
            return;
        }
        $scopes = $this->mcpTokens()->ownerScopes($auth); // Rollenentzug beim Besitzer macht das Token wirkungslos
        if ($scopes === []) {
            $this->audit()->log('mcp.auth', 'denied', $auth['oid'], null, 'owner_role_revoked');
            $this->mcpJson(401, ['error' => 'unauthorized'], [$challenge]);
            return;
        }
        $auth['token_scopes'] = $auth['scopes']; // erteilt (für die Diagnose); wirksam sind nur die rollengeprüften
        $auth['scopes'] = $scopes;
        if (!$this->limiter()->allow('mcp', 'tok' . $auth['id'], 120, 60)) {
            $this->mcpJson(429, ['error' => 'rate_limited']);
            return;
        }
        $ver = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
        if (is_string($ver) && !in_array($ver, McpServer::VERSIONS, true)) {
            $this->mcpJson(400, ['error' => 'unsupported_protocol_version']);
            return;
        }
        $body = (string) file_get_contents('php://input', false, null, 0, McpServer::MAX_BODY + 1);
        $pdo = Db::pdo();
        $srv = new McpServer(new ArticleRepository($pdo), new Jobs($pdo, $this->clock()), $this->mcpGranted(), fn() => $this->mcpGroup(), new McpMedia($pdo), new ResearchTools($pdo, $this->clock()), fn(string $t, string $o, ?string $a, ?string $obj, ?string $d) => $this->audit()->log($t, $o, $a, $obj, $d));
        ob_start(); // verirrte Meldungen (Hinweise/Warnungen) dürfen die JSON-Antwort nie verfälschen
        [$status, $out] = $srv->handle($body, $auth);
        ob_end_clean();
        $req = json_decode($body, true);
        $tool = is_array($req) && ($req['method'] ?? '') === 'tools/call' && is_string($req['params']['name'] ?? null) ? $req['params']['name'] : (is_array($req) && is_string($req['method'] ?? null) ? $req['method'] : '?');
        $this->audit()->log('mcp.call', $status < 400 && !isset($out['error']) && empty($out['result']['isError']) ? 'success' : 'denied', $auth['oid'], substr((string) preg_replace('/[^a-z0-9_\/.]/i', '', $tool), 0, 40), isset($out['error']['message']) ? substr((string) $out['error']['message'], 0, 160) : (!empty($out['result']['isError']) ? substr((string) ($out['result']['content'][0]['text'] ?? ''), 0, 160) : null)); // nie Inhalte; nur die Fehlermeldung des Servers
        $need = is_array($out) ? ($out['error']['data']['required_scope'] ?? null) : null;
        if (is_string($need) && $need !== '*' && $status < 400) {
            // Fehlender Scope: standardkonform 403 mit benötigtem Scope und Metadaten-Verweis, damit der Client gezielt neu autorisieren kann.
            $need = implode(' ', array_values(array_unique(array_merge($auth['scopes'], [$need]))));
            $this->mcpJson(403, $out, ['WWW-Authenticate: Bearer error="insufficient_scope", scope="' . $need . '", resource_metadata="' . $base . '/.well-known/oauth-protected-resource/mcp"']);
            $this->mcpRetry();
            return;
        }
        $this->mcpJson($status, $out);
        $this->mcpRetry();
    }

    private function mcpWellKnown(string $which): void
    {
        $o = $this->mcpOAuth();
        header('Access-Control-Allow-Origin: *'); // öffentliche Metadaten
        $this->mcpJson(200, $which === 'resource' ? $o->protectedResourceMetadata() : $o->authorizationServerMetadata());
    }

    private function oauthError(\BlogSite\Mcp\OAuthException $e, int $status = 400): void
    {
        $this->mcpJson($e->error === 'invalid_client' ? 401 : $status, ['error' => $e->error, 'error_description' => $e->getMessage()]);
    }

    private function oauthToken(): void
    {
        if (!$this->limiter()->allow('oauth-token', $this->limiter()->subject(), 60, 60)) {
            $this->mcpJson(429, ['error' => 'rate_limited']);
            return;
        }
        try {
            $out = $this->mcpOAuth()->token($_POST);
            $this->audit()->log('mcp.oauth.token', 'success', null, (string) ($_POST['grant_type'] ?? ''));
            $this->mcpJson(200, $out, ['Pragma: no-cache']);
        } catch (OAuthException $e) {
            $this->audit()->log('mcp.oauth.token', 'denied', null, null, $e->error);
            $this->oauthError($e);
        }
    }

    private function oauthRegister(): void
    {
        if (!$this->limiter()->allow('oauth-register', $this->limiter()->subject(), 10, 3600)) {
            $this->mcpJson(429, ['error' => 'rate_limited']);
            return;
        }
        $in = json_decode((string) file_get_contents('php://input', false, null, 0, 8192), true);
        try {
            $out = $this->mcpOAuth()->register(is_array($in) ? $in : []);
            $this->audit()->log('mcp.oauth.register', 'success', null, substr((string) $out['client_id'], 0, 20));
            $this->mcpJson(201, $out);
        } catch (OAuthException $e) {
            $this->audit()->log('mcp.oauth.register', 'denied', null, $e->error === 'invalid_redirect_uri' ? substr(preg_replace('/[^a-z0-9.“„ ()_\-]/iu', '', $e->getMessage()) ?? '', 0, 120) : null, $e->error);
            $this->oauthError($e);
        }
    }

    private function oauthRevoke(): void
    {
        $cid = is_string($_POST['client_id'] ?? null) ? $_POST['client_id'] : '';
        if (is_string($_POST['token'] ?? null) && $cid !== '' && $this->limiter()->allow('oauth-revoke', $this->limiter()->subject(), 30, 60)) {
            $this->mcpTokens()->revokePlain($_POST['token'], $cid);
        }
        $this->mcpJson(200, []); // RFC 7009: immer 200
    }

    private function oauthAuthorize(string $method): void
    {
        $this->session();
        $o = $this->mcpOAuth();
        $q = $method === 'POST' ? $_POST : $_GET;
        try {
            $v = $o->validateAuthorize($q);
        } catch (OAuthException $e) {
            if (!$e->redirectable) {
                $this->plain(400, 'Die Anmeldeanfrage ist ungültig (' . $e->getMessage() . ').');
                return;
            }
            $this->plain(400, 'Die Anmeldeanfrage ist ungültig: ' . $e->error);
            return;
        }
        $id = Session::identity();
        if (!$id) {
            $_SESSION['oauth_return'] = '/oauth/authorize?' . http_build_query(array_intersect_key($_GET, array_flip(['response_type', 'client_id', 'redirect_uri', 'state', 'scope', 'code_challenge', 'code_challenge_method', 'resource'])));
            $this->redirect('/auth/login');
            return;
        }
        $allowed = array_values(array_filter($v['scopes'], static fn($s) => !in_array($s, Profiles::PERSONAL_ONLY, true) && Profiles::identityMay($id, $s))); // engineering:propose nur mit Rolle (workload.manage); die Clientfreigabe prüft validateAuthorize
        $offer = array_values(array_filter($v['offerable'], static fn($s) => Profiles::identityMay($id, $s))); // nur, was die Rolle des Benutzers hergibt
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null) || !$this->limiter()->allow('oauth-consent', $id->oid, 20, 60)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            $sep = str_contains($v['redirect'], '?') ? '&' : '?';
            // ausdrückliches Opt-in je Scope für einen freigegebenen, aber nicht angeforderten Scope (nie pauschal für alle)
            $extra = [];
            if (in_array('engineering:propose', $offer, true) && ($_POST['extra_engineering'] ?? '') === '1') {
                $extra[] = 'engineering:propose';
            }
            foreach (array_filter((array) ($_POST['extra_admin'] ?? []), 'is_string') as $s) {
                if (in_array($s, $offer, true) && in_array($s, Profiles::ADMIN_CLIENT_SCOPES, true)) {
                    $extra[] = $s;
                }
            }
            $viaOffer = $extra !== [];
            if ($viaOffer) {
                $allowed = array_values(array_unique(array_merge($allowed, $extra)));
            }
            $needsConfirm = !$viaOffer && array_intersect($allowed, Profiles::PRIVILEGED) !== []; // erhöhte Rechte nur mit ausdrücklicher Bestätigung (das Opt-in gilt als solche)
            if (($_POST['decision'] ?? '') !== 'allow' || !$allowed || ($needsConfirm && ($_POST['confirm_privileged'] ?? '') !== '1')) {
                $to = $v['redirect'] . $sep . http_build_query(['error' => 'access_denied'] + ($v['state'] !== '' ? ['state' => $v['state']] : []));
            } else {
                $code = $o->issueCode($v, $id->oid, $allowed);
                $this->audit()->log('mcp.oauth.consent', 'success', $id->oid, substr((string) $v['client']['client_id'], 0, 20), implode(' ', $allowed));
                $to = $v['redirect'] . $sep . http_build_query(['code' => $code] + ($v['state'] !== '' ? ['state' => $v['state']] : []));
            }
            // Eine Weiterleitung per Formular würde die CSP (form-action 'self') blockieren: Seite mit Link statt 303.
            $this->render('mcp-consent', 'Zustimmung', ['identity' => $id, 'csrf' => Session::csrfToken(), 'step' => 'done', 'client' => $v['client'], 'scopes' => $allowed, 'target' => $to, 'denied' => !str_contains($to, 'code=')]);
            return;
        }
        $this->render('mcp-consent', 'Zugriff erlauben?', ['identity' => $id, 'csrf' => Session::csrfToken(), 'step' => 'ask', 'client' => $v['client'], 'scopes' => $allowed, 'privileged' => array_values(array_intersect($allowed, Profiles::PRIVILEGED)), 'offer' => $offer, 'asked' => $v['scopes'], 'query' => array_intersect_key($q, array_flip(['response_type', 'client_id', 'redirect_uri', 'state', 'scope', 'code_challenge', 'code_challenge_method', 'resource']))]);
    }

    /** Verwaltung: eigene Tokens für alle Angemeldeten, Clients/Freigaben/Gruppen/Aufträge für mcp.manage. */
    private function mcpAdmin(string $verb, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('personal.area')) {
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pdo = Db::pdo();
        $tokens = $this->mcpTokens();
        $manage = $id->can('mcp.manage');
        $jobs = new Jobs($pdo, $this->clock());
        $fresh = null;
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('connect-admin', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            $p = static fn(string $k): string => trim((string) ($_POST[$k] ?? ''));
            try {
                if ($verb === 'token') {
                    $sc = array_values(array_filter((array) ($_POST['scope'] ?? []), 'is_string'));
                    if ($p('profile') !== '') {
                        $prof = Profiles::get($p('profile'));
                        if ($prof === null || $prof['scopes'] === [] || !in_array('personal', $prof['auth'], true)) {
                            throw new \InvalidArgumentException('Dieses Profil ist für persönliche Tokens nicht verfügbar.');
                        }
                        $sc = $prof['scopes']; // dieselbe Registry wie Setup und OAuth-Zustimmung
                    }
                    foreach ($sc as $s) {
                        if (!Profiles::identityMay($id, $s)) {
                            throw new \InvalidArgumentException('Für diesen Scope fehlt dir die Rolle.');
                        }
                    }
                    $fresh = $tokens->createPersonal($id->oid, $sc, $p('label'), (int) $p('days') ?: 30);
                    $this->audit()->log('mcp.token.create', 'success', $id->oid, (string) $fresh['id']);
                    $_SESSION['flash'] = ['message' => 'Token erstellt. Es wird nur jetzt angezeigt – kopiere es sofort.', 'ok' => true, 'token' => $fresh['token']];
                } elseif ($verb === 'token-widerruf') {
                    $ok = $tokens->revoke((int) $p('id'), $manage ? null : $id->oid);
                    $this->audit()->log('mcp.token.revoke', $ok ? 'success' : 'denied', $id->oid, $p('id'));
                    $_SESSION['flash'] = ['message' => $ok ? 'Token widerrufen.' : 'Token nicht gefunden.', 'ok' => $ok];
                } elseif ($manage && $verb === 'token-client-widerruf') {
                    $cid = $p('client');
                    if ($p('confirm') !== '1' || $cid === '') {
                        $_SESSION['flash'] = ['message' => 'Bitte den Sammelwiderruf ausdrücklich bestätigen.', 'ok' => false];
                    } else {
                        $n = $tokens->revokeActiveOfClient($cid);
                        $this->audit()->log('mcp.token.revoke_client', 'success', $id->oid, substr($cid, 0, 20), (string) $n);
                        $_SESSION['flash'] = ['message' => $n . ' Zugänge des Clients widerrufen. Der Client bleibt aktiv und muss die Verbindung neu autorisieren.', 'ok' => true];
                    }
                } elseif ($manage && $verb === 'token-client-bereinigen') {
                    $cid = $p('client');
                    $days = (int) $p('days');
                    if ($p('confirm') !== '1' || $cid === '' || !in_array($days, Tokens::PURGE_DAYS, true)) {
                        $_SESSION['flash'] = ['message' => 'Bitte Frist wählen und die Bereinigung ausdrücklich bestätigen.', 'ok' => false];
                    } else {
                        $n = $tokens->purgeClient($cid, $days);
                        $this->audit()->log('mcp.token.purge_client', 'success', $id->oid, substr($cid, 0, 20), $n . ' älter als ' . $days . ' Tage');
                        $_SESSION['flash'] = ['message' => $n . ' abgelaufene oder widerrufene Zugänge gelöscht (älter als ' . $days . ' Tage). Aktive Zugänge blieben unberührt.', 'ok' => true];
                    }
                } elseif ($manage && $verb === 'client') {
                    $uris = array_values(array_filter(array_map('trim', preg_split('/\R/', $p('uris')) ?: [])));
                    $cid = $this->mcpOAuth()->addClient($p('name'), $uris, 'admin');
                    $this->audit()->log('mcp.client.add', 'success', $id->oid, substr($cid, 0, 20));
                    $_SESSION['flash'] = ['message' => 'Client angelegt: ' . $cid, 'ok' => true];
                } elseif ($manage && $verb === 'client-aus') {
                    $pdo->prepare('UPDATE mcp_clients SET enabled = ? WHERE client_id = ?')->execute([$p('on') === '1' ? 1 : 0, $p('client')]);
                    if ($p('on') !== '1') {
                        $tokens->revokeClient($p('client')); // bereits ausgestellte Tokens sofort widerrufen
                    }
                    $_SESSION['flash'] = ['message' => 'Client geändert.', 'ok' => true];
                } elseif ($manage && $verb === 'werkzeug' && isset(McpServer::catalog()[$p('tool')])) {
                    $pdo->prepare('INSERT INTO mcp_tool_grants (tool, enabled) VALUES (?,?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)')->execute([$p('tool'), $p('on') === '1' ? 1 : 0]);
                    $this->audit()->log('mcp.tool.grant', 'success', $id->oid, $p('tool'), $p('on'));
                    $_SESSION['flash'] = ['message' => 'Werkzeugfreigabe geändert.', 'ok' => true];
                } elseif ($manage && $verb === 'werkzeuggruppe' && in_array($p('group'), Profiles::groups(), true)) {
                    $on = $p('on') === '1';
                    $names = Profiles::toolsInGroup($p('group'));
                    $priv = array_filter($names, static fn(string $n) => in_array(McpServer::catalog()[$n][2], Profiles::PRIVILEGED, true));
                    if ($on && $priv && $p('confirm') !== '1') {
                        throw new \InvalidArgumentException('Diese Gruppe enthält Werkzeuge mit erhöhten Rechten. Bitte ausdrücklich bestätigen. Es wurde nichts geändert.');
                    }
                    foreach ($names as $n) {
                        $pdo->prepare('INSERT INTO mcp_tool_grants (tool, enabled) VALUES (?,?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)')->execute([$n, $on ? 1 : 0]);
                    }
                    $this->audit()->log('mcp.tool.group', 'success', $id->oid, substr($p('group'), 0, 30), ($on ? 'on ' : 'off ') . count($names));
                    $_SESSION['flash'] = ['message' => 'Gruppe „' . $p('group') . '“ ' . ($on ? 'eingeschaltet' : 'ausgeschaltet') . ' (' . count($names) . ' Werkzeuge).', 'ok' => true];
                } elseif ($manage && $verb === 'client-engineering') {
                    if (!$id->can('workload.manage')) {
                        throw new \InvalidArgumentException('Die Engineering-Freigabe eines Clients braucht die Berechtigung workload.manage (Administrator oder Workload Administrator).');
                    }
                    $on = $p('on') === '1';
                    $ok = $this->mcpOAuth()->setEngineeringApproval($p('client'), $on, $id->oid);
                    $this->audit()->log('mcp.client.engineering', $ok ? 'success' : 'denied', $id->oid, substr($p('client'), 0, 20), $on ? 'approved' : 'revoked');
                    $_SESSION['flash'] = ['message' => $ok ? ($on ? 'Engineering für den Client freigegeben. Er muss die Verbindung neu autorisieren.' : 'Engineering-Freigabe entzogen; betroffene Tokens sind widerrufen.') : 'Client nicht gefunden.', 'ok' => $ok] + ($ok && $on ? ['action' => ['label' => 'Einrichtung öffnen', 'href' => '/admin/mcp-plattform/einrichtung']] : []);
                } elseif ($manage && $verb === 'client-admin-scopes') {
                    if (!$id->can('workload.manage')) {
                        throw new \InvalidArgumentException('Die Freigabe administrativer Scopes braucht die Berechtigung workload.manage (Administrator oder Workload Administrator).');
                    }
                    $picked = array_values(array_filter((array) ($_POST['admin_scope'] ?? []), 'is_string'));
                    $ok = $this->mcpOAuth()->setAdminScopes($p('client'), $picked, $id->oid);
                    $this->audit()->log('mcp.client.admin_scopes', $ok ? 'success' : 'denied', $id->oid, substr($p('client'), 0, 20), implode(' ', array_values(array_intersect(Profiles::ADMIN_CLIENT_SCOPES, $picked))) ?: 'none');
                    $_SESSION['flash'] = ['message' => $ok ? 'Administrative Scopes des Clients gespeichert. Entzogene Scopes sind sofort widerrufen; neue muss der Benutzer bei der nächsten Autorisierung ausdrücklich erteilen.' : 'Client nicht gefunden.', 'ok' => $ok];
                } elseif ($manage && $verb === 'client-neu') {
                    $tokens->revokeClient($p('client')); // erzwingt Neuautorisierung; Client bleibt aktiv
                    $this->audit()->log('mcp.client.reauth', 'success', $id->oid, substr($p('client'), 0, 20));
                    $_SESSION['flash'] = ['message' => 'Alle Zugriffe des Clients widerrufen. Er muss sich neu verbinden und die Zustimmung erneut erteilen.', 'ok' => true];
                } elseif ($manage && $verb === 'einrichtung') {
                    $ps = new ProfileSetup($pdo, $this->clock());
                    $audit = fn(string $t, string $o, ?string $a, ?string $obj, ?string $d) => $this->audit()->log($t, $o, $a, $obj, $d);
                    if ($p('act') === 'rollback') {
                        $n = $ps->rollback($id->oid, $audit);
                        $_SESSION['flash'] = ['message' => $n > 0 ? $n . ' Werkzeugfreigabe(n) der letzten Einrichtung zurückgesetzt.' : 'Es gibt nichts zurückzusetzen.', 'ok' => true];
                    } elseif ($p('act') === 'dismiss') {
                        $ps->dismiss($id->oid);
                        $_SESSION['flash'] = ['message' => 'Hinweis ausgeblendet. Es wurde nichts geändert; die Einrichtung bleibt jederzeit unter MCP-Plattform → Einrichtung erreichbar.', 'ok' => true];
                    } else {
                        $r = $ps->apply($p('profile'), $p('confirm') === '1', $id->oid, $audit);
                        $_SESSION['flash'] = ['message' => 'Profil angewendet (' . $r['changed'] . ' Werkzeugfreigaben geändert). Tokens und Clients wurden nicht verändert.', 'ok' => true];
                    }
                    $this->redirect('/admin/mcp-plattform/einrichtung');
                    return;
                } elseif ($manage && $verb === 'gruppe') {
                    $comp = $p('component');
                    if ($comp !== '' && preg_match('/^[a-z0-9][a-z0-9-]{1,27}$/', $comp) !== 1) {
                        throw new \InvalidArgumentException('Komponentenkennung ungültig.');
                    }
                    if ($p('group') !== '' && $comp === '') {
                        throw new \InvalidArgumentException('Bitte eine Komponente (Kennung) eintragen. Ohne Komponente würde die Runtime jeden Auftrag mit „unknown_component“ abbrechen. Es wurde nichts geändert.');
                    }
                    if ($comp !== '' && $p('group') !== '') {
                        $ex = $pdo->prepare('SELECT 1 FROM workloads WHERE workload_key = ? AND archived_at IS NULL');
                        $ex->execute([$comp]);
                        if (!$ex->fetchColumn()) {
                            throw new \InvalidArgumentException('Die Komponente „' . $comp . '“ gibt es nicht (oder sie ist archiviert). Es wurde nichts geändert.');
                        }
                    }
                    $pdo->exec('UPDATE processing_groups SET mcp_enabled = 0');
                    if ($p('group') !== '') {
                        $pdo->prepare('UPDATE processing_groups SET mcp_enabled = 1, mcp_component = ?, mcp_plain = ? WHERE id = ?')->execute([$comp !== '' ? $comp : null, $p('encrypt') === '1' ? 0 : 1, (int) $p('group')]);
                    }
                    $_SESSION['flash'] = ['message' => 'Gruppe für MCP-Aufträge gesetzt.', 'ok' => true];
                } elseif ($manage && $verb === 'job') {
                    if ($p('act') === 'retry') {
                        $jobs->retryAsNew($p('job'), $id->oid);
                    } else {
                        $p('act') === 'cancel' ? $jobs->cancel($p('job')) : $jobs->resend($p('job'));
                    }
                    $this->mcpRetry();
                    $_SESSION['flash'] = ['message' => $p('act') === 'retry' ? 'Neuer Auftrag mit derselben Eingabe angelegt und gesendet.' : 'Auftrag aktualisiert.', 'ok' => true];
                }
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            $keep = array_filter(array_intersect_key($_POST, array_flip(['tab', 'page', 'kind', 'status', 'q', 'client'])), 'is_string');
            if ($verb === 'token') {
                $keep['tab'] = 'tokens'; // das neue Token wird im Bereich Zugänge angezeigt
            }
            if (!in_array($keep['tab'] ?? '', $this->mcpTabs(), true)) {
                $keep = [];
            } elseif ($keep['tab'] !== 'tokens') {
                $keep = ['tab' => $keep['tab']];
            }
            $this->redirect('/admin/mcp-plattform' . ($keep !== [] ? '?' . http_build_query($keep) : '')); // Bereich und Filter bleiben nach Aktionen erhalten
            return;
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        if ($verb === 'client-einrichten') {
            if (!$manage) {
                $this->plain(403, 'Dafür fehlt dir eine Rolle.');
                return;
            }
            $step = max(1, min(4, (int) ($_GET['schritt'] ?? 1)));
            $kind = ClientGuide::kind(is_string($_GET['client'] ?? null) ? $_GET['client'] : '');
            $prof = ClientGuide::profile(is_string($_GET['profile'] ?? null) ? $_GET['profile'] : '');
            $plan = null;
            $checks = [];
            if ($step >= 3) {
                $ps = new ProfileSetup($pdo, $this->clock());
                $plan = $ps->plan($prof, $this->mcpBase());
                $checks = (new Diagnostics($pdo, $this->clock(), $this->mcpBase()))->system($prof, $this->mcpGranted());
            }
            $this->render('mcp-client-einrichten', 'Client verbinden', ['identity' => $id, 'step' => $step, 'kind' => $kind, 'kinds' => ClientGuide::kinds(), 'profile' => $prof, 'profiles' => array_intersect_key(Profiles::all(), array_flip(ClientGuide::PROFILES)), 'plan' => $plan, 'checks' => $checks, 'endpoints' => ClientGuide::endpoints($this->mcpBase()), 'canEngineering' => $id->can('workload.manage')]);
            return;
        }
        if ($verb === 'einrichtung') {
            if (!$manage) {
                $this->plain(403, 'Dafür fehlt dir eine Rolle.');
                return;
            }
            $ps = new ProfileSetup($pdo, $this->clock());
            $sel = is_string($_GET['profile'] ?? null) && Profiles::get($_GET['profile']) !== null ? $_GET['profile'] : ($ps->current()['profile'] ?? 'research_reader');
            $diag = new Diagnostics($pdo, $this->clock(), $this->mcpBase());
            $this->render('mcp-einrichtung', 'MCP einrichten', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'action' => $flash['action'] ?? null,
                'profiles' => array_filter(Profiles::all(), static fn($x) => !empty($x['setup'])), 'selected' => $sel, 'plan' => $ps->plan($sel, $this->mcpBase()), 'checks' => $diag->system($sel, $ps->granted()), 'current' => $ps->current(), 'base' => $this->mcpBase(), 'canEngineering' => $id->can('workload.manage')]);
            return;
        }
        $grants = $this->mcpGranted();
        $tab = is_string($_GET['tab'] ?? null) && in_array($_GET['tab'], $manage ? $this->mcpTabs() : ['uebersicht', 'tokens'], true) ? $_GET['tab'] : 'uebersicht';
        $str = static fn(string $k, int $n = 60): string => is_string($_GET[$k] ?? null) ? substr(trim($_GET[$k]), 0, $n) : '';
        $tf = ['kind' => $str('kind', 10), 'status' => $str('status', 10), 'q' => $str('q'), 'client' => $str('client', 64)];
        $per = 25;
        $pg = max(1, min(10000, (int) ($_GET['page'] ?? 1)));
        $tp = $tab === 'tokens' ? $tokens->page($manage ? null : $id->oid, $tf, $per, ($pg - 1) * $per) : ['rows' => [], 'total' => 0]; // Token-Historie nur im eigenen Bereich laden
        $clientPanel = null;
        if ($manage && $tab === 'tokens' && $tf['client'] !== '') { // Sammelaktionen nur für einen gewählten Client
            $cn = $pdo->prepare('SELECT name FROM mcp_clients WHERE client_id = ?');
            $cn->execute([$tf['client']]);
            $nm = $cn->fetchColumn();
            $clientPanel = ['id' => $tf['client'], 'name' => $nm !== false ? (string) $nm : null, 'counts' => $tokens->clientCounts($tf['client']), 'purgeable' => array_combine(Tokens::PURGE_DAYS, array_map(fn(int $d) => $tokens->purgeableCount($tf['client'], $d), Tokens::PURGE_DAYS))];
        }
        $diag = new Diagnostics($pdo, $this->clock(), $this->mcpBase());
        $clients = $manage && in_array($tab, ['uebersicht', 'clients', 'berechtigungen', 'diagnose'], true) ? $diag->clients($grants) : [];
        $checks = $manage && $tab === 'diagnose' ? $diag->system('research_engineer', $grants) : [];
        $runtime = null;
        if ($manage && $tab === 'uebersicht') {
            foreach ($diag->engineering() as $rc) {
                if ($rc['id'] === 'eng.runtime') {
                    $runtime = $rc;
                }
            }
        }
        $this->render('mcp-plattform', 'MCP-Plattform', ['components' => Db::pdo()->query('SELECT workload_key, name FROM workloads WHERE archived_at IS NULL ORDER BY name')->fetchAll(), 'identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'action' => $flash['action'] ?? null, 'newToken' => $flash['token'] ?? null,
            'clientPanel' => $clientPanel, 'manage' => $manage, 'tokens' => $tp['rows'], 'tokenTotal' => $tp['total'], 'tokenPage' => $pg, 'tokenPer' => $per, 'tf' => $tf, 'tab' => $tab, 'checks' => $checks, 'runtime' => $runtime, 'tools' => array_map(static fn($n) => ['name' => $n, 'desc' => McpServer::catalog()[$n][0], 'scope' => McpServer::catalog()[$n][2], 'on' => $grants($n)], array_keys(McpServer::catalog())),
            'clients' => $clients,
            'profiles' => Profiles::all(), 'personalScopes' => Profiles::personalScopes($id), 'setupDue' => $manage ? (new ProfileSetup($pdo, $this->clock()))->needsReview() : false, 'canEngineering' => $id->can('workload.manage'),
            'effective' => array_reduce($tp['rows'], static function (array $c, array $t) use ($tokens) { if ($t['revoked_at'] === null && strtotime((string) $t['expires_at'] . ' UTC') > time()) { $sc = explode(' ', (string) $t['scopes']); $c[(int) $t['id']] = array_values($tokens->ownerScopes(['oid' => (string) $t['owner_oid'], 'scopes' => $sc])); } return $c; }, []),
            'groups' => $manage ? $pdo->query('SELECT g.id, g.name, g.mcp_enabled, g.mcp_component, g.mcp_plain, q.queue_name FROM processing_groups g LEFT JOIN queues q ON q.group_id = g.id ORDER BY g.name')->fetchAll() : [],
            'jobs' => $manage ? $jobs->recent(30) : [], 'counts' => $manage ? $jobs->counts() : [], 'canWrite' => $id->can('draft.create'), 'base' => $this->mcpBase()]);
    }
}
