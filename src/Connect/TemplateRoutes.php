<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use BlogSite\Auth\Session;
use BlogSite\Catalog\CatalogRepository;
use BlogSite\Db;

/** HTTP-Anbindung für Export, Import und Einreichung von Komponenten-Vorlagen (ADR-RESEARCH-004); wird von ProtectedRoutes eingebunden. */
trait TemplateRoutes
{
    private function templateRaw(): string
    {
        $f = $_FILES['file'] ?? null;
        if (is_array($f) && ($f['error'] ?? 4) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
            if ((int) $f['size'] > ComponentTemplate::MAX_BYTES) {
                throw new \InvalidArgumentException('Datei zu groß (höchstens 300 KB).');
            }
            return (string) file_get_contents((string) $f['tmp_name']);
        }
        return (string) ($_POST['raw'] ?? '');
    }

    /** GET /admin/komponenten/vorlagen[/leer.json|/{id}], GET /admin/komponenten/{key}/vorlage.json, POST .../vorlagen/{pruefen|importieren|einreichen|{id}/freigeben|{id}/ablehnen} und POST /admin/komponenten/{key}/einreichen. */
    private function templatesAdmin(string $verb, string $key, int $sid, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        $decide = in_array($verb, ['freigeben', 'ablehnen', 'oeffentlich', 'veroeffentlichen'], true);
        if (!$id->can($method === 'POST' ? ($decide ? 'admin' : 'workload.manage') : 'control.view')) {
            $this->audit()->log('access.templates', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pdo = Db::pdo();
        $clock = $this->clock();
        $subs = new TemplateSubmissions($pdo, $clock);
        $cfg = new ConfigService($pdo, $clock);
        $cats = new CatalogRepository($pdo, $clock);
        if ($method === 'GET' && $verb === 'leer') {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="komponenten-vorlage-leer.json"');
            echo json_encode(ComponentTemplate::blank(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }
        if ($method === 'GET' && $verb === 'export') {
            $w = $cfg->workload($key);
            if ($w === null) {
                $this->plain(404, 'Komponente nicht gefunden.');
                return;
            }
            if (($w['def']['component'] ?? '') !== 'research') {
                $this->plain(400, 'Nur Recherche-Komponenten lassen sich als Vorlage exportieren.');
                return;
            }
            $defs = [];
            foreach ((array) ($w['def']['catalogs'] ?? []) as $ck) {
                $g = $cats->get((string) $ck);
                if ($g) {
                    $defs[] = $g['definition'];
                }
            }
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $key . '.komponenten-vorlage.json"');
            echo json_encode(ComponentTemplate::export($key, $w['def'], $defs), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->audit()->log('template.export', 'success', $id->oid, $key);
            return;
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $common = ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'canManage' => $id->can('workload.manage'), 'isAdmin' => $id->can('admin')];
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('connect-admin', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            $opts = static fn(): array => [
                'key' => trim((string) ($_POST['key'] ?? '')), 'importCatalogs' => ($_POST['import_catalogs'] ?? '') === '1', 'profile' => (string) ($_POST['provider_profile'] ?? ''),
                'connection' => (int) ($_POST['connection'] ?? 0), 'delivery' => (string) ($_POST['delivery'] ?? ''), 'recipientIds' => array_map('intval', (array) ($_POST['recipient_ids'] ?? [])),
            ];
            $to = '/admin/komponenten/vorlagen';
            try {
                if ($verb === 'pruefen') {
                    $raw = $this->templateRaw();
                    $p = ComponentTemplate::parse($raw);
                    $this->render('komponenten-vorlagen-pruefen', 'Vorlage prüfen', $common + ['p' => $p, 'raw' => $raw, 'existing' => array_map(static fn($c) => $cats->get((string) $c['id']) !== null, $p['catalogs']), 'providers' => $cfg->providers(), 'runtimes' => $cfg->runtimes(), 'recipients' => $cfg->recipients(), 'mode' => 'neu']);
                    return;
                }
                if ($verb === 'importieren') {
                    $p = ComponentTemplate::parse((string) ($_POST['raw'] ?? ''));
                    $r = $subs->materialize($p, $opts(), $id->oid, $clock);
                    $this->audit()->log('template.import', 'success', $id->oid, $r['key'], implode(',', $r['catalogsImported']));
                    $_SESSION['flash'] = ['message' => 'Komponente „' . $r['key'] . '“ angelegt (' . ($r['assigned'] ? 'zugewiesen' : 'nicht zugewiesen') . '). Catalogs importiert: ' . ($r['catalogsImported'] ? implode(', ', $r['catalogsImported']) : 'keine') . '. Alle Quellen sind deaktiviert: prüfe sie und aktiviere sie bewusst.', 'ok' => true];
                    $to = '/admin/komponenten/' . $r['key'];
                } elseif ($verb === 'einreichen') {
                    $p = ComponentTemplate::parse($key !== '' ? $this->exportJsonFor($cfg, $cats, $key) : (string) ($_POST['raw'] ?? ''));
                    $n = $subs->submit($p, $id->oid);
                    $this->audit()->log('template.submit', 'success', $id->oid, (string) $n, $p['template']['id']);
                    $_SESSION['flash'] = ['message' => 'Eingereicht (Nr. ' . $n . '). Ein Administrator prüft die Vorlage und entscheidet über Import und Zuweisung.', 'ok' => true];
                } elseif ($verb === 'freigeben') {
                    $r = $subs->approve($sid, $opts(), $id->oid, $clock);
                    $this->audit()->log('template.approve', 'success', $id->oid, (string) $sid, $r['key']);
                    $_SESSION['flash'] = ['message' => 'Freigegeben: Komponente „' . $r['key'] . '“ angelegt. Catalogs importiert: ' . ($r['catalogsImported'] ? implode(', ', $r['catalogsImported']) : 'keine') . '. Quellen bleiben deaktiviert.', 'ok' => true];
                    $to = '/admin/komponenten/' . $r['key'];
                } elseif ($verb === 'oeffentlich') { // öffentliche Bereitstellung der freigegebenen Vorlage ein/aus
                    $on = ($_POST['on'] ?? '') === '1';
                    $subs->setPublic($sid, $on);
                    $this->audit()->log($on ? 'template.public_on' : 'template.public_off', 'success', $id->oid, (string) $sid);
                    $_SESSION['flash'] = ['message' => $on ? 'Die Vorlage ist jetzt öffentlich abrufbar (Seite „Vorlagen“, auch ohne Anmeldung).' : 'Die Vorlage ist nicht mehr öffentlich.', 'ok' => true];
                    $to = '/admin/komponenten/vorlagen/' . $sid;
                } elseif ($verb === 'veroeffentlichen') { // eigene Recherche als öffentliche Vorlage bereitstellen (bewusste Entscheidung eines Administrators)
                    $p = ComponentTemplate::parse($this->exportJsonFor($cfg, $cats, $key));
                    $n = $subs->publish($p, $id->oid, $key);
                    $this->audit()->log('template.publish', 'success', $id->oid, (string) $n, $p['template']['id']);
                    $_SESSION['flash'] = ['message' => 'Öffentlich bereitgestellt (Nr. ' . $n . '). Jede Person kann sie auf der Seite „Vorlagen“ ohne Anmeldung herunterladen; sie enthält Aufgabe, Anweisungen, Profil und Catalogs – keine Zugangsdaten.', 'ok' => true];
                    $to = '/admin/komponenten/vorlagen/' . $n;
                } elseif ($verb === 'ablehnen') {
                    $subs->reject($sid, $id->oid, (string) ($_POST['note'] ?? ''));
                    $this->audit()->log('template.reject', 'success', $id->oid, (string) $sid);
                    $_SESSION['flash'] = ['message' => 'Einreichung abgelehnt.', 'ok' => true];
                }
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
                $to = $decide ? '/admin/komponenten/vorlagen/' . $sid : ($key !== '' ? '/admin/komponenten/' . $key : '/admin/komponenten/vorlagen');
            }
            $this->redirect($to);
            return;
        }
        if ($sid > 0) {
            $s = $subs->get($sid);
            if ($s === null || (!$id->can('admin') && $s['submitted_by'] !== $id->oid)) {
                $this->notFound();
                return;
            }
            if (($s['kind'] ?? 'component') === 'catalog') {
                $cd = json_decode((string) $s['payload'], true);
                $this->render('komponenten-vorlagen-katalog', 'Einreichung ' . $sid, $common + ['def' => is_array($cd) ? $cd : [], 's' => $s, 'exists' => is_array($cd) && $cats->get((string) ($cd['id'] ?? '')) !== null]);
                return;
            }
            try {
                $p = ComponentTemplate::parse((string) $s['payload']);
            } catch (\InvalidArgumentException) {
                $this->plain(500, 'Die gespeicherte Vorlage ist nicht mehr lesbar.');
                return;
            }
            $this->render('komponenten-vorlagen-pruefen', 'Einreichung ' . $sid, $common + ['p' => $p, 's' => $s, 'raw' => '', 'existing' => array_map(static fn($c) => $cats->get((string) $c['id']) !== null, $p['catalogs']), 'providers' => $cfg->providers(), 'runtimes' => $cfg->runtimes(), 'recipients' => $cfg->recipients(), 'mode' => 'einreichung']);
            return;
        }
        $this->render('komponenten-vorlagen', 'Komponenten-Vorlagen', $common + ['subs' => $subs->list($id->can('admin') ? null : $id->oid)]);
    }

    private function exportJsonFor(ConfigService $cfg, CatalogRepository $cats, string $key): string
    {
        $w = $cfg->workload($key);
        if ($w === null || ($w['def']['component'] ?? '') !== 'research') {
            throw new \InvalidArgumentException('Nur Recherche-Komponenten lassen sich einreichen.');
        }
        $defs = [];
        foreach ((array) ($w['def']['catalogs'] ?? []) as $ck) {
            $g = $cats->get((string) $ck);
            if ($g) {
                $defs[] = $g['definition'];
            }
        }
        return (string) json_encode(ComponentTemplate::export($key, $w['def'], $defs), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
