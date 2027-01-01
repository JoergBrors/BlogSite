<?php
declare(strict_types=1);

namespace BlogSite\Auth;

use BlogSite\Db;
use BlogSite\Mcp\{OAuthServer, Profiles, Tokens};

/** Administration → Identity und Access (ADR-IAM-016); wird von ProtectedRoutes eingebunden. Ansicht: Berechtigung admin, Änderung: iam.manage (nur Administrator). */
trait IamRoutes
{
    private const IAM_TABS = ['uebersicht' => 'Übersicht', 'mapping' => 'Rollen-Mapping', 'matrix' => 'Berechtigungsmatrix', 'benutzer' => 'Benutzer', 'clients' => 'MCP-Clients', 'simulator' => 'Simulator', 'historie' => 'Historie'];

    private function iamAdmin(string $verb, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('admin')) {
            $this->audit()->log('access.iam', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pdo = Db::pdo();
        $cfgSvc = new IamConfig($pdo, $this->clock());
        $manage = $id->can('iam.manage');
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$manage) {
                $this->audit()->log('iam.change', 'denied', $id->oid, $verb, 'no_role');
                $this->plain(403, 'Dafür fehlt dir eine Rolle.');
                return;
            }
            if (!$this->limiter()->allow('iam-admin', $id->oid, 20, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            $tab = 'uebersicht';
            try {
                $cur = ($a = $cfgSvc->active()) ? $a['config'] : IamConfig::empty();
                $note = (string) ($_POST['note'] ?? '');
                if ($verb === 'mapping') {
                    $tab = 'mapping';
                    $map = [];
                    foreach ((array) ($_POST['claim'] ?? []) as $i => $c) {
                        $c = is_string($c) ? trim($c) : '';
                        $r = is_string($_POST['role'][$i] ?? null) ? $_POST['role'][$i] : '';
                        if ($c !== '') {
                            $map[$c] = $r;
                        }
                    }
                    $rev = $cfgSvc->save(['map' => $map, 'grants' => $cur['grants']], $id->oid, $id->roles, $note);
                } elseif ($verb === 'matrix') {
                    $tab = 'matrix';
                    $grants = [];
                    foreach (IamConfig::EDITABLE as $perm) {
                        $set = array_values(array_filter((array) ($_POST['grant'][$perm] ?? []), 'is_string'));
                        $base = Authorization::defaultRolesFor($perm);
                        $add = array_values(array_diff(array_intersect($set, IamConfig::grantable()), $base));
                        $rem = array_values(array_diff($base, $set, [Authorization::ADMIN]));
                        if ($add !== [] || $rem !== []) {
                            $grants[$perm] = ['add' => $add, 'remove' => $rem];
                        }
                    }
                    $rev = $cfgSvc->save(['map' => $cur['map'], 'grants' => $grants], $id->oid, $id->roles, $note);
                } elseif ($verb === 'rollback') {
                    $tab = 'historie';
                    $rev = $cfgSvc->rollback((int) ($_POST['revision'] ?? 0), $id->oid, $id->roles);
                } else {
                    $this->plain(404, 'Nicht gefunden.');
                    return;
                }
                $this->audit()->log('iam.' . $verb, 'success', $id->oid, (string) $rev, substr((string) ($cfgSvc->active()['hash'] ?? ''), 0, 12));
                $_SESSION['flash'] = ['message' => 'Gespeichert als Revision ' . $rev . '. Die Matrix gilt sofort; geänderte Rollenzuordnungen wirken bei der nächsten Anmeldung der Person.', 'ok' => true];
            } catch (\InvalidArgumentException $e) {
                $this->audit()->log('iam.' . $verb, 'denied', $id->oid, null, 'invalid');
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            $this->redirect('/admin/identity-access?tab=' . $tab);
            return;
        }
        $tab = is_string($_GET['tab'] ?? null) && isset(self::IAM_TABS[$_GET['tab']]) ? $_GET['tab'] : 'uebersicht';
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $cfg = Authorization::config();
        $users = $tab === 'benutzer' || $tab === 'uebersicht' ? (new UserDirectory($pdo, $this->clock()))->list('', 100) : [];
        $clients = [];
        if ($tab === 'clients' || $tab === 'simulator') {
            foreach ($pdo->query('SELECT client_id, name, enabled, engineering_approved, admin_scopes FROM mcp_clients ORDER BY name LIMIT 100')->fetchAll(\PDO::FETCH_ASSOC) as $c) {
                $c['approved'] = OAuthServer::approvedScopes($c);
                $clients[] = $c;
            }
        }
        $sim = null;
        if ($tab === 'simulator' && is_array($_GET['roles'] ?? null)) {
            $roles = array_values(array_intersect(Authorization::ROLES, array_filter($_GET['roles'], 'is_string')));
            $perm = is_string($_GET['perm'] ?? null) && in_array($_GET['perm'], Authorization::permissions(), true) ? $_GET['perm'] : '';
            $client = is_string($_GET['client'] ?? null) ? $_GET['client'] : '';
            $sim = ['roles' => $roles, 'perm' => $perm, 'client' => $client, 'explain' => $perm !== '' ? IamConfig::explain($roles, $perm, $cfg) : null, 'scopes' => $client !== '' ? self::iamScopes($roles, array_values(array_filter($clients, static fn($c) => $c['client_id'] === $client))[0] ?? null) : null];
        }
        $this->render('iam', 'Identity und Access', ['identity' => $id, 'csrf' => Session::csrfToken(), 'tab' => $tab, 'tabs' => self::IAM_TABS, 'manage' => $manage, 'cfg' => $cfg, 'active' => $cfgSvc->active(),
            'history' => $tab === 'historie' || $tab === 'uebersicht' ? $cfgSvc->history() : [], 'users' => $users, 'clients' => $clients, 'sim' => $sim, 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true]);
    }

    /** Was ein Benutzer mit diesen Rollen über einen OAuth-Client bekommen könnte, je Scope mit Ausschlussgrund. @param list<string> $roles @return list<array{scope:string,ok:bool,reason:string}> */
    private static function iamScopes(array $roles, ?array $client): array
    {
        $out = [];
        $approved = $client ? $client['approved'] : [];
        foreach (array_merge(Tokens::oauthKnownScopes(), ['catalog:admin']) as $sc) {
            $perm = Profiles::permissionFor($sc);
            if (!Authorization::can($roles, $perm)) {
                $need = implode(', ', array_map(static fn($r) => preg_replace('/^BlogSite\./', '', $r), Authorization::rolesFor($perm)));
                $out[] = ['scope' => $sc, 'ok' => false, 'reason' => 'Rolle fehlt (' . $perm . '): eine von ' . $need . '.'];
            } elseif (in_array($sc, Profiles::PERSONAL_ONLY, true)) {
                $out[] = ['scope' => $sc, 'ok' => false, 'reason' => 'Nur als persönliches Token, nie über OAuth.'];
            } elseif (in_array($sc, Profiles::CLIENT_APPROVED, true) && !in_array($sc, $approved, true)) {
                $out[] = ['scope' => $sc, 'ok' => false, 'reason' => 'Client ist für diesen Scope nicht freigegeben (MCP-Plattform → OAuth-Clients).'];
            } else {
                $out[] = ['scope' => $sc, 'ok' => true, 'reason' => in_array($sc, Profiles::PRIVILEGED, true) ? 'Möglich, aber nur mit ausdrücklicher Einzelzustimmung des Benutzers.' : 'Möglich nach Zustimmung des Benutzers.'];
            }
        }
        return $out;
    }
}
