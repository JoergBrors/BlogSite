<?php
declare(strict_types=1);

namespace BlogSite\Pricing;

use BlogSite\Auth\Session;
use BlogSite\Db;

/** HTTP-Anbindung der Kostenmatrix (ADR-AI-007); wird von ProtectedRoutes eingebunden. */
trait CostMatrixRoutes
{
    /** GET /admin/kostenmatrix[/download], POST /admin/kostenmatrix/{hochladen|aktivieren}. */
    private function costMatrixAdmin(string $verb, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can($method === 'POST' ? 'workload.manage' : 'control.view')) {
            $this->audit()->log('access.costmatrix', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $cm = new CostMatrix(Db::pdo(), $this->clock());
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('connect-admin', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            try {
                if ($verb === 'hochladen') {
                    $f = $_FILES['datei'] ?? null;
                    $raw = is_array($f) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name']) && (int) $f['size'] <= CostMatrix::MAX_BYTES
                        ? (string) file_get_contents((string) $f['tmp_name']) : (string) ($_POST['json'] ?? '');
                    if (trim($raw) === '') {
                        throw new \InvalidArgumentException('Bitte eine JSON-Datei (höchstens 1 MB) wählen oder den Inhalt einfügen.');
                    }
                    $r = $cm->save($raw, $id->oid);
                    $this->audit()->log('costmatrix.upload', 'success', $id->oid, null, 'v' . $r['version'] . ($r['duplicate'] ? ' (unverändert)' : ''));
                    $_SESSION['flash'] = ['message' => $r['duplicate'] ? 'Diese Datei ist bereits die aktive Version ' . $r['version'] . '; nichts geändert.' : 'Kostenmatrix als Version ' . $r['version'] . ' eingespielt (' . $r['models'] . ' Modelle) und aktiviert. Die Agents holen sie bei ihrem nächsten Abgleich.' . ($r['warnings'] ? ' Hinweise: ' . implode(' · ', array_slice($r['warnings'], 0, 5)) : ''), 'ok' => true];
                } elseif ($verb === 'aktivieren') {
                    $no = (int) ($_POST['version'] ?? 0);
                    $cm->activate($no, $id->oid);
                    $this->audit()->log('costmatrix.activate', 'success', $id->oid, null, 'v' . $no);
                    $_SESSION['flash'] = ['message' => 'Version ' . $no . ' ist jetzt aktiv. Die Agents holen sie bei ihrem nächsten Abgleich.', 'ok' => true];
                } else {
                    $this->notFound();
                    return;
                }
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            $this->redirect('/admin/kostenmatrix');
            return;
        }
        if ($verb === 'download') {
            $cur = $cm->current();
            if (!$cur) {
                $this->plain(404, 'Noch keine Kostenmatrix eingespielt.');
                return;
            }
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="cost-matrix-v' . $cur['version'] . '.json"');
            header('X-Content-Type-Options: nosniff');
            echo $cur['json'];
            return;
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $cur = $cm->current();
        $doc = $cur ? json_decode($cur['json'], true) : null;
        $this->render('kostenmatrix', 'Kostenmatrix', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'canManage' => $id->can('workload.manage'),
            'cur' => $cur ? array_diff_key($cur, ['json' => 1]) : null, 'doc' => is_array($doc) ? $doc : null, 'versions' => $cm->versions(), 'runtimes' => $cm->runtimes()]);
    }
}
