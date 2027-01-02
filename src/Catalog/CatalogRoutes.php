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
            if ($verb === 'vorschau') {
                try {
                    $plans = $this->catalogImportPlans($repo);
                    $this->render('catalog-import', 'Import prüfen', ['identity' => $id, 'csrf' => Session::csrfToken(), 'plans' => $plans, 'post' => ['raw' => $this->catalogImportRaw(), 'format' => (string) ($_POST['format'] ?? 'json'), 'mode' => (string) ($_POST['mode'] ?? 'new'),
                        'imp_id' => (string) ($_POST['imp_id'] ?? ''), 'imp_name' => (string) ($_POST['imp_name'] ?? ''), 'new_id' => (string) ($_POST['new_id'] ?? '')], 'message' => null, 'ok' => true]);
                    return;
                } catch (\InvalidArgumentException $e) {
                    $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
                    $this->redirect('/admin/catalogs');
                    return;
                }
            }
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
        if ($verb === 'exportall') {
            $defs = [];
            foreach ($repo->all() as $row) {
                $g = $repo->get((string) $row['catalog_key']);
                if ($g) {
                    $defs[] = $this->withProfiles($g['definition']);
                }
            }
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="blogsite-catalogs.bundle.json"');
            echo json_encode(['schemaVersion' => 1, 'catalogs' => $defs], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->audit()->log('catalog.exportall', 'success', $id->oid, null);
            return;
        }
        if ($verb === 'export' && $key !== '') {
            $c = $repo->get($key);
            if (!$c) {
                $this->plain(404, 'Catalog unbekannt.');
                return;
            }
            $fmt = in_array($_GET['format'] ?? '', ['opml', 'csv', 'v1'], true) ? (string) $_GET['format'] : 'json';
            if ($fmt === 'v1') { // V2 → V1 nur verlustfrei; sonst Liste der nicht abbildbaren Funktionen (ADR-CATALOG-024)
                $conv = (int) ($c['definition']['schemaVersion'] ?? 1) === 2 ? CatalogSchemaV2::toV1($c['definition']) : ['ok' => true, 'lost' => [], 'definition' => $c['definition']];
                if (!$conv['ok']) {
                    $_SESSION['flash'] = ['message' => 'V1-Export nicht möglich, weil V1 diese Funktionen nicht kennt: ' . implode('; ', $conv['lost']) . '. Entferne sie oder exportiere als V2 (.catalog.json).', 'ok' => false];
                    $this->redirect('/admin/catalogs/' . $key . '?tab=anreicherung');
                    return;
                }
                header('Content-Type: application/json; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $key . '.v1.catalog.json"');
                echo json_encode(CatalogSchema::validate($conv['definition']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $this->audit()->log('catalog.export', 'success', $id->oid, $key, 'v1');
                return;
            }
            header('Content-Type: ' . ['json' => 'application/json', 'opml' => 'text/x-opml', 'csv' => 'text/csv'][$fmt] . '; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $key . ['json' => '.catalog.json', 'opml' => '.opml', 'csv' => '.csv'][$fmt] . '"');
            echo match ($fmt) {
                'opml' => CatalogImport::toOpml($c['definition']),
                'csv' => CatalogImport::toCsv($c['definition']),
                default => json_encode($this->withProfiles($c['definition']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            };
            $this->audit()->log('catalog.export', 'success', $id->oid, $key, $fmt);
            return;
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $common = ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'canManage' => $id->can('workload.manage'), 'offline' => (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->offlineRuntimes()];
        if ($key === '') {
            $have = array_column($repo->all(), 'catalog_key');
            $this->render('catalogs', 'Catalogs', $common + ['registry' => $repo->registry(), 'catalogs' => $repo->all(), 'processing' => $repo->statusAll(), 'templates' => array_values(array_filter(CatalogRepository::templates(), static fn($t) => !in_array($t['id'], $have, true)))]);
            return;
        }
        $c = $repo->get($key);
        if (!$c) {
            $this->plain(404, 'Catalog unbekannt.');
            return;
        }
        $tab = in_array($_GET['tab'] ?? '', ['quellen', 'regeln', 'ergebnisse', 'pruefung', 'versionen', 'definition', 'status', 'anreicherung'], true) ? (string) $_GET['tab'] : 'uebersicht';
        $filters = ['source' => (string) ($_GET['source'] ?? ''), 'class' => (string) ($_GET['class'] ?? ''), 'q' => mb_substr((string) ($_GET['q'] ?? ''), 0, 100)];
        $rec = (int) ($_GET['rec'] ?? 0);
        $src = preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', (string) ($_GET['src'] ?? '')) === 1 ? (string) $_GET['src'] : '';
        $rbForm = isset($_SESSION['rb_form']) && ($_SESSION['rb_form']['src'] ?? '') === $src ? $_SESSION['rb_form']['rules'] : null;
        unset($_SESSION['rb_form']);
        $this->render('catalog', (string) ($c['definition']['name'] ?? 'Catalog'), $common + ['key' => $key, 'c' => $c, 'tab' => $tab, 'filters' => $filters,
            'records' => $tab === 'ergebnisse' ? $repo->records($key, $filters) : [], 'history' => $tab === 'ergebnisse' && $rec > 0 ? $repo->history($rec) : [], 'recJson' => $tab === 'ergebnisse' && $rec > 0 ? $repo->recordJson($key, $rec) : null, 'rec' => $rec,
            'versions' => $tab === 'versionen' ? $repo->versions($key) : [], 'queuedFetch' => $repo->queuedFetches()[$key] ?? null, 'status' => $tab === 'status' ? $repo->status($key) : null, 'runs' => $tab === 'pruefung' ? $repo->runs($key) : [], 'checks' => in_array($tab, ['pruefung', 'quellen'], true) ? (new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->catalogResults($key, 15) : [],
            'src' => $src, 'rbForm' => $rbForm, 'anrWarnings' => $tab === 'anreicherung' && (int) ($c['definition']['schemaVersion'] ?? 1) === 2 ? \BlogSite\Catalog\CatalogSchemaV2::referenceWarnings($c['definition'], static function (string $id) use ($repo): ?array { $g = $repo->get($id); return $g ? ['enabled' => $g['enabled'], 'definition' => $g['definition']] : null; }) : [], 'lib' => $tab === 'anreicherung' ? array_values((new ProfileRepository(Db::pdo(), $this->clock()))->all()) : null, 'mon' => $tab === 'anreicherung' && (int) ($c['definition']['schemaVersion'] ?? 1) === 2 ? (function () use ($key) { try { return (new EnrichmentMonitor(Db::pdo(), $this->clock()))->summary(7, $key); } catch (\Throwable) { return null; } })() : null, 'plan' => $tab === 'anreicherung' && (int) ($c['definition']['schemaVersion'] ?? 1) === 2 ? (function () use ($key) { try { return (new \BlogSite\Catalog\EnrichmentPlanner(Db::pdo(), $this->clock()))->plan($key); } catch (\Throwable) { return null; } })() : null, 'draft' => $tab === 'anreicherung' ? ($_SESSION['anr_draft'] ?? null) : null, 'rb' => $tab === 'regeln' && $src !== '' ? ['fields' => (new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->catalogRuleResult($key, $src, 'fields'), 'preview' => (new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->catalogRuleResult($key, $src, 'preview')] : [],
            'anrTest' => $tab === 'anreicherung' && preg_match('/^[a-z][a-z0-9-]{1,38}$/', (string) ($_GET['test'] ?? '')) === 1 ? ['rule' => (string) $_GET['test'], 'res' => (new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->enrichTestResult($key, (string) $_GET['test'])] : null,
            'runtimes' => in_array($tab, ['pruefung', 'regeln', 'anreicherung'], true) ? (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->runtimes() : [],
            'purgeable' => $repo->purgeable($c['id']), 'agentStatus' => $tab === 'uebersicht' ? $repo->agentStatus($key) : [], 'gaps' => $tab === 'uebersicht' ? (new \BlogSite\Knowledge\KnowledgeQuery(Db::pdo(), $this->clock()))->gaps($key, 20) : []]);
    }

    /** GET /admin/anreicherung (zentrale Verwaltung und Monitoring) und /admin/anreicherung/verwenden (Vorlage in einen Catalog übernehmen). */
    /** Knowledge Browser (M12): nur lesend, nur öffentliche aktivierte Catalogs, Recht control.view. */
    private function knowledgeAdmin(bool $adapters = false): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('control.view')) {
            $this->audit()->log('access.knowledge', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pdo = Db::pdo();
        if ($adapters) { // Adapter-Gesundheit: nur lesende Selbstauskunft der Runtimes
            $ac = new \BlogSite\Connect\AdapterCatalog($pdo, $this->clock());
            $health = [];
            foreach ($ac->health()['runtimes'] as $h) {
                $health[$h['runtime']] = $h;
            }
            $this->render('adapter-gesundheit', 'Adapter-Gesundheit', ['identity' => $id, 'csrf' => Session::csrfToken(), 'health' => $health, 'list' => $ac->list()['runtimes'], 'info' => $ac->runtimeInfo()['runtimes']]);
            return;
        }
        $cats = $pdo->query("SELECT catalog_key AS `key`, name FROM catalogs WHERE visibility = 'public' AND enabled = 1 ORDER BY name")->fetchAll();
        $sel = (string) ($_GET['catalog'] ?? '');
        if (!in_array($sel, array_column($cats, 'key'), true)) {
            $sel = '';
        }
        $tab = in_array($_GET['tab'] ?? '', ['uebersicht', 'fakten', 'dokumente', 'anreicherung', 'aenderungen'], true) ? (string) $_GET['tab'] : 'uebersicht';
        $data = [];
        if ($sel !== '') {
            $tools = new \BlogSite\Mcp\KnowledgeReadTools($pdo, $this->clock());
            $a = ['catalog' => $sel, 'limit' => 25, 'offset' => max(0, (int) ($_GET['offset'] ?? 0)), 'maxChars' => 40000];
            $data = match ($tab) {
                'fakten' => $tools->run('catalog_get_facts', $a),
                'dokumente' => $tools->run('catalog_list_documents', $a),
                'anreicherung' => $tools->run('catalog_get_enrichments', $a),
                'aenderungen' => $tools->run('catalog_get_delta', $a + ['since' => gmdate('c', ($this->clock())()->getTimestamp() - 7 * 86400)]),
                default => $tools->run('catalog_get_statistics', ['catalog' => $sel]),
            };
            $data['tab'] = $tab;
        }
        $this->render('wissen', 'Wissensbestand', ['identity' => $id, 'csrf' => Session::csrfToken(), 'cats' => $cats, 'sel' => $sel, 'tab' => $tab, 'data' => $data]);
    }

    private function enrichmentAdmin(string $verb): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('control.view')) {
            $this->audit()->log('access.enrichment', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        if ($verb === 'vorschlag') { // Inhalt eines Vorschlags nur als Text anzeigen
            $st = Db::pdo()->prepare('SELECT kind, target, note, payload FROM enrichment_proposals WHERE id = ?');
            $st->execute([(int) ($_GET['id'] ?? 0)]);
            $r = $st->fetch();
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo $r ? $r['kind'] . ' ' . $r['target'] . "\n" . $r['note'] . "\n\n" . json_encode(json_decode((string) $r['payload']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : 'Vorschlag unbekannt.';
            return;
        }
        if ($verb === 'verwenden') { // nur Weiterleitung in den Assistenten des gewählten Catalogs; die Prüfung dort entscheidet
            $k = (string) ($_GET['catalog'] ?? '');
            $t = (string) ($_GET['tpl'] ?? '');
            $ok = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $k) === 1 && preg_match('/^[a-z0-9-]{3,40}$/', $t) === 1 && $this->catalogRepo()->get($k) !== null;
            $this->redirect($ok ? '/admin/catalogs/' . $k . '?tab=anreicherung&tpl=' . $t : '/admin/anreicherung');
            return;
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $profiles = new ProfileRepository(Db::pdo(), $this->clock());
        $lib = array_values($profiles->all());
        usort($lib, static fn($a, $b) => [$b['available'], $a['title']] <=> [$a['available'], $b['title']]);
        $used = [];
        foreach ($lib as $t) {
            if ($t['source'] === 'custom') {
                $used[$t['id']] = $profiles->usedBy($t['id'], $this->catalogRepo());
            }
        }
        $mon = new EnrichmentMonitor(Db::pdo(), $this->clock());
        try {
            $summary = $mon->summary(7);
            $ov = $mon->overview();
            $cov = $mon->coverage();
            $act = $mon->activity((new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->offlineRuntimes());
        } catch (\Throwable) {
            $summary = null;
            $cov = [];
            $act = [];
            $ov = ['v2' => [], 'v1' => []];
        }
        $this->render('anreicherung', 'Anreicherung', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'canManage' => $id->can('workload.manage'), 'cov' => $cov, 'summary' => $summary, 'ov' => $ov, 'act' => $act, 'lib' => $lib, 'used' => $used, 'proposals' => (new EnrichmentMaster(Db::pdo(), $this->clock()))->pending(), 'migPlan' => (new EnrichmentMaster(Db::pdo(), $this->clock()))->migrationPlan()]);
    }

    /** @return string Rücksprungadresse @throws \InvalidArgumentException */
    private function catalogAction(CatalogRepository $repo, string $verb, string $key, string $oid): string
    {
        $keyOk = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $key) === 1;
        if ($verb === 'profil-speichern' || $verb === 'profil-loeschen') { // globale Profile (ADR-CATALOG-025), Verwaltung auf der zentralen Seite
            $pr = new ProfileRepository(Db::pdo(), $this->clock());
            try {
                if ($verb === 'profil-loeschen') {
                    $pid = (string) ($_POST['pid'] ?? '');
                    $used = $pr->usedBy($pid, $repo);
                    if ($used) {
                        throw new \InvalidArgumentException('Profil wird noch von Catalogs referenziert: ' . implode(', ', array_slice($used, 0, 5)) . '. Entferne dort zuerst den Verweis oder lass das Profil bestehen.');
                    }
                    $pr->delete($pid);
                    $_SESSION['flash'] = ['message' => 'Profil gelöscht.', 'ok' => true];
                } else {
                    $rule = json_decode((string) ($_POST['rule_json'] ?? ''), true);
                    if (!is_array($rule) || strlen((string) $_POST['rule_json']) > 20000) {
                        throw new \InvalidArgumentException('Regel: kein gültiges JSON (höchstens 20 KB).');
                    }
                    $s = $pr->save(['id' => (string) ($_POST['pid'] ?? ''), 'title' => $_POST['title'] ?? '', 'subtitle' => $_POST['subtitle'] ?? '', 'icon' => $_POST['icon'] ?? '', 'note' => $_POST['note'] ?? '', 'rule' => $rule], $oid);
                    $_SESSION['flash'] = ['message' => 'Profil „' . $s['id'] . '“ gespeichert (Version ' . $s['version'] . '). Catalogs behalten ihre Version, bis du die Regel dort bewusst anpasst.', 'ok' => true];
                }
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            return '/admin/anreicherung';
        }
        if (in_array($verb, ['vorschlag-uebernehmen', 'vorschlag-ablehnen', 'master-migrieren'], true)) { // Master-Migration und Freigabe von Vorschlägen (ADR-CATALOG-026)
            $mm = new EnrichmentMaster(Db::pdo(), $this->clock());
            try {
                if ($verb === 'master-migrieren') {
                    $r = $mm->migrate($oid);
                    $this->audit()->log('enrichment.master_migrate', 'success', $oid, null, $r['rules'] . '/' . $r['profiles']);
                    $_SESSION['flash'] = ['message' => $r['rules'] . ' Regel(n) auf Master-Profile umgestellt, ' . $r['profiles'] . ' Profil(e) neu angelegt (neue Catalog-Versionen, Aktivstatus unverändert).', 'ok' => true];
                } else {
                    $pid = (int) ($_POST['pid'] ?? 0);
                    $_SESSION['flash'] = ['message' => $mm->decide($pid, $verb === 'vorschlag-uebernehmen', $oid), 'ok' => true];
                    $this->audit()->log($verb === 'vorschlag-uebernehmen' ? 'enrichment.proposal_apply' : 'enrichment.proposal_reject', 'success', $oid, (string) $pid);
                }
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            return '/admin/anreicherung';
        }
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
        if ($verb === 'v2-kopie') { // Migrationsknopf: V1 bleibt unverändert, die Kopie ist ein eigener, deaktivierter Catalog
            $g = $keyOk ? $repo->get($key) : null;
            $nid = strtolower(trim((string) ($_POST['new_id'] ?? '')));
            if (!$g || preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $nid) !== 1 || $repo->get($nid)) {
                throw new \InvalidArgumentException('Neue Catalog-ID ungültig oder bereits vergeben (3–60 Zeichen: a–z, 0–9, Punkt, Bindestrich).');
            }
            $repo->save(CatalogRepository::v2Copy($g['definition'], $nid), $oid);
            $repo->setEnabled($nid, false);
            $_SESSION['flash'] = ['message' => 'V2-Kopie angelegt. Sie ist wie die Quellen deaktiviert; das Original läuft unverändert weiter. Lege jetzt Anreicherungsregeln an.', 'ok' => true];
            return '/admin/catalogs/' . $nid . '?tab=anreicherung';
        }
        if ($verb === 'loeschen') { // endgültig; Bestätigung durch Eingabe der Catalog-ID
            if (!$keyOk || ($_POST['confirm'] ?? '') !== $key) {
                throw new \InvalidArgumentException('Zum Löschen die Catalog-ID exakt eingeben.');
            }
            if (!$repo->delete($key)) {
                throw new \InvalidArgumentException('Catalog unbekannt.');
            }
            $_SESSION['flash'] = ['message' => 'Catalog „' . $key . '“ gelöscht.', 'ok' => true];
            return '/admin/catalogs';
        }
        if ($verb === 'ausfuehren') { // Sofortabruf: Befehl an alle gekoppelten Runtimes; der Agent holt die Quellen außerhalb des Stundentakts
            if (!$keyOk || !$repo->get($key)) {
                throw new \InvalidArgumentException('Catalog unbekannt.');
            }
            $cfg = new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock());
            $push = new \BlogSite\Connect\AgentPush(Db::pdo(), $this->clock());
            $n = 0;
            foreach ($cfg->runtimes() as $rt) {
                $push->enqueueCommand((int) $rt['id'], null, 'catalog.fetch', $oid, ['catalog' => $key]);
                $n++;
            }
            if ($n === 0) {
                throw new \InvalidArgumentException('Keine gekoppelte Runtime vorhanden.');
            }
            $_SESSION['flash'] = ['message' => 'Abruf angefordert (' . $n . ' Runtime' . ($n === 1 ? '' : 's') . '). Der Agent führt ihn bei der nächsten Synchronisation aus; danach Seite neu laden.', 'ok' => true];
            return ($_POST['back'] ?? '') === 'detail' ? '/admin/catalogs/' . $key : '/admin/catalogs';
        }
        if ($verb === 'backfill') { // Kontrollierter Nachlauf (ADR-UX-014): nur öffentliche, aktive V2-Catalogs mit Anreicherung, Obergrenze 1–500, nie automatisch
            $c = $keyOk ? $repo->get($key) : null;
            if (!$c || (int) ($c['definition']['schemaVersion'] ?? 1) !== 2 || empty($c['definition']['enrichment']['enabled']) || ($c['definition']['visibility'] ?? 'public') !== 'public') {
                throw new \InvalidArgumentException('Nachlauf nur für öffentliche Catalogs mit aktiver Anreicherung.');
            }
            $limit = max(1, min(500, (int) ($_POST['limit'] ?? 100)));
            $cfg = new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock());
            $push = new \BlogSite\Connect\AgentPush(Db::pdo(), $this->clock());
            $n = 0;
            foreach ($cfg->runtimes() as $rt) {
                $push->enqueueCommand((int) $rt['id'], null, 'catalog.backfill', $oid, ['catalog' => $key, 'limit' => $limit]);
                $n++;
            }
            if ($n === 0) {
                throw new \InvalidArgumentException('Keine gekoppelte Runtime vorhanden.');
            }
            $_SESSION['flash'] = ['message' => 'Nachlauf für „' . $key . '“ angefordert (höchstens ' . $limit . ' Datensätze, ' . $n . ' Runtime' . ($n === 1 ? '' : 's') . '). Der Agent führt ihn bei der nächsten Synchronisation aus; Fortschritt siehe unten.', 'ok' => true];
            return '/admin/anreicherung';
        }
        if ($verb === 'pruefen') {
            $ck = new \BlogSite\Connect\Probes(Db::pdo(), $this->clock());
            $ck->request((int) ($_POST['connection'] ?? 0), 'catalog', ['catalog' => $key, 'source' => (string) ($_POST['source'] ?? '')], $oid);
            $_SESSION['flash'] = ['message' => 'Prüfung angefordert. Das Ergebnis erscheint nach der nächsten Synchronisation der Runtime (Seite neu laden).', 'ok' => true];
            return '/admin/catalogs/' . $key . '?tab=pruefung';
        }
        if ($verb === 'regel-felder' || $verb === 'regel-vorschau') {
            $src = (string) ($_POST['source'] ?? '');
            $in = ['catalog' => $key, 'source' => $src, 'mode' => $verb === 'regel-felder' ? 'fields' : 'preview'];
            $tk = trim((string) ($_POST['test_key'] ?? '')); // Testkennung für Lookup-Quellen (z. B. CVE-2024-3094)
            if ($tk !== '') {
                if (preg_match('/^[A-Za-z0-9-]{3,40}$/', $tk) !== 1) {
                    throw new \InvalidArgumentException('Testkennung: 3–40 Zeichen (Buchstaben, Ziffern, Bindestrich).');
                }
                $in['key'] = $tk;
                $_SESSION['rb_key'] = $tk;
            }
            if ($verb === 'regel-vorschau') {
                $in['rules'] = $this->catalogRulesFromForm();
            }
            (new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->request((int) ($_POST['connection'] ?? 0), 'catalog', $in, $oid);
            $_SESSION['flash'] = ['message' => 'Angefordert. Das Ergebnis erscheint nach der nächsten Synchronisation der Runtime (Seite neu laden).', 'ok' => true];
            $_SESSION['rb_form'] = ['src' => $src, 'rules' => $this->catalogRulesFromForm()];
            return '/admin/catalogs/' . $key . '?tab=regeln&src=' . $src;
        }
        if ($verb === 'regel-speichern') {
            $c0 = $repo->get($key);
            if (!$c0) {
                throw new \InvalidArgumentException('Catalog unbekannt.');
            }
            $src = (string) ($_POST['source'] ?? '');
            $d0 = $c0['definition'];
            $found = false;
            foreach ($d0['sources'] as &$s0) {
                if ($s0['id'] === $src) {
                    $s0['rules'] = \BlogSite\Catalog\CatalogSchema::rules($this->catalogRulesFromForm(), $src);
                    $sec = strtoupper(trim((string) ($_POST['auth_secret'] ?? ''))); // nur der Variablenname, nie ein Schlüssel (ADR-CATALOG-022)
                    if ($sec !== '') {
                        $s0['auth'] = ['envVar' => $sec, 'header' => (string) ($_POST['auth_header'] ?? 'apiKey')];
                    } else {
                        unset($s0['auth']);
                    }
                    if (!empty($s0['lookup']) && isset($_POST['lk_priority'])) { // Reihenfolge und Abbruch bei Fund (ADR-CATALOG-016)
                        $s0['lookup']['priority'] = max(1, min(100, (int) $_POST['lk_priority']));
                        if (($_POST['lk_stop'] ?? '') === '1') {
                            $s0['lookup']['stopIfFound'] = true;
                        } else {
                            unset($s0['lookup']['stopIfFound']);
                        }
                    }
                    $found = true;
                }
            }
            unset($s0);
            if (!$found) {
                throw new \InvalidArgumentException('Quelle unbekannt.');
            }
            $repo->save($d0, $oid);
            $_SESSION['flash'] = ['message' => 'Regeln gespeichert (neue Version). Prüfe sie mit dem Health-Check, bevor du die Quelle aktivierst.', 'ok' => true];
            return '/admin/catalogs/' . $key . '?tab=regeln&src=' . $src;
        }
        if (str_starts_with($verb, 'anr-')) { // Anreicherungsregeln (ADR-CATALOG-024): jede Änderung wird geprüft und als neue Catalog-Version gespeichert
            $c2 = $repo->get($key);
            if (!$c2) {
                throw new \InvalidArgumentException('Catalog unbekannt.');
            }
            $back = '/admin/catalogs/' . $key . '?tab=anreicherung';
            $rid = (string) ($_POST['rule'] ?? '');
            if ($verb === 'anr-test') { // Testlabor: nur lesend am Agent, ohne Speichern
                (new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->request((int) ($_POST['connection'] ?? 0), 'catalog', ['catalog' => $key, 'mode' => 'enrich_test', 'rule' => $rid, 'url' => trim((string) ($_POST['test_url'] ?? ''))], $oid);
                $_SESSION['flash'] = ['message' => 'Test angefordert. Das Ergebnis erscheint nach der nächsten Synchronisation der Runtime (Seite neu laden). Es wird nichts gespeichert.', 'ok' => true];
                return $back . '&test=' . rawurlencode($rid);
            }
            if ($verb === 'anr-vorschau') { // Regel aus dem Assistenten prüfen und als JSON zeigen, noch nichts speichern
                $rule = \BlogSite\Catalog\EnrichmentEditor::buildRule($_POST);
                $_SESSION['anr_draft'] = ['rule' => $rule, 'edit' => $rid];
                try {
                    \BlogSite\Catalog\EnrichmentEditor::apply($c2['definition'], $rid !== '' ? 'replace' : 'add', ['id' => $rid, 'rule' => $rule]);
                    $_SESSION['anr_draft']['error'] = null;
                } catch (\InvalidArgumentException $e) {
                    $_SESSION['anr_draft']['error'] = $e->getMessage();
                }
                return $back . '&wizard=1';
            }
            $args = ['id' => $rid];
            if ($verb === 'anr-speichern') {
                $d = $_SESSION['anr_draft'] ?? null;
                if (!is_array($d)) {
                    throw new \InvalidArgumentException('Kein Entwurf vorhanden. Bitte erneut „Prüfen“.');
                }
                $args = ['id' => (string) $d['edit'], 'rule' => $d['rule']];
                unset($_SESSION['anr_draft']);
            }
            $op = match ($verb) {
                'anr-speichern' => $args['id'] !== '' ? 'replace' : 'add',
                'anr-schalter' => 'switch',
                'anr-umschalten' => 'toggle',
                'anr-loeschen' => 'delete',
                'anr-duplizieren' => 'duplicate',
                'anr-hoch' => 'up',
                'anr-runter' => 'down',
                default => throw new \InvalidArgumentException('Aktion unbekannt.'),
            };
            if ($op === 'switch') {
                $args['on'] = ($_POST['on'] ?? '') === '1';
            }
            $repo->save(\BlogSite\Catalog\EnrichmentEditor::apply($c2['definition'], $op, $args), $oid);
            $_SESSION['flash'] = ['message' => 'Anreicherung gespeichert (neue Version). Neue und kopierte Regeln starten deaktiviert; aktiviere sie erst nach einer Prüfung.', 'ok' => true];
            return $back;
        }
        if ($verb === 'linkrichtlinie') { // Host-Freigabe für Deep Links (ADR-CATALOG-015): bewusste, versionierte Entscheidung
            $c1 = $repo->get($key);
            if (!$c1) {
                throw new \InvalidArgumentException('Catalog unbekannt.');
            }
            $lines = static fn(string $v): array => array_values(array_filter(array_map('trim', preg_split('/\R/', $v) ?: []), static fn($x) => $x !== ''));
            $d1 = $c1['definition'];
            // Das Formular überschreibt nur seine eigenen Felder; alle weiteren Angaben der Richtlinie (prefer, classify, Budgets …) bleiben erhalten und werden nie still verworfen.
            $d1['linkPolicy'] = ['enabled' => ($_POST['enabled'] ?? '') === '1', 'hosts' => $lines((string) ($_POST['hosts'] ?? '')), 'paths' => $lines((string) ($_POST['paths'] ?? '')),
                'types' => array_values(array_filter((array) ($_POST['types'] ?? []), 'is_string')) ?: ['html'], 'maxLinks' => (int) ($_POST['maxLinks'] ?? 2), 'maxBytes' => (int) ($_POST['maxBytes'] ?? 1000000)]
                + array_filter(['exactPaths' => $lines((string) ($_POST['exactPaths'] ?? '')), 'exclude' => $lines((string) ($_POST['exclude'] ?? '')), 'excludePatterns' => $lines((string) ($_POST['excludePatterns'] ?? ''))], static fn($l) => $l !== [])
                + array_diff_key((array) ($d1['linkPolicy'] ?? []), array_flip(['enabled', 'hosts', 'paths', 'types', 'maxLinks', 'maxBytes', 'exactPaths', 'exclude', 'excludePatterns']));
            $repo->save($d1, $oid);
            $_SESSION['flash'] = ['message' => 'Link-Richtlinie gespeichert (neue Version). Der Agent ruft Referenzen nur von diesen Hosts ab.', 'ok' => true];
            return '/admin/catalogs/' . $key;
        }
        if ($verb === 'import') {
            $saved = [];
            $notes = [];
            foreach ($this->catalogImportPlans($repo) as $p) {
                $def = $p['definition'];
                if (!empty($p['profiles']) || !empty($def['enrichment']['rules'])) { // fehlende Profile anlegen, abweichende als Kopie importieren und verweisen
                    $imp = (new ProfileRepository(Db::pdo(), $this->clock()))->importFor($def, (array) ($p['profiles'] ?? []), $oid);
                    $def = $imp['definition'];
                    $notes = array_merge($notes, $imp['notes']);
                }
                $repo->save($def, $oid);
                $saved[] = $def['id'];
            }
            $_SESSION['flash'] = ['message' => count($saved) . ' Catalog(s) importiert: ' . implode(', ', $saved) . '. Catalogs und Quellen sind deaktiviert; prüfe sie und aktiviere sie bewusst.' . ($notes ? ' ' . implode(' ', array_slice($notes, 0, 8)) : ''), 'ok' => true];
            return count($saved) === 1 ? '/admin/catalogs/' . $saved[0] : '/admin/catalogs';
        }
        if (!$keyOk || !($c = $repo->get($key))) {
            throw new \InvalidArgumentException('Catalog unbekannt.');
        }
        $def = $c['definition'];
        $back = '/admin/catalogs/' . $key;
        switch ($verb) {
            case 'aktiv':
                $on = ($_POST['on'] ?? '') === '1';
                $repo->setEnabled($key, $on);
                $hint = '';
                if ($on && (int) ($def['schemaVersion'] ?? 1) === 2) { // F-13: Abhängigkeiten zu anderen Catalogs beim Aktivieren sichtbar machen (keine automatische Kopplung)
                    $dep = \BlogSite\Catalog\CatalogSchemaV2::referenceWarnings($def, static function (string $id) use ($repo): ?array { $g = $repo->get($id); return $g ? ['enabled' => $g['enabled'], 'definition' => $g['definition']] : null; });
                    $hint = $dep ? ' Hinweis zu Abhängigkeiten: ' . implode('; ', array_slice($dep, 0, 5)) : '';
                }
                $_SESSION['flash'] = ['message' => 'Status geändert.' . $hint, 'ok' => !$hint];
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

    /**
     * Regeln aus dem Formular: Pfad zur Liste, Feldzuordnung (map[ziel]=pfad), bis zu 3 Filterzeilen. Nur Daten, kein Code.
     * @return array<string,mixed>
     */
    private function catalogRulesFromForm(): array
    {
        $map = [];
        foreach ((array) ($_POST['map'] ?? []) as $t => $path) {
            if (is_string($t) && is_string($path) && trim($path) !== '') {
                $map[$t] = trim($path);
            }
        }
        $filters = [];
        $f = (array) ($_POST['f_field'] ?? []);
        $o = (array) ($_POST['f_op'] ?? []);
        $v = (array) ($_POST['f_val'] ?? []);
        for ($i = 0; $i < 3; $i++) {
            if (is_string($f[$i] ?? null) && is_string($o[$i] ?? null) && is_string($v[$i] ?? null) && trim($v[$i]) !== '') {
                $filters[] = ['field' => $f[$i], 'op' => $o[$i], 'value' => trim($v[$i])];
            }
        }
        $an = (array) ($_POST['attr_name'] ?? []);
        $ap = (array) ($_POST['attr_path'] ?? []);
        for ($i = 0; $i < 6; $i++) { // Kennzahlen (attr:<name>), z. B. cvss, epss
            if (is_string($an[$i] ?? null) && is_string($ap[$i] ?? null) && trim($an[$i]) !== '' && trim($ap[$i]) !== '') {
                $map['attr:' . strtolower(trim($an[$i]))] = trim($ap[$i]);
            }
        }
        $r = ['map' => $map, 'filter' => $filters];
        if (($_POST['detect_links'] ?? '') === '1') {
            $r['detectLinks'] = true;
        }
        if (trim((string) ($_POST['items'] ?? '')) !== '') {
            $r['items'] = trim((string) $_POST['items']);
        }
        $dl = (string) ($_POST['delimiter'] ?? '');
        if ($dl !== '' && $dl !== ',') { // Komma ist der Standard und wird nicht gespeichert
            $r['delimiter'] = $dl;
        }
        return $r;
    }

    /** Hochgeladene Datei oder Textfeld (höchstens 300 KB). */
    private function catalogImportRaw(): string
    {
        $f = $_FILES['file'] ?? null;
        if (is_array($f) && ($f['error'] ?? 4) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
            if ((int) $f['size'] > 300000) {
                throw new \InvalidArgumentException('Datei zu groß (höchstens 300 KB).');
            }
            return (string) file_get_contents((string) $f['tmp_name']);
        }
        return (string) ($_POST['raw'] ?? $_POST['json'] ?? '');
    }

    /** @return list<array{definition:array<string,mixed>,mode:string,diff:list<string>,warnings:list<string>}> @throws \InvalidArgumentException */
    /** Export: verwiesene globale Profile werden beigelegt (ADR-CATALOG-025). @param array<string,mixed> $def @return array<string,mixed> */
    private function withProfiles(array $def): array
    {
        if ((int) ($def['schemaVersion'] ?? 1) !== 2) {
            return $def;
        }
        $p = (new ProfileRepository(Db::pdo(), $this->clock()))->forExport($def);
        return $p ? $def + ['profiles' => $p] : $def;
    }

    private function catalogImportPlans(CatalogRepository $repo): array
    {
        $format = in_array($_POST['format'] ?? 'json', ['json', 'opml', 'csv'], true) ? (string) ($_POST['format'] ?? 'json') : 'json';
        $mode = (string) ($_POST['mode'] ?? 'new');
        $defs = CatalogImport::parse($this->catalogImportRaw(), $format, ['id' => (string) ($_POST['imp_id'] ?? ''), 'name' => (string) ($_POST['imp_name'] ?? '')]);
        $plans = [];
        foreach ($defs as $d) {
            $id = (string) ($d['id'] ?? '');
            $existing = $repo->get($id)['definition'] ?? null;
            $nid = trim((string) ($_POST['new_id'] ?? '')) ?: $id . '-kopie';
            $profiles = is_array($d['profiles'] ?? null) ? array_slice($d['profiles'], 0, 40) : [];
            $plan = CatalogImport::plan($d, $mode, $existing, ['newId' => count($defs) === 1 ? $nid : $id . '-kopie', 'existingForNewId' => $repo->get(count($defs) === 1 ? $nid : $id . '-kopie')['definition'] ?? null]);
            $plan['profiles'] = $profiles;
            if ($profiles) {
                $plan['warnings'][] = 'Enthält ' . count($profiles) . ' globale Profile (' . implode(', ', array_map(static fn($x) => mb_substr((string) ($x['id'] ?? '?'), 0, 40), array_slice($profiles, 0, 6))) . '): fehlende werden angelegt, abweichende als Kopie importiert und im Catalog verwiesen.';
            }
            $plans[] = $plan;
        }
        return $plans;
    }
}
