<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

use BlogSite\Auth\Session;
use BlogSite\Db;

/** Freigabebereich im Cockpit (ADR-CATALOG-030): Anzeigen mit control.view, Entscheiden nur mit workload.manage (CSRF, Ratenbegrenzung, Audit). */
trait EngineeringRoutes
{
    /** GET /admin/freigaben[?draft=ID] und POST /admin/freigaben/{freigeben|ablehnen|nachbessern|wiederherstellen}. */
    private function engineeringAdmin(string $verb, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can($method === 'POST' ? 'workload.manage' : 'control.view')) {
            $this->audit()->log('access.engineering', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $act = new EngineeringActivator(Db::pdo(), $this->clock());
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('connect-admin', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            $draft = (int) ($_POST['draft'] ?? 0);
            $hash = (string) ($_POST['hash'] ?? '');
            $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 280);
            try {
                if ($verb === 'freigeben') {
                    $d = $act->detail($draft);
                    $hashes = [];
                    foreach ($d['siblings'] as $s) {
                        if ($s['status'] === 'submitted') {
                            $hashes[(int) $s['id']] = (int) $s['id'] === $draft ? $hash : (string) ($_POST['hash_' . (int) $s['id']] ?? '');
                        }
                    }
                    $r = $act->approve((string) $d['draft']['runId'], $hashes, $id->oid, null, ($_POST['ack'] ?? '') === '1');
                    $this->audit()->log('engineering.approve', 'success', $id->oid, (string) $draft, (string) $r['activated']);
                    $_SESSION['flash'] = ['message' => $r['activated'] . ' Konfiguration(en) freigegeben und aktiviert. Wiederherstellen ist möglich.' . (array_filter($r['reenrichment'] ?? [], static fn($x) => ($x['verdict'] ?? '') === 'STALE') !== [] ? ' Reenrichment nötig: Ergebnisse sind nicht nachgewiesen aktuell (Catalog, Reiter Anreicherung; Lauf per Antrag und Freigabe).' : ''), 'ok' => true];
                } elseif ($verb === 'ablehnen' || $verb === 'nachbessern') {
                    $act->decide($draft, $verb === 'ablehnen' ? 'rejected' : 'rework', $hash, $id->oid, $note);
                    $this->audit()->log('engineering.' . $verb, 'success', $id->oid, (string) $draft);
                    $_SESSION['flash'] = ['message' => $verb === 'ablehnen' ? 'Entwurf abgelehnt.' : 'Nachbearbeitung angefordert.', 'ok' => true];
                } elseif ($verb === 'warnung') {
                    $store = new EngineeringStore(Db::pdo(), $this->clock());
                    $store->waive($draft, $hash, mb_substr(trim((string) ($_POST['finding'] ?? '')), 0, 120), EngineeringStore::WAIVER_REASONS[(string) ($_POST['reason_code'] ?? '')] ?? throw new \InvalidArgumentException('Bitte eine Begründung aus der Liste auswählen.'), $id->oid);
                    $this->audit()->log('engineering.waive', 'success', $id->oid, (string) $draft, mb_substr((string) ($_POST['finding'] ?? ''), 0, 60) . ':' . (string) $_POST['reason_code']);
                    $_SESSION['flash'] = ['message' => 'Warnung mit Begründung akzeptiert (gebunden an diese Konfigurationsversion). Fehler und Sicherheitsbefunde bleiben blockierend.', 'ok' => true];
                } elseif ($verb === 'ueberwachen') {
                    $mon = new EngineeringMonitor(Db::pdo(), $this->clock());
                    $scan = $mon->scan();
                    $made = $mon->propose($scan);
                    $this->audit()->log('engineering.monitor', 'success', $id->oid, null, (string) count($made));
                    $_SESSION['flash'] = ['message' => count($scan) . ' Catalog(s) mit Auffälligkeiten, ' . count($made) . ' Verbesserungsauftrag/-aufträge angelegt. Die aktive Konfiguration bleibt unverändert.', 'ok' => true];
                } elseif ($verb === 'wiederherstellen') {
                    $r = $act->restore($draft, $id->oid);
                    $this->audit()->log('engineering.restore', 'success', $id->oid, (string) $draft);
                    $_SESSION['flash'] = ['message' => 'Vorherige Konfiguration von „' . $r['restored'] . '“ wiederhergestellt.', 'ok' => true];
                } else {
                    $this->plain(404, 'Unbekannt.');
                    return;
                }
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            } catch (\RuntimeException $e) {
                $this->audit()->log('engineering.' . $verb, 'failed', $id->oid, (string) $draft, 'rolled_back');
                $_SESSION['flash'] = ['message' => 'Aktivierung fehlgeschlagen und vollständig zurückgerollt; es wurde nichts geändert (' . mb_substr($e->getMessage(), 0, 120) . ').', 'ok' => false];
            }
            $this->redirect('/admin/freigaben' . ($draft > 0 ? '?draft=' . $draft : ''));
            return;
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $sel = (int) ($_GET['draft'] ?? 0);
        $detail = null;
        if ($sel > 0) {
            try {
                $detail = $act->detail($sel);
            } catch (\InvalidArgumentException) {
                $flash = ['message' => 'Entwurf nicht gefunden.', 'ok' => false];
            }
        }
        $this->render('freigaben', 'Freigaben', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'canManage' => $id->can('workload.manage'), 'queue' => $act->queue(), 'jobs' => $act->runs(15), 'detail' => $detail, 'monitorRuns' => (new EngineeringMonitor(Db::pdo(), $this->clock()))->runs(10)]);
    }
}
