<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

use BlogSite\Db;
use BlogSite\Auth\Session;

/** HTTP-Anbindung des Catalog Management Centers (ADR-CATALOG-010); wird von ProtectedRoutes eingebunden. */
trait CatalogRoutes
{
    private function catalogRepo(): CatalogRepository
    {
        return new CatalogRepository(Db::pdo(), $this->clock());
    }

    /** GET /admin/catalogs[/{key}[/export]] und POST /admin/catalogs/{verb}. */
    private function catalogsAdmin(string $key, string $verb, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can($method === 'POST' ? 'workload.manage' : 'control.view')) {
            $this->audit()->log('access.catalogs', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $repo = $this->catalogRepo();
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('connect-admin', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            $k = (string) ($_POST['key'] ?? '');
            $back = '/admin/catalogs';
            try {
                $back = $this->catalogAction($repo, $verb, $k, $id->oid);
                $this->audit()->log('catalog.' . $verb, 'success', $id->oid, $k);
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
                $back = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $k) === 1 && $repo->get($k) ? '/admin/catalogs/' . $k : '/admin/catalogs';
            }
            $this->redirect($back);
            return;
        }
        if ($verb === 'export' && $key !== '') {
            $c = $repo->get($key);
            if (!$c) {
                $this->plain(404, 'Catalog unbekannt.');
                return;
            }
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $key . '.catalog.json"');
            echo json_encode($c['definition'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $common = ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'canManage' => $id->can('workload.manage')];
        if ($key === '') {
            $have = array_column($repo->all(), 'catalog_key');
            $this->render('catalogs', 'Catalogs', $common + ['catalogs' => $repo->all(), 'templates' => array_values(array_filter(CatalogRepository::templates(), static fn($t) => !in_array($t['id'], $have, true)))]);
            return;
        }
        $c = $repo->get($key);
        if (!$c) {
            $this->plain(404, 'Catalog unbekannt.');
            return;
        }
        $tab = in_array($_GET['tab'] ?? '', ['quellen', 'ergebnisse', 'pruefung', 'versionen', 'definition'], true) ? (string) $_GET['tab'] : 'uebersicht';
        $filters = ['source' => (string) ($_GET['source'] ?? ''), 'class' => (string) ($_GET['class'] ?? ''), 'q' => mb_substr((string) ($_GET['q'] ?? ''), 0, 100)];
        $rec = (int) ($_GET['rec'] ?? 0);
        $this->render('catalog', (string) ($c['definition']['name'] ?? 'Catalog'), $common + ['key' => $key, 'c' => $c, 'tab' => $tab, 'filters' => $filters,
            'records' => $tab === 'ergebnisse' ? $repo->records($key, $filters) : [], 'history' => $tab === 'ergebnisse' && $rec > 0 ? $repo->history($rec) : [], 'rec' => $rec,
            'versions' => $tab === 'versionen' ? $repo->versions($key) : [], 'runs' => $tab === 'pruefung' ? $repo->runs($key) : [], 'checks' => $tab === 'pruefung' ? (new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->catalogResults($key) : [],
            'runtimes' => $tab === 'pruefung' ? (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->runtimes() : [],
            'purgeable' => $repo->purgeable($c['id'])]);
    }

    /** @return string Rücksprungadresse @throws \InvalidArgumentException */
    private function catalogAction(CatalogRepository $repo, string $verb, string $key, string $oid): string
    {
        $keyOk = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $key) === 1;
        if ($verb === 'vorlage') {
            foreach (CatalogRepository::templates() as $t) {
                if ($t['id'] === $key) {
                    $repo->save($t, $oid, true);
                    $_SESSION['flash'] = ['message' => 'Vorlage übernommen. Catalog und Quellen sind deaktiviert; prüfe die Quellen und aktiviere sie bewusst.', 'ok' => true];
                    return '/admin/catalogs/' . $key;
                }
            }
            throw new \InvalidArgumentException('Vorlage unbekannt.');
        }
        if ($verb === 'pruefen') {
            $ck = new \BlogSite\Connect\Probes(Db::pdo(), $this->clock());
            $ck->request((int) ($_POST['connection'] ?? 0), 'catalog', ['catalog' => $key, 'source' => (string) ($_POST['source'] ?? '')], $oid);
            $_SESSION['flash'] = ['message' => 'Prüfung angefordert. Das Ergebnis erscheint nach der nächsten Synchronisation der Runtime (Seite neu laden).', 'ok' => true];
            return '/admin/catalogs/' . $key . '?tab=pruefung';
        }
        if ($verb === 'import') {
            $raw = (string) ($_POST['json'] ?? '');
            if (strlen($raw) > 300000) {
                throw new \InvalidArgumentException('Definition zu groß.');
            }
            $def = json_decode($raw, true);
            if (!is_array($def)) {
                throw new \InvalidArgumentException('Kein gültiges JSON.');
            }
            $r = $repo->save($def, $oid);
            $_SESSION['flash'] = ['message' => $r['changed'] ? 'Catalog gespeichert (Version ' . $r['version'] . '). Quellen und Catalog bleiben deaktiviert, bis du sie aktivierst.' : 'Keine Änderung.', 'ok' => true];
            return '/admin/catalogs/' . (string) $def['id'];
        }
        if (!$keyOk || !($c = $repo->get($key))) {
            throw new \InvalidArgumentException('Catalog unbekannt.');
        }
        $def = $c['definition'];
        $back = '/admin/catalogs/' . $key;
        switch ($verb) {
            case 'aktiv':
                $repo->setEnabled($key, ($_POST['on'] ?? '') === '1');
                $_SESSION['flash'] = ['message' => 'Status geändert.', 'ok' => true];
                break;
            case 'quelle':
                $sid = (string) ($_POST['source'] ?? '');
                foreach ($def['sources'] as &$s) {
                    if ($s['id'] === $sid) {
                        $s['enabled'] = ($_POST['on'] ?? '') === '1';
                    }
                }
                unset($s);
                $repo->save($def, $oid);
                $_SESSION['flash'] = ['message' => 'Quelle geändert (neue Version).', 'ok' => true];
                $back .= '?tab=quellen';
                break;
            case 'frist':
                $ret = (int) ($_POST['retention_days'] ?? 0);
                $hist = (int) ($_POST['history_days'] ?? 0);
                $short = $repo->purgeable($c['id'], $ret > 0 ? $ret : null, $hist > 0 ? $hist : null);
                if (($ret < (int) $def['retention_days'] || $hist < (int) $def['history_days']) && ($_POST['confirm'] ?? '') !== '1' && ($short['records'] + $short['revisions']) > 0) {
                    throw new \InvalidArgumentException('Mit dieser kürzeren Frist entfielen ' . $short['records'] . ' Ergebnisse und ' . $short['revisions'] . ' Revisionen. Zum Bestätigen das Häkchen setzen.');
                }
                $def['retention_days'] = $ret;
                $def['history_days'] = $hist;
                $repo->save($def, $oid);
                $_SESSION['flash'] = ['message' => 'Aufbewahrung gespeichert (neue Version).', 'ok' => true];
                break;
            case 'bereinigen':
                $tot = 0;
                for ($i = 0; $i < 10; $i++) {
                    $p = $repo->purge($c['id']);
                    $tot += $p['records'] + $p['revisions'];
                    if ($p['records'] + $p['revisions'] === 0) {
                        break;
                    }
                }
                $_SESSION['flash'] = ['message' => $tot . ' Einträge bereinigt.', 'ok' => true];
                break;
            case 'rollback':
                $r = $repo->rollback($key, (int) ($_POST['version_no'] ?? 0), $oid);
                $_SESSION['flash'] = ['message' => 'Frühere Version als Version ' . $r['version'] . ' wiederhergestellt.', 'ok' => true];
                break;
            default:
                throw new \InvalidArgumentException('Aktion unbekannt.');
        }
        return $back;
    }
}
