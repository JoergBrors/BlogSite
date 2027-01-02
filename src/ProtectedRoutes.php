<?php
declare(strict_types=1);

namespace BlogSite;

use BlogSite\Auth\{Authorization, CurlHttp, OidcClient, OidcException, Session};
use BlogSite\Editorial\{DraftRejected, DraftRepository, Publishing, Workflow, WorkflowDenied};
use BlogSite\Security\{AuditLog, FileRateLimiter, RateLimiter};
use BlogSite\Setup\{BootstrapToken, SetupState, SystemCheck, Wizard};

/**
 * Anmeldung, Arbeitsbereich und Einrichtung. Alle Antworten: Cache-Control: no-store und noindex (ADR-016, IAM-005).
 * Zugriff wird serverseitig geprüft; ausgeblendete Menüs sind keine Sicherheitsmaßnahme.
 */
final class ProtectedRoutes
{
    use \BlogSite\Mcp\McpRoutes;
    use \BlogSite\Auth\IamRoutes;
    use \BlogSite\Catalog\CatalogRoutes;
    use \BlogSite\Catalog\EngineeringRoutes;
    use \BlogSite\Pricing\CostMatrixRoutes;
    use \BlogSite\Connect\TemplateRoutes;

    private string $config;

    public function __construct(private readonly string $root)
    {
        $this->config = $root . '/config';
    }

    public function isProtectedPath(string $path): bool
    {
        return (bool) preg_match('#^/(setup|auth|workspace|admin|audit|api/connect|mcp|oauth|\.well-known/oauth-(protected-resource|authorization-server))(/|$)#', $path);
    }

    public static function allowsPost(string $path): bool
    {
        return (bool) preg_match('#^/(mcp/public|api/connect/(pair|renew|drafts(/[0-9A-Z]{26})?|agent/(sync|events|results|commands/ack|definition|auth/exchange|jobs|catalogs|engineering))|auth/agent(/(code|einladung|passwort-vergessen|passwort-neu))?|admin/cockpit/zuruecksetzen|admin/kostenmatrix/(hochladen|aktivieren)|admin/freigaben/(freigeben|ablehnen|nachbessern|wiederherstellen|ueberwachen|warnung)|admin/agent-benutzer(/\d{1,9}/(sperren|entsperren|sitzungen|einladung|entfernen|zuordnen|abziehen))?|admin/verbindungen(/\d{1,9}(/(bestaetigen|aktiv|widerrufen|loeschen|neu-koppeln|funktionen|zuordnung|vorschlag|umwandeln|benutzer|benutzer-entfernen))?)?|auth/logout|workspace/entwuerfe(/neu|/[0-9A-Z]{26}/(loeschen|einreichen|zurueckziehen|neufassung|bearbeiten))?|workspace/vorschau|workspace/bilder|workspace/zugriff/(entwurf|artikel)/[0-9A-Z]{1,26}|workspace/artikel/\d{1,9}/(bearbeiten|archivieren|reaktivieren|verschieben)|workspace/pruefungen/[0-9A-Z]{26}/(freigeben|ablehnen)|workspace/veroeffentlichen/[0-9A-Z]{26}/(publizieren|archivieren)|workspace/veroeffentlichen/artikel/\d{1,9}/version/\d{1,9}/wiederherstellen|workspace/freigabe/\d{1,18}/(veroeffentlichen|zurueckweisen|abgearbeitet|entwurf|pruefung|archivieren)|workspace/agenten/\d{1,18}/(uebernehmen|verwerfen|zuweisen|freigeben)|admin/einstellungen(/testmail)?|admin/verschluesselung|admin/oauth/mail/trennen|admin/zertifikate/(entra|mail|azure)/(erzeugen|aktivieren|verwerfen|bereinigen)|admin/empfaenger(/\d{1,9}/(stilllegen|rotieren))?|admin/kurzlinks(/\d{1,9}/widerrufen|/erstellen|/sammel|/[a-z0-9]{4,16}/(deaktivieren|aktivieren))?|vorlagen/einreichen|admin/komponenten(/vorschau|/vorlagen/(pruefen|importieren|einreichen|\d{1,9}/(freigeben|ablehnen|oeffentlich))|/[a-z0-9][a-z0-9-]{1,26}/(einreichen|veroeffentlichen|synchronisieren|speichern|zuweisen|abziehen|aktiv|ausfuehren|duplizieren|archivieren|wiederherstellen|loeschen))?|admin/provider(/[a-z0-9][a-z0-9-]{1,39}/(aktiv|modelle))?|admin/pruefungen|admin/catalogs(/(import|vorlage|aktiv|quelle|frist|bereinigen|rollback|pruefen|vorschau|regel-felder|regel-vorschau|regel-speichern|linkrichtlinie|ausfuehren|backfill|v2-kopie|loeschen|anr-vorschau|anr-speichern|anr-schalter|anr-umschalten|anr-loeschen|anr-duplizieren|anr-hoch|anr-runter|anr-test|profil-speichern|profil-loeschen|vorschlag-uebernehmen|vorschlag-ablehnen|master-migrieren))?|admin/azure(/(verbindung|gruppe|mitglied|identitaet|loeschen|test|gruppe-loeschen|runtime-test))?|mcp|oauth/(authorize|token|register|revoke)|admin/identity-access/(mapping|matrix|rollback)|admin/mcp-plattform(/(token|token-widerruf|client|client-aus|werkzeug|werkzeuggruppe|client-engineering|client-admin-scopes|client-neu|einrichtung|client-einrichten|token-client-widerruf|token-client-bereinigen|gruppe|job))?|admin/agenten(/befehl|/mcp|/mcp/\d{1,9}/(aktiv|loeschen))?|setup/token|setup/step/(0[1-9]|1[0-4]))$#', $path);
    }

    public function dispatch(string $path, string $method, bool $installed): void
    {
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; frame-src 'none'; manifest-src 'self'; worker-src 'self'; base-uri 'none'; form-action 'self'; object-src 'none'; frame-ancestors 'none'"); // Arbeitsbereich: keine Einbettungen
        if (str_starts_with($path, '/setup')) {
            $installed ? $this->notFound() : $this->setup($path, $method);
            return;
        }
        if (!$installed) {
            str_starts_with($path, '/auth/') ? $this->setupAuth($path, $method) : $this->notFound();
            return;
        }
        if ($this->revalidate($path, $method)) {
            return;
        }
        match (true) {
            $path === '/auth/login' && $method === 'GET' => $this->login(),
            $path === '/auth/callback' && $method === 'GET' => $this->callback(),
            $path === '/auth/logout' && $method === 'POST' => $this->logout(),
            $path === '/workspace' && $method === 'GET' => $this->workspace(),
            $path === '/workspace/entwuerfe' && in_array($method, ['GET', 'POST'], true) => $this->drafts($method),
            $path === '/workspace/entwuerfe/neu' && in_array($method, ['GET', 'POST'], true) => $this->draftEdit(null, $method),
            (bool) preg_match('#^/workspace/entwuerfe/([0-9A-Z]{26})/bearbeiten$#', $path, $m) && in_array($method, ['GET', 'POST'], true) => $this->draftEdit($m[1], $method),
            $path === '/workspace/vorschau' && $method === 'POST' => $this->mdPreview(),
            $path === '/workspace/bilder' && in_array($method, ['GET', 'POST'], true) => $this->imagePool($method),
            (bool) preg_match('#^/workspace/bild/([0-9a-f]{64})$#', $path, $m) && $method === 'GET' => $this->imageServe($m[1]),
            $path === '/workspace/artikel' && $method === 'GET' => $this->articleList(),
            (bool) preg_match('#^/workspace/artikel/(\d{1,9})/ansicht$#', $path, $m) && $method === 'GET' => $this->articleView((int) $m[1]),
            $path === '/workspace/archiv' && $method === 'GET' => $this->archivePage(),
            (bool) preg_match('#^/workspace/archiv/(\d{1,9})/download$#', $path, $m) && $method === 'GET' => $this->archiveDownload((int) $m[1]),
            (bool) preg_match('#^/workspace/artikel/(\d{1,9})/(archivieren|reaktivieren)$#', $path, $m) && $method === 'POST' => $this->articleArchivePost((int) $m[1], $m[2] === 'archivieren'),
            (bool) preg_match('#^/workspace/artikel/(\d{1,9})/(versionen|vergleich)$#', $path, $m) && $method === 'GET' => $this->articleVersions((int) $m[1], $m[2]),
            (bool) preg_match('#^/workspace/zugriff/(entwurf|artikel)/([0-9A-Z]{1,26})$#', $path, $m) && in_array($method, ['GET', 'POST'], true) => $this->accessPage($m[1], $m[2], $method),
            (bool) preg_match('#^/workspace/artikel/(\d{1,9})/verschieben$#', $path, $m) && $method === 'POST' => $this->articleMovePost((int) $m[1]),
            (bool) preg_match('#^/workspace/artikel/(\d{1,9})/bearbeiten$#', $path, $m) && $method === 'POST' => $this->articleEdit((int) $m[1]),
            (bool) preg_match('#^/workspace/entwuerfe/([0-9A-Z]{26})/(chiffrat|loeschen)$#', $path, $m) => $this->draftItem($m[1], $m[2], $method),
            $path === '/workspace/pruefungen' && $method === 'GET' => $this->queuePage('pruefungen'),
            $path === '/workspace/veroeffentlichen' && $method === 'GET' => $this->queuePage('veroeffentlichen'),
            (bool) preg_match('#^/workspace/pruefungen/([0-9A-Z]{26})/chiffrat$#', $path, $m) && $method === 'GET' => $this->reviewCipher($m[1]),
            (bool) preg_match('#^/workspace/pruefungen/([0-9A-Z]{26})/ansicht$#', $path, $m) && $method === 'GET' => $this->reviewPlainView($m[1]),
            $path === '/admin/verschluesselung' && in_array($method, ['GET', 'POST'], true) => $this->encryptionAdmin($method),
            (bool) preg_match('#^/workspace/(entwuerfe|pruefungen|veroeffentlichen)/([0-9A-Z]{26})/(einreichen|zurueckziehen|neufassung|freigeben|ablehnen|publizieren|archivieren)$#', $path, $m) && $method === 'POST' => $this->workflowPost($m[1], $m[2], $m[3]),
            (bool) preg_match('#^/workspace/veroeffentlichen/artikel/(\d{1,9})/version/(\d{1,9})/wiederherstellen$#', $path, $m) && $method === 'POST' => $this->restorePost((int) $m[1], (int) $m[2]),
            str_starts_with($path, '/api/connect/') => $this->connectApi($path, $method),
            $path === '/admin/verbindungen' && in_array($method, ['GET', 'POST'], true) => $this->connectAdmin(null, $method),
            (bool) preg_match('#^/admin/verbindungen/(\d{1,9})$#', $path, $m) && $method === 'GET' => $this->connectAdmin('detail:' . $m[1], $method),
            (bool) preg_match('#^/admin/verbindungen/(\d{1,9})/(bestaetigen|aktiv|widerrufen|loeschen|neu-koppeln|funktionen|zuordnung|vorschlag|umwandeln|benutzer|benutzer-entfernen)$#', $path, $m) && $method === 'POST' => $this->connectAdmin($m[2] . ':' . $m[1], $method),
            (bool) preg_match('#^/admin/zertifikate/(entra|mail|azure)(-neu)?\.cer$#', $path, $m) && $method === 'GET' => $this->certDownload($m[1], ($m[2] ?? '') === '-neu'),
            (bool) preg_match('#^/admin/zertifikate/(entra|mail|azure)/(erzeugen|aktivieren|verwerfen|bereinigen)$#', $path, $m) && $method === 'POST' => $this->certAction($m[1], $m[2]),
            (bool) preg_match('#^/admin/oauth/mail/(start|callback)$#', $path, $m) && $method === 'GET' => $this->mailOauth($m[1]),
            $path === '/admin/oauth/mail/trennen' && $method === 'POST' => $this->mailOauth('trennen'),
            $path === '/admin/einstellungen/testmail' && $method === 'POST' => $this->testMail(),
            $path === '/admin/einstellungen' && in_array($method, ['GET', 'POST'], true) => $this->settingsAdmin($method),
            $path === '/admin/monitoring' && $method === 'GET' => $this->monitoring(),
            $path === '/admin/komponenten/vorlagen' && $method === 'GET' => $this->templatesAdmin('', '', 0, 'GET'),
            $path === '/admin/komponenten/vorlagen/leer.json' && $method === 'GET' => $this->templatesAdmin('leer', '', 0, 'GET'),
            (bool) preg_match('#^/admin/komponenten/vorlagen/(\d{1,9})$#', $path, $m) && $method === 'GET' => $this->templatesAdmin('', '', (int) $m[1], 'GET'),
            (bool) preg_match('#^/admin/komponenten/vorlagen/(pruefen|importieren|einreichen)$#', $path, $m) && $method === 'POST' => $this->templatesAdmin($m[1], '', 0, 'POST'),
            (bool) preg_match('#^/admin/komponenten/vorlagen/(\d{1,9})/(freigeben|ablehnen|oeffentlich)$#', $path, $m) && $method === 'POST' => $this->templatesAdmin($m[2], '', (int) $m[1], 'POST'),
            (bool) preg_match('#^/admin/komponenten/([a-z0-9][a-z0-9-]{1,26})/vorlage\.json$#', $path, $m) && $method === 'GET' => $this->templatesAdmin('export', $m[1], 0, 'GET'),
            (bool) preg_match('#^/admin/komponenten/([a-z0-9][a-z0-9-]{1,26})/veroeffentlichen$#', $path, $m) && $method === 'POST' => $this->templatesAdmin('veroeffentlichen', $m[1], 0, 'POST'),
            (bool) preg_match('#^/admin/komponenten/([a-z0-9][a-z0-9-]{1,26})/einreichen$#', $path, $m) && $method === 'POST' => $this->templatesAdmin('einreichen', $m[1], 0, 'POST'),
            $path === '/admin/komponenten/neu' && $method === 'GET' => $this->componentsAdmin('assistent', '', $method),
            (bool) preg_match('#^/admin/kurzlinks(?:/(\d{1,9})/widerrufen|/(erstellen)|/(sammel)|/([a-z0-9]{4,16})/(deaktivieren|aktivieren))?$#', $path, $km) => $this->shortLinksAdmin($method, isset($km[1]) && $km[1] !== '' ? (int) $km[1] : 0, ($km[2] ?? '') !== '' ? 'create' : (($km[3] ?? '') !== '' ? 'bulk' : (($km[4] ?? '') !== '' ? (($km[5] ?? '') === 'aktivieren' ? 'on' : 'off') : '')), $km[4] ?? ''),
            (bool) preg_match('#^/admin/empfaenger(?:/(\d{1,9})/(stilllegen|rotieren))?$#', $path, $rm) => $this->recipientsAdmin($method, isset($rm[1]) ? (int) $rm[1] : 0, $rm[2] ?? ''),
            $path === '/admin/komponenten' && $method === 'GET' => $this->componentsAdmin('liste', '', $method),
            $path === '/admin/komponenten/vorschau' && $method === 'POST' => $this->componentsAdmin('vorschau', '', $method),
            $path === '/admin/komponenten' && $method === 'POST' => $this->componentsAdmin('neu', '', $method),
            (bool) preg_match('#^/admin/komponenten/([a-z0-9][a-z0-9-]{1,26})$#', $path, $m) && $method === 'GET' => $this->componentsAdmin('detail', $m[1], $method),
            (bool) preg_match('#^/admin/komponenten/([a-z0-9][a-z0-9-]{1,26})/(speichern|zuweisen|abziehen|aktiv|ausfuehren|synchronisieren|duplizieren|archivieren|wiederherstellen|loeschen)$#', $path, $m) && $method === 'POST' => $this->componentsAdmin($m[2], $m[1], $method),
            $path === '/mcp' => $this->mcpEndpoint($method),
            (bool) preg_match('#^/\.well-known/oauth-protected-resource(/mcp)?$#', $path) && $method === 'GET' => $this->mcpWellKnown('resource'),
            $path === '/.well-known/oauth-authorization-server' && $method === 'GET' => $this->mcpWellKnown('as'),
            $path === '/oauth/authorize' && in_array($method, ['GET', 'POST'], true) => $this->oauthAuthorize($method),
            $path === '/oauth/token' && $method === 'POST' => $this->oauthToken(),
            $path === '/oauth/register' && $method === 'POST' => $this->oauthRegister(),
            $path === '/oauth/revoke' && $method === 'POST' => $this->oauthRevoke(),
            $path === '/admin/catalogs' && $method === 'GET' => $this->catalogsAdmin('', '', $method),
            $path === '/admin/anreicherung' && $method === 'GET' => $this->enrichmentAdmin(''),
            $path === '/admin/wissen' && $method === 'GET' => $this->knowledgeAdmin(),
            $path === '/admin/adapter' && $method === 'GET' => $this->knowledgeAdmin(true),
            $path === '/admin/anreicherung/verwenden' && $method === 'GET' => $this->enrichmentAdmin('verwenden'),
            $path === '/admin/anreicherung/vorschlag' && $method === 'GET' => $this->enrichmentAdmin('vorschlag'),
            (bool) preg_match('#^/admin/catalogs/(import|vorlage|aktiv|quelle|frist|bereinigen|rollback|pruefen|vorschau|regel-felder|regel-vorschau|regel-speichern|linkrichtlinie|ausfuehren|backfill|v2-kopie|loeschen|anr-vorschau|anr-speichern|anr-schalter|anr-umschalten|anr-loeschen|anr-duplizieren|anr-hoch|anr-runter|anr-test|profil-speichern|profil-loeschen|vorschlag-uebernehmen|vorschlag-ablehnen|master-migrieren)$#', $path, $m) && $method === 'POST' => $this->catalogsAdmin('', $m[1], $method),
            $path === '/admin/catalogs/export' && $method === 'GET' => $this->catalogsAdmin('', 'exportall', $method),
            (bool) preg_match('#^/admin/catalogs/([a-z0-9][a-z0-9.-]{2,59})$#', $path, $m) && $method === 'GET' => $this->catalogsAdmin($m[1], '', $method),
            (bool) preg_match('#^/admin/catalogs/([a-z0-9][a-z0-9.-]{2,59})/export$#', $path, $m) && $method === 'GET' => $this->catalogsAdmin($m[1], 'export', $method),
            $path === '/admin/freigaben' && $method === 'GET' => $this->engineeringAdmin('', 'GET'),
            (bool) preg_match('#^/admin/freigaben/(freigeben|ablehnen|nachbessern|wiederherstellen|ueberwachen|warnung)$#', $path, $m) && $method === 'POST' => $this->engineeringAdmin($m[1], 'POST'),
            $path === '/admin/mcp-plattform' && $method === 'GET' => $this->mcpAdmin('', $method),
            $path === '/admin/mcp-plattform/einrichtung' && $method === 'GET' => $this->mcpAdmin('einrichtung', $method),
            $path === '/admin/mcp-plattform/client-einrichten' && $method === 'GET' => $this->mcpAdmin('client-einrichten', $method),
            (bool) preg_match('#^/admin/mcp-plattform/(token|token-widerruf|token-client-widerruf|token-client-bereinigen|client|client-aus|werkzeug|werkzeuggruppe|client-engineering|client-admin-scopes|client-neu|einrichtung|gruppe|job)$#', $path, $m) && $method === 'POST' => $this->mcpAdmin($m[1], $method),
            $path === '/admin/pruefungen' && in_array($method, ['GET', 'POST'], true) => $this->probesAdmin($method),
            $path === '/admin/azure' && $method === 'GET' => $this->azureAdmin('', $method),
            $path === '/admin/azure/runtime-zertifikat' && $method === 'GET' => $this->azureAdmin('runtime-zertifikat', $method),
            (bool) preg_match('#^/admin/azure/(verbindung|gruppe|mitglied|identitaet|loeschen|test|gruppe-loeschen|runtime-test)$#', $path, $m) && $method === 'POST' => $this->azureAdmin($m[1], $method),
            $path === '/admin/provider' && in_array($method, ['GET', 'POST'], true) => $this->providersAdmin('speichern', '', $method),
            (bool) preg_match('#^/admin/provider/([a-z0-9][a-z0-9-]{1,39})/aktiv$#', $path, $m) && $method === 'POST' => $this->providersAdmin('aktiv', $m[1], $method),
            (bool) preg_match('#^/admin/provider/([a-z0-9][a-z0-9-]{1,39})/modelle$#', $path, $m) && $method === 'POST' => $this->providersAdmin('modelle', $m[1], $method),
            $path === '/admin/agenten/mcp-quellen' && $method === 'GET' => $this->agentsAdmin('mcpseite', $method),
            $path === '/admin/agenten' && $method === 'GET' => $this->agentsAdmin(null, $method),
            $path === '/admin/agenten/befehl' && $method === 'POST' => $this->agentsAdmin('befehl', $method),
            $path === '/admin/agenten/mcp' && $method === 'POST' => $this->agentsAdmin('mcp:save', $method),
            (bool) preg_match('#^/admin/agenten/mcp/(\d{1,9})/(aktiv|loeschen)$#', $path, $m) && $method === 'POST' => $this->agentsAdmin('mcp' . $m[2] . ':' . $m[1], $method),
            (bool) preg_match('#^/workspace/agenten/(\d{1,18})/(uebernehmen|verwerfen|zuweisen|freigeben)$#', $path, $m) && $method === 'POST' => $this->taskPost((int) $m[1], $m[2]),
            $path === '/workspace/freigabe' && $method === 'GET' => $this->freigabeView(null),
            (bool) preg_match('#^/workspace/freigabe/(\d{1,18})$#', $path, $m) && $method === 'GET' => $this->freigabeView((int) $m[1]),
            (bool) preg_match('#^/workspace/freigabe/(\d{1,18})/(veroeffentlichen|zurueckweisen|abgearbeitet|entwurf|pruefung|archivieren)$#', $path, $m) && $method === 'POST' => $this->freigabePost((int) $m[1], $m[2]),
            $path === '/workspace/agenten' && $method === 'GET' => $this->agentResults(null),
            (bool) preg_match('#^/workspace/agenten/(\d{1,18})$#', $path, $m) && $method === 'GET' => $this->agentResultView((int) $m[1]),
            (bool) preg_match('#^/workspace/agenten/(\d{1,18})/chiffrat$#', $path, $m) && $method === 'GET' => $this->agentResults((int) $m[1]),
            $path === '/admin' && $method === 'GET' => $this->adminHome(),
            $path === '/admin/cockpit/zuruecksetzen' && $method === 'POST' => $this->cockpitReset(),
            $path === '/admin/cockpit/diagnose.json' && $method === 'GET' => $this->cockpitDiagnosis(),
            $path === '/admin/kostenmatrix' && $method === 'GET' => $this->costMatrixAdmin('', $method),
            $path === '/admin/kostenmatrix/download' && $method === 'GET' => $this->costMatrixAdmin('download', $method),
            (bool) preg_match('#^/admin/kostenmatrix/(hochladen|aktivieren)$#', $path, $m) && $method === 'POST' => $this->costMatrixAdmin($m[1], $method),
            $path === '/admin/system' && $method === 'GET' => $this->systemPage(),
            $path === '/admin/benutzer' && $method === 'GET' => $this->usersPage(),
            $path === '/admin/identity-access' && $method === 'GET' => $this->iamAdmin('', $method),
            (bool) preg_match('#^/admin/identity-access/(mapping|matrix|rollback)$#', $path, $m) && $method === 'POST' => $this->iamAdmin($m[1], $method),
            str_starts_with($path, '/auth/agent') => $this->agentAuth($path, $method),
            (bool) preg_match('#^/admin/agent-benutzer(?:/(\d{1,9})/([a-z]+))?$#', $path, $am) => $this->agentUsersAdmin($method, isset($am[1]) ? (int) $am[1] : 0, $am[2] ?? ''),
            $path === '/admin/nutzung' && $method === 'GET' => $this->usagePage(),
            $path === '/audit' && $method === 'GET' => $this->auditPage(),
            $path === '/audit/export.csv' && $method === 'GET' => $this->auditExport(),
            default => $this->notFound(),
        };
    }

    /* ---------------- Admin und Audit ---------------- */

    /** GET /admin/cockpit/diagnose.json: bereinigter Diagnoseexport der Runtime-Bewertung (ADR-CONNECT-021). Nur Bewertungsfelder, keine Zugangsdaten, Schl�ssel oder Umgebungswerte. */
    private function cockpitDiagnosis(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('control.view')) {
            $this->audit()->log('cockpit.diagnosis', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Daf�r fehlt dir eine Rolle.');
            return;
        }
        $data = (new \BlogSite\Connect\Cockpit(Db::pdo(), $this->clock()))->data('24h');
        $rt = array_map(static fn($r) => ['assessment' => $r['assessment'], 'health' => $r['health'], 'version' => $r['version'], 'reportedAt' => $r['reported_at']], $data['runtimes']);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="blogsite-runtime-diagnose.json"');
        header('Cache-Control: no-store');
        echo json_encode(['schemaVersion' => 2, 'generatedAt' => $data['generated_at'], 'runtimes' => $rt], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /** POST /admin/cockpit/zuruecksetzen: aktuellen Stand gemeldeter Fehler quittieren (ADR-UX-002); löscht nichts, neue Fehler erscheinen wieder. */
    private function cockpitReset(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('workload.manage')) {
            $this->audit()->log('cockpit.reset', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        if (!$this->limiter()->allow('connect-admin', $id->oid, 30, 60)) {
            $this->plain(429, 'Zu viele Aktionen.');
            return;
        }
        $ack = new \BlogSite\Connect\CockpitAck(Db::pdo(), $this->clock());
        $n = $ack->reset($ack->currentRaw(), $id->oid);
        $this->audit()->log('cockpit.reset', 'success', $id->oid, null, (string) $n);
        $_SESSION['flash'] = ['message' => 'Cockpit zurückgesetzt: der aktuelle Stand gemeldeter Fehler gilt als gesehen. Neue Fehler erscheinen wieder.', 'ok' => true];
        $this->redirect(($_POST['back'] ?? '') === 'monitoring' ? '/admin/monitoring' : '/admin');
    }

    private function adminHome(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('control.view')) {
            $this->audit()->log('access.admin', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $period = is_string($_GET['zeitraum'] ?? null) ? $_GET['zeitraum'] : '24h';
        $data = (new \BlogSite\Connect\Cockpit(Db::pdo(), $this->clock()))->data($period);
        try {
            $data['enrichment'] = (new \BlogSite\Catalog\EnrichmentMonitor(Db::pdo(), $this->clock()))->summary(7);
        } catch (\Throwable) {
            $data['enrichment'] = null; // Migration 055 noch nicht angewandt: Abschnitt entfällt
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $this->render('cockpit', 'Cockpit', ['identity' => $id, 'csrf' => Session::csrfToken(), 'd' => $data, 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'canReset' => $id->can('workload.manage')]);
    }

    private function systemPage(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('admin')) {
            $this->audit()->log('access.admin', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pdo = Db::pdo();
        $applied = $pdo->query('SELECT name FROM schema_migrations')->fetchAll(\PDO::FETCH_COLUMN);
        $files = array_map('basename', glob(dirname(__DIR__) . '/migrations/*.sql') ?: []);
        $one = static fn(string $sql): array => $pdo->query($sql)->fetch();
        $a = $one('SELECT COUNT(*) AS n, COALESCE(SUM(enabled), 0) AS on_ FROM agents');
        $m = $one('SELECT COUNT(*) AS n, COALESCE(SUM(enabled), 0) AS on_ FROM mcp_servers');
        $system = ['php' => PHP_VERSION, 'tz' => (string) Env::get('APP_TIMEZONE', 'Europe/Berlin'), 'applied' => count($applied), 'pending' => array_values(array_diff($files, $applied)), 'retention' => \BlogSite\Security\AuditRetention::days(Env::get('AUDIT_RETENTION_DAYS')),
            'agents' => (int) $a['n'], 'agents_on' => (int) $a['on_'], 'mcp' => (int) $m['n'], 'mcp_on' => (int) $m['on_'],
            'review' => (new \BlogSite\Agents\Monitor($pdo, $this->clock(), $this->tz()))->reviewSummary(),
            'secrets' => array_merge((new \BlogSite\Security\SecretInventory(static fn(string $k) => Env::get($k), dirname(__DIR__) . '/public', $this->clock()))->check(), (new \BlogSite\Connect\ConnectService($pdo, $this->clock()))->expiryItems())];
        $this->render('system', 'Systemzustand', ['identity' => $id, 'csrf' => Session::csrfToken(), 'system' => $system]);
    }

    private function agentUsers(): \BlogSite\Identity\AgentUsers
    {
        $from = (string) (Env::get('SECURITY_MAIL_FROM') ?: Env::get('NOTIFY_MAIL_FROM'));
        $domains = array_values(array_filter(array_map('trim', explode(',', strtolower((string) Env::get('SECURITY_MAIL_DOMAINS', 'brors.net'))))));
        return new \BlogSite\Identity\AgentUsers(Db::pdo(), $this->clock(), \BlogSite\Agents\MailerFactory::fromEnv(), $from, $this->secret(), rtrim((string) Env::get('APP_URL', ''), '/'), $domains);
    }

    /** Anmeldeseiten der Agent-Benutzer (ADR-IAM-012/013): Passwort, E-Mail-Code, Einladung, Passwort zurücksetzen. Öffentlich erreichbar, aber ohne Konto nutzlos. */
    private function agentAuth(string $path, string $method): void
    {
        if (Env::get('AGENT_LOGIN_OFF', '') === '1') { // abschaltbar, wenn kein Agent-Konto genutzt wird
            $this->notFound();
            return;
        }
        $this->session();
        header('Referrer-Policy: no-referrer');
        $svc = $this->agentUsers();
        $lim = $this->limiter();
        $subj = $lim->subject();
        $audit = $this->audit();
        $page = function (string $view, array $v = []) use ($svc): void {
            $this->render('agent-auth', 'Anmeldung', $v + ['view' => $view, 'csrf' => Session::csrfToken(), 'identity' => null]);
        };
        $post = $method === 'POST';
        if ($post && !Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage. Lade die Seite neu.');
            return;
        }
        $str = static fn(string $k, int $max = 300): string => is_string($_POST[$k] ?? null) ? substr((string) $_POST[$k], 0, $max) : '';
        $wait = 'Zu viele Versuche. Bitte warte einige Minuten.';
        switch ($path) {
            case '/auth/agent':
                if (!$post) {
                    $q = static fn(string $k): string => is_string($_GET[$k] ?? null) ? substr((string) $_GET[$k], 0, 200) : '';
                    $limited = !$lim->allow('agent-begin', $subj, 30, 900);
                    $rid = $limited ? null : $svc->begin((int) $q('rt'), $q('state'), $q('challenge'), $q('redirect'));
                    if ($rid === null) { // Grund nur ins Audit (keine Details nach außen, damit nichts über Verbindungen verraten wird)
                        $audit->log('agent.login.begin', 'failure', null, null, $limited ? 'rate_limited' : (string) $svc->lastBeginFailure . ' rt=' . (int) $q('rt'));
                        $page('invalid', ['reason' => $limited ? 'rate_limited' : (string) $svc->lastBeginFailure]);
                        return;
                    }
                    $page('login', ['rid' => $rid]);
                    return;
                }
                $rid = $str('rid', 40);
                $email = strtolower(trim($str('email', 190)));
                if (!$lim->allow('agent-login-ip', $subj, 20, 900) || !$lim->allow('agent-login-acct', hash('sha256', $email), 8, 900)) {
                    $page('login', ['rid' => $rid, 'error' => $wait]);
                    return;
                }
                if ($svc->password($rid, $email, $str('password', 220))) {
                    $audit->log('agent.login.password', 'success', null, null, 'h=' . substr(hash('sha256', $email), 0, 8));
                    if ($svc->lastNotAssigned) { // bewusst gleiche Antwort nach außen; nur das Audit nennt den Grund
                        $audit->log('agent.login.mail', 'failure', null, null, 'not_assigned');
                    }
                    if ($svc->lastCodeMailOk === false) { // Passwort stimmt: der Hinweis verrät nichts über fremde Konten
                        $audit->log('agent.login.mail', 'failure', null, null, 'send_failed');
                        $page('code', ['rid' => $rid, 'error' => 'Der Sicherheitscode konnte nicht per E-Mail versendet werden. Bitte informiere einen Administrator (Maildienst und Absender prüfen).']);
                        return;
                    }
                    $page('code', ['rid' => $rid]);
                    return;
                }
                $audit->log('agent.login.password', 'failure', null, null, 'h=' . substr(hash('sha256', $email), 0, 8));
                $page('login', ['rid' => $rid, 'error' => 'E-Mail-Adresse oder Passwort stimmt nicht.']);
                return;
            case '/auth/agent/code':
                if (!$post) {
                    $this->redirect('/auth/agent');
                    return;
                }
                $rid = $str('rid', 40);
                if (!$lim->allow('agent-code', $subj, 30, 900)) {
                    $page('code', ['rid' => $rid, 'error' => $wait]);
                    return;
                }
                if (($_POST['neu'] ?? '') === '1') {
                    $ok = $svc->resendCode($rid);
                    if ($svc->lastCodeMailOk === false) {
                        $audit->log('agent.login.mail', 'failure', null, null, 'send_failed');
                        $page('code', ['rid' => $rid, 'error' => 'Der Sicherheitscode konnte nicht per E-Mail versendet werden. Bitte informiere einen Administrator (Maildienst und Absender prüfen).']);
                        return;
                    }
                    $page('code', ['rid' => $rid, 'info' => $ok ? 'Ein neuer Code wurde gesendet.' : 'Es konnte kein neuer Code erzeugt werden. Starte die Anmeldung neu.']);
                    return;
                }
                $to = $svc->verifyCode($rid, $str('code', 20));
                if ($to !== null) {
                    $audit->log('agent.login.code', 'success');
                    // Kein 303 vom Formular aus: form-action 'self' blockiert Weiterleitungen auf die lokale Agent-Adresse stillschweigend.
                    $page('continue', ['to' => $to]);
                    return;
                }
                $audit->log('agent.login.code', 'failure', null, null, (string) $svc->lastCodeFailure);
                $why = (string) $svc->lastCodeFailure;
                $msg = match (true) {
                    $why === 'expired' => 'Der Code ist abgelaufen. Fordere unten einen neuen Code an.',
                    $why === 'attempts' => 'Zu viele falsche Eingaben für diesen Code. Fordere unten einen neuen Code an.',
                    $why === 'stage_issued' => 'Dieser Code wurde bereits verwendet. Starte die Anmeldung in der Agent-Oberfläche neu.',
                    $why === 'no_request' => 'Die Anmeldung ist abgelaufen. Starte sie in der Agent-Oberfläche neu.',
                    default => 'Der Code ist falsch. Verwende den Code aus der neuesten E-Mail.',
                };
                $page('code', ['rid' => $rid, 'error' => $msg]);
                return;
            case '/auth/agent/einladung':
            case '/auth/agent/passwort-neu':
                $purpose = $path === '/auth/agent/einladung' ? 'invite' : 'reset';
                $tok = is_string($post ? ($_POST['t'] ?? null) : ($_GET['t'] ?? null)) ? substr((string) ($post ? $_POST['t'] : $_GET['t']), 0, 100) : '';
                $u = $tok !== '' && $lim->allow('agent-token', $subj, 30, 900) ? $svc->tokenUser($tok, $purpose) : null;
                if ($u === null) {
                    $page('invalid');
                    return;
                }
                if ($post) {
                    $pw = $str('password', 220);
                    $err = $pw !== $str('password2', 220) ? 'Die beiden Passwörter stimmen nicht überein.' : \BlogSite\Identity\AgentUsers::passwordProblem($pw, (string) $u['email']);
                    if ($err === null && $svc->setPassword($tok, $purpose, $pw)) {
                        $audit->log('agent.password.set', 'success', null, 'au-' . $u['id'], $purpose);
                        $page('done');
                        return;
                    }
                    $page('password', ['t' => $tok, 'purpose' => $purpose, 'error' => $err ?? 'Der Link ist nicht mehr gültig.']);
                    return;
                }
                $page('password', ['t' => $tok, 'purpose' => $purpose]);
                return;
            case '/auth/agent/passwort-vergessen':
                if ($post) {
                    if ($lim->allow('agent-reset-ip', $subj, 5, 900) && $lim->allow('agent-reset-acct', hash('sha256', strtolower($str('email', 190))), 3, 900)) {
                        $svc->requestReset($str('email', 190));
                        $audit->log('agent.password.reset_request', 'success');
                    }
                    $page('reset_sent');
                    return;
                }
                $page('reset');
                return;
        }
        $this->notFound();
    }

    /** Verwaltung der Agent-Benutzer (ADR-IAM-014). */
    private function agentUsersAdmin(string $method, int $uid, string $verb): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('agentusers.manage')) {
            $this->audit()->log('access.agentusers', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $svc = $this->agentUsers();
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('agentusers-admin', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            try {
                $msg = 'Gespeichert.';
                if ($uid === 0) {
                    $runtimes = [];
                    foreach ((array) ($_POST['rt'] ?? []) as $c => $role) {
                        if (is_string($role) && $role !== '') {
                            $runtimes[(int) $c] = $role;
                        }
                    }
                    $r = $svc->invite((string) ($_POST['email'] ?? ''), (string) ($_POST['name'] ?? ''), ($_POST['lang'] ?? 'de') === 'en' ? 'en' : 'de', $runtimes, $id->oid);
                    $msg = $r['sent'] ? 'Einladung gesendet.' : 'Konto angelegt, aber die Einladung konnte nicht gesendet werden (Maildienst und Absender prüfen). Du kannst sie später erneut senden.';
                } elseif ($verb === 'sperren' || $verb === 'entsperren') {
                    $svc->setLocked($uid, $verb === 'sperren');
                } elseif ($verb === 'sitzungen') {
                    $svc->revokeSessions($uid);
                    $msg = 'Alle Sitzungen dieses Kontos enden mit der nächsten Synchronisation der Runtimes.';
                } elseif ($verb === 'einladung') {
                    $msg = $svc->resend($uid) ? 'Nachricht gesendet.' : 'Nachricht konnte nicht gesendet werden.';
                } elseif ($verb === 'entfernen') {
                    $svc->remove($uid);
                    $msg = 'Konto entfernt.';
                } elseif ($verb === 'zuordnen') {
                    $svc->assign($uid, (int) ($_POST['connection'] ?? 0), (string) ($_POST['role'] ?? ''));
                } elseif ($verb === 'abziehen') {
                    $svc->unassign($uid, (int) ($_POST['connection'] ?? 0));
                }
                $this->audit()->log('agentusers.' . ($verb ?: 'invite'), 'success', $id->oid, $uid > 0 ? 'au-' . $uid : null);
                $_SESSION['flash'] = ['message' => $msg, 'ok' => true];
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            $back = (string) ($_POST['back'] ?? '');
            $this->redirect(preg_match('#^/admin/verbindungen/\d{1,9}$#', $back) === 1 ? $back : '/admin/agent-benutzer'); // Rückkehr zur Verbindungsseite, von der die Zuordnung kam
            return;
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $this->render('agent-benutzer', 'Agent-Benutzer', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'users' => $svc->users(),
            'runtimes' => (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->runtimes(), 'roles' => \BlogSite\Identity\AgentUsers::ROLES, 'mailReady' => $svc->senderAllowed()]);
    }

    private function usersPage(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('admin')) {
            $this->audit()->log('access.users', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $role = is_string($_GET['rolle'] ?? null) && in_array($_GET['rolle'], \BlogSite\Auth\Authorization::ROLES, true) ? $_GET['rolle'] : '';
        $users = (new \BlogSite\Auth\UserDirectory(Db::pdo(), $this->clock()))->list($role);
        $this->render('benutzer', 'Benutzer', ['identity' => $id, 'csrf' => Session::csrfToken(), 'users' => $users, 'role' => $role, 'roles' => \BlogSite\Auth\Authorization::ROLES]);
    }

    private function auditFilter(): array
    {
        $filter = [];
        foreach (['type', 'outcome', 'actor', 'from', 'to'] as $k) {
            $filter[$k] = is_string($_GET[$k] ?? null) ? trim($_GET[$k]) : '';
        }
        return $filter;
    }

    private function auditExport(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('audit.read')) {
            $this->audit()->log('access.audit_export', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        if (!$this->limiter()->allow('audit-export', $id->oid, 5, 60)) {
            $this->plain(429, 'Zu viele Exporte.');
            return;
        }
        $filter = $this->auditFilter();
        $this->audit()->log('audit.export', 'success', $id->oid, null, substr(http_build_query(array_filter($filter, static fn($v) => $v !== '')), 0, 190));
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="audit-' . gmdate('Ymd-His') . '.csv"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF"); // BOM für Excel
        $cols = ['id', 'at_utc', 'type', 'outcome', 'actor_oid', 'object_id', 'ip_hash', 'detail'];
        fputcsv($out, $cols, ';', '"', '');
        foreach ((new \BlogSite\Security\AuditReader(Db::pdo()))->export($filter) as $row) {
            fputcsv($out, array_map(static fn($c) => \BlogSite\Security\AuditReader::csvCell($row[$c]), $cols), ';', '"', '');
        }
        fclose($out);
    }

    /** Reichweite und Nutzung (ADR-PUBLIC-004): nur aggregierte Zähler, nur lesend. */
    private function usagePage(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('audit.read')) {
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pdo = Db::pdo();
        $this->render('nutzung', 'Reichweite und Nutzung', ['identity' => $id, 'csrf' => Session::csrfToken(), 'enabled' => \BlogSite\Usage::enabled(), 'days' => 30, 'totals' => \BlogSite\Usage::totals($pdo, 30), 'daily' => \BlogSite\Usage::daily($pdo, 'article', 30)]);
    }

    private function auditPage(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('audit.read')) {
            $this->audit()->log('access.audit', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $filter = $this->auditFilter();
        $before = isset($_GET['before']) && is_string($_GET['before']) && ctype_digit($_GET['before']) && strlen($_GET['before']) <= 18 ? (int) $_GET['before'] : null;
        $reader = new \BlogSite\Security\AuditReader(Db::pdo());
        $res = $reader->search($filter, $before);
        $this->audit()->log('audit.view', 'success', $id->oid, null, null); // das Lesen des Audits wird selbst protokolliert
        $this->render('audit', 'Audit', ['identity' => $id, 'csrf' => Session::csrfToken(), 'filter' => $filter, 'rows' => $res['rows'], 'next' => $res['next'], 'summary' => $reader->summary($this->clock()())]);
    }

    /* ---------------- Agenten (P4) ---------------- */

    private function clock(): \Closure
    {
        return static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function tz(): \DateTimeZone
    {
        return new \DateTimeZone((string) Env::get('APP_TIMEZONE', 'Europe/Berlin'));
    }

    /** Verwaltung der Verbindungen. Nur Rolle agent.manage, CSRF, Audit; der Kopplungscode wird genau einmal angezeigt. */
    private function connectAdmin(?string $action, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can($method === 'POST' ? (preg_match('/^(vorschlag|umwandeln|benutzer|benutzer-entfernen):/', (string) $action) === 1 ? (preg_match('/^(vorschlag|umwandeln):/', (string) $action) === 1 ? 'workload.manage' : 'runtime.manage') : 'runtime.manage') : 'control.view')) {
            $this->audit()->log('access.connect', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Daf�r fehlt dir eine Rolle.');
            return;
        }
        $svc = new \BlogSite\Connect\ConnectService(Db::pdo(), $this->clock());
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ung�ltige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('connect-admin', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            $flash = ['message' => 'Aktion nicht m�glich.', 'ok' => false];
            try {
                [$verb, $arg] = $action === null ? ['neu', ''] : explode(':', $action);
                if ($verb === 'neu') {
                    $r = $svc->begin((string) ($_POST['name'] ?? ''), (string) ($_POST['type'] ?? ''), array_map('strval', (array) ($_POST['scopes'] ?? [])), $id->oid);
                    $this->audit()->log('connect.create', 'success', $id->oid, (string) $r['id']);
                    $_SESSION['connect_code'] = ['id' => $r['id'], 'code' => $r['code'], 'expires' => $r['expires']]; // einmalige Anzeige
                    $flash = ['message' => 'Verbindung angelegt. Der Kopplungscode wird nur jetzt angezeigt.', 'ok' => true];
                } elseif ($verb === 'neu-koppeln') {
                    $r = $svc->repair((int) $arg);
                    $this->audit()->log('connect.repair', 'success', $id->oid, $arg);
                    $_SESSION['connect_code'] = ['id' => (int) $arg, 'code' => $r['code'], 'expires' => $r['expires']];
                    $flash = ['message' => 'Neue Kopplung vorbereitet. Alte Zertifikate sind verworfen.', 'ok' => true];
                } elseif ($verb === 'zuordnung') {
                    $svc->setOwner((int) $arg, (string) ($_POST['owner_oid'] ?? ''), (string) ($_POST['origin'] ?? ''));
                    $this->audit()->log('connect.owner', 'success', $id->oid, $arg);
                    $_SESSION['flash'] = ['message' => 'Zuordnung gespeichert.', 'ok' => true];
                    $this->redirect('/admin/verbindungen/' . (int) $arg);
                    return;
                } elseif ($verb === 'funktionen') {
                    $svc->setScopes((int) $arg, array_map('strval', (array) ($_POST['scopes'] ?? [])));
                    $this->audit()->log('connect.scopes', 'success', $id->oid, $arg);
                    $_SESSION['flash'] = ['message' => 'Funktionen gespeichert. Sie gelten ab der nächsten Anfrage.', 'ok' => true];
                    $this->redirect('/admin/verbindungen/' . (int) $arg);
                    return;
                } elseif ($verb === 'vorschlag') {
                    $cfg = new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock());
                    $pid = (int) ($_POST['proposal'] ?? 0);
                    if (($_POST['do'] ?? '') === 'verwerfen') {
                        $cfg->rejectProposal($pid, (int) $arg);
                        $_SESSION['flash'] = ['message' => 'Vorschlag verworfen.', 'ok' => true];
                    } else {
                        $k = $cfg->adoptProposal($pid, (int) $arg, (string) ($_POST['kind'] ?? 'custom'), $id->oid);
                        $this->audit()->log('workload.adopt', 'success', $id->oid, $k, 'conn=' . (int) $arg);
                        $_SESSION['flash'] = ['message' => 'Als zentrale Komponente übernommen. Die Runtime wandelt ihre lokale Kopie bei der nächsten Synchronisation um, wenn sie unverändert ist.', 'ok' => true];
                    }
                    $this->redirect('/admin/verbindungen/' . (int) $arg);
                    return;
                } elseif ($verb === 'benutzer') {
                    (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->setUser((int) $arg, (string) ($_POST['oid'] ?? ''), (string) ($_POST['role'] ?? ''), $id->oid);
                    $this->audit()->log('runtime.user', 'success', $id->oid, $arg, (string) ($_POST['role'] ?? ''));
                    $_SESSION['flash'] = ['message' => 'Zugriff auf die lokale Oberfläche der Runtime gespeichert. Sie übernimmt ihn bei der nächsten Synchronisation.', 'ok' => true];
                    $this->redirect('/admin/verbindungen/' . (int) $arg);
                    return;
                } elseif ($verb === 'benutzer-entfernen') {
                    (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->removeUser((int) $arg, (string) ($_POST['oid'] ?? ''));
                    $this->audit()->log('runtime.user.remove', 'success', $id->oid, $arg);
                    $_SESSION['flash'] = ['message' => 'Zugriff entfernt. Er endet an der Runtime mit der nächsten Synchronisation.', 'ok' => true];
                    $this->redirect('/admin/verbindungen/' . (int) $arg);
                    return;
                } elseif ($verb === 'umwandeln') {
                    if (($_POST['confirm'] ?? '') !== '1') {
                        throw new \InvalidArgumentException('Bitte die Umwandlung ausdrücklich bestätigen.');
                    }
                    $k = (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->convertConnection((int) $arg, (int) ($_POST['target'] ?? 0), $id->oid);
                    $svc->revoke((int) $arg);
                    $this->audit()->log('connect.convert', 'success', $id->oid, $arg, $k);
                    $_SESSION['flash'] = ['message' => 'Umgewandelt: Die Komponente ist angelegt, aber noch deaktiviert. Ergänze Aufgabe und Anweisungen und aktiviere sie dann. Die alte Verbindung ist widerrufen.', 'ok' => true];
                    $this->redirect('/admin/komponenten/' . $k);
                    return;
                } elseif ($verb === 'bestaetigen') {
                    $ok = $svc->confirm((int) $arg);
                    $this->audit()->log('connect.confirm', $ok ? 'success' : 'denied', $id->oid, $arg);
                    $flash = ['message' => $ok ? 'Verbindung best�tigt und aktiv.' : 'Verbindung wartet nicht auf Best�tigung.', 'ok' => $ok];
                } elseif ($verb === 'aktiv') {
                    $svc->setEnabled((int) $arg, ($_POST['on'] ?? '') === '1');
                    $this->audit()->log('connect.toggle', 'success', $id->oid, $arg);
                    $flash = ['message' => 'Status ge�ndert.', 'ok' => true];
                } elseif ($verb === 'widerrufen') {
                    $svc->revoke((int) $arg);
                    $this->audit()->log('connect.revoke', 'success', $id->oid, $arg);
                    $flash = ['message' => 'Verbindung widerrufen. Sie wird sofort abgelehnt.', 'ok' => true];
                } elseif ($verb === 'loeschen') {
                    $svc->remove((int) $arg);
                    $this->audit()->log('connect.delete', 'success', $id->oid, $arg);
                    $flash = ['message' => 'Verbindung entfernt.', 'ok' => true];
                }
            } catch (\InvalidArgumentException $e) {
                $flash = ['message' => $e->getMessage(), 'ok' => false];
            }
            $_SESSION['flash'] = $flash;
            $this->redirect('/admin/verbindungen');
            return;
        }
        if ($action !== null && str_starts_with($action, 'detail:')) {
            $d = $svc->diagnose((int) substr($action, 7));
            if ($d === null) {
                $this->plain(404, 'Verbindung nicht gefunden.');
                return;
            }
            $message = $_SESSION['flash'] ?? null;
            unset($_SESSION['flash']);
            $this->render('verbindung-detail', 'Verbindung: ' . $d['conn']['name'], ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true, 'rtMetrics' => (static fn($s) => $s ? end($s) : null)((new \BlogSite\Connect\Metrics(Db::pdo(), $this->clock()))->series((int) $d['conn']['id'], '1h')), 'rtWorkloads' => (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->workloadsOf((int) $d['conn']['id']), 'proposals' => (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->proposals((int) $d['conn']['id']), 'runtimes' => (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->runtimes(), 'knownUsers' => (new \BlogSite\Auth\UserDirectory(Db::pdo(), $this->clock()))->list(''), 'access' => (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->runtimeAccess((int) $d['conn']['id']), 'agentAccounts' => $this->agentUsers()->users(), 'rtConfig' => (new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock()))->runtimeConfig((int) $d['conn']['id'])] + $d);
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        $code = $_SESSION['connect_code'] ?? null;
        unset($_SESSION['flash'], $_SESSION['connect_code']); // Code nur einmal
        $this->render('verbindungen', 'Verbindungen', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true, 'code' => $code, 'items' => $svc->list(), 'expiry' => $svc->expiryItems()]);
    }

    /** Komponenten (Workloads) zentral verwalten (ADR-PLATFORM-002/004/005): Rolle agent.manage, CSRF, Audit. Konfiguration ohne Geheimnisse; Ausführung bleibt auf der Runtime. */
    private function componentsAdmin(string $verb, string $key, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can($method === 'POST' ? (in_array($verb, ['aktiv', 'ausfuehren', 'synchronisieren'], true) ? 'workload.operate' : 'workload.manage') : 'control.view')) {
            $this->audit()->log('access.components', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $cfg = new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock());
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('connect-admin', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            if ($verb === 'vorschau') { // Testlauf-Vorschau: nur lesend, keine KI, nichts gespeichert
                $keys = array_values(array_filter((array) ($_POST['catalogs_pick'] ?? []), static fn($x) => is_string($x) && preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $x) === 1));
                $_SESSION['old_form'] = array_intersect_key($_POST, array_flip(['name', 'task', 'instructions', 'component', 'rs_type', 'rs_depth', 'rs_period', 'rs_mode', 'rs_output', 'rs_budget', 'rs_deeplinks'])) + ['catalogs_pick' => $keys];
                try {
                    $prof = \BlogSite\Connect\ResearchProfile::validate(\BlogSite\Connect\ResearchProfile::fromForm($_POST));
                    $_SESSION['research_preview'] = $keys === [] ? null : (new \BlogSite\Research\ResearchPreview(Db::pdo(), $this->clock()))->compute($keys, $prof);
                    $_SESSION['flash'] = $keys === [] ? ['message' => 'Für die Vorschau mindestens einen Catalog wählen.', 'ok' => false] : null;
                } catch (\InvalidArgumentException $e) {
                    $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
                }
                $this->redirect('/admin/komponenten/neu?modus=' . (($_POST['modus'] ?? '') === 'experte' ? 'experte' : 'assistent') . '&typ=research#wiz-vorschau');
                return;
            }
            $to = '/admin/komponenten';
            try {
                if ($verb === 'neu' || $verb === 'speichern') {
                    $post = $_POST;
                    $post['dname'] = trim((string) ($post['dname'] ?? '')) !== '' ? $post['dname'] : (string) ($post['name'] ?? '');
                    $post['name'] = trim((string) ($post['name'] ?? '')) !== '' ? $post['name'] : (string) $post['dname'];
                    foreach (['monitor_url' => 'monitor_url_pick'] as $f => $pk) {
                        if (trim((string) ($post[$f] ?? '')) === '' && is_string($post[$pk] ?? null)) {
                            $post[$f] = $post[$pk];
                        }
                    }
                    if (is_string($post['schedule_preset'] ?? null)) { // Assistent: einfache Zeitplan-Auswahl
                        $post = \BlogSite\Connect\ComponentPresets::schedulePreset($post['schedule_preset']) + $post;
                    }
                    $prof = (string) ($post['provider_profile'] ?? '');
                    if ($prof === 'mock' || $prof === 'direct') { // Pseudo-Profile ohne Schlüssel: Testbetrieb bzw. Text direkt übernehmen
                        $post['provider'] = $prof;
                        $post['provider_profile'] = '';
                    } elseif ($prof !== '' && trim((string) ($post['provider'] ?? '')) === '') {
                        foreach ($cfg->providers() as $pr) {
                            if ($pr['name'] === $prof) {
                                $post['provider'] = (string) $pr['provider'];
                            }
                        }
                    }
                    $key = $verb === 'neu' ? (trim((string) ($_POST['key'] ?? '')) !== '' ? (string) $_POST['key'] : \BlogSite\Connect\ComponentPresets::keyFrom((string) $post['name'])) : $key;
                    $kind = $verb === 'neu' ? ((string) ($_POST['kind'] ?? '') !== '' ? (string) $_POST['kind'] : (\BlogSite\Connect\ComponentPresets::KIND[(string) ($post['component'] ?? '')] ?? 'custom')) : (string) ($cfg->workload($key)['w']['kind'] ?? '');
                    $post['recipient_keys'] = $cfg->recipientKeys(array_map('intval', (array) ($_POST['recipient_ids'] ?? [])));
                    $def = \BlogSite\Connect\ConfigService::definitionFromForm($post);
                    $known = [];
                    foreach ((new \BlogSite\Agents\McpServers(Db::pdo(), $this->clock()))->all() as $srv) {
                        foreach ($srv['enabled'] ? (array) $srv['tools'] : [] as $tn) {
                            $known[] = $srv['name'] . '/' . $tn;
                        }
                    }
                    $known = array_merge($known, array_keys((new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->reportedTools()));
                    $def = \BlogSite\Connect\ConfigService::validateDefinition($def);
                    $problems = \BlogSite\Connect\ComponentPresets::problems($def, $cfg->providers(), $known);
                    if ($problems) {
                        $_SESSION['old_form'] = array_intersect_key($_POST, array_flip(['name', 'task', 'instructions', 'component', 'monitor_url']));
                        throw new \InvalidArgumentException('Die Komponente wurde nicht angelegt, weil sie so nicht laufen würde: ' . implode(' ', $problems));
                    }
                    $r = $cfg->saveWorkload($key, $kind, (string) ($_POST['name'] ?? $def['name']), $def, $id->oid);
                    $this->audit()->log('workload.save', 'success', $id->oid, $key, 'v' . $r['version']);
                    $_SESSION['flash'] = ['message' => $r['created'] ? 'Komponente angelegt. Sie läuft erst nach der Zuweisung an eine Runtime.' : 'Gespeichert (Version ' . $r['version'] . '). Die Runtime übernimmt sie bei der nächsten Synchronisation.', 'ok' => true];
                    $to = '/admin/komponenten/' . $key;
                } else {
                    $w = $cfg->workload($key);
                    if ($w === null) {
                        $this->plain(404, 'Komponente nicht gefunden.');
                        return;
                    }
                    $wid = (int) $w['w']['id'];
                    $to = '/admin/komponenten/' . $key;
                    if ($verb === 'zuweisen') {
                        $state = $cfg->assign($wid, (int) ($_POST['connection'] ?? 0), ($_POST['force'] ?? '') === '1');
                        $this->audit()->log('workload.assign', 'success', $id->oid, $key, $state);
                        $_SESSION['flash'] = ['message' => ['active' => 'Zugewiesen. Die Runtime übernimmt die Komponente bei der nächsten Synchronisation.', 'pending' => 'Übergabe gestartet: Die bisherige Runtime beendet zuerst den laufenden Lauf; erst danach startet die neue.', 'unchanged' => 'Bereits dieser Runtime zugewiesen.'][$state], 'ok' => true];
                    } elseif ($verb === 'abziehen') {
                        $cfg->unassign($wid, ($_POST['force'] ?? '') === '1');
                        $this->audit()->log('workload.unassign', 'success', $id->oid, $key);
                        $_SESSION['flash'] = ['message' => 'Die Runtime beendet die Komponente nach dem laufenden Lauf.', 'ok' => true];
                    } elseif ($verb === 'synchronisieren') { // Agent soll sofort synchronisieren (Befehl wird mit der nächsten Abfrage zugestellt)
                        $ds = $cfg->deployState($key);
                        if ($ds['conn'] <= 0) {
                            throw new \InvalidArgumentException($ds['reason']);
                        }
                        (new \BlogSite\Connect\AgentPush(Db::pdo(), $this->clock()))->enqueueCommand($ds['conn'], null, 'refresh_status', $id->oid);
                        $this->audit()->log('workload.sync_request', 'success', $id->oid, $key);
                        $_SESSION['flash'] = ['message' => 'Synchronisation angefordert. Der Agent holt das neue Paket bei seiner nächsten Abfrage (meist innerhalb weniger Sekunden); danach Seite neu laden.', 'ok' => true];
                        $to = '/admin/komponenten';
                    } elseif ($verb === 'ausfuehren') {
                        $ds = $cfg->deployState($key);
                        if (!$ds['ok']) { // nie einen Lauf mit veralteter Konfiguration anfordern
                            throw new \InvalidArgumentException($ds['reason']);
                        }
                        (new \BlogSite\Connect\AgentPush(Db::pdo(), $this->clock()))->enqueueCommand($ds['conn'], $key, 'run_now', $id->oid);
                        $this->audit()->log('workload.run_now', 'success', $id->oid, $key);
                        $_SESSION['flash'] = ['message' => 'Lauf angefordert. Die Runtime startet ihn bei der nächsten Synchronisation.', 'ok' => true];
                    } elseif ($verb === 'duplizieren') {
                        $nk = (string) ($_POST['new_key'] ?? '');
                        $cfg->duplicate($key, $nk, $id->oid);
                        $this->audit()->log('workload.duplicate', 'success', $id->oid, $key, $nk);
                        $_SESSION['flash'] = ['message' => 'Kopie angelegt. Sie ist keiner Runtime zugewiesen und läuft erst nach der Zuweisung.', 'ok' => true];
                        $to = '/admin/komponenten/' . $nk;
                    } elseif ($verb === 'archivieren') {
                        $cfg->archive($wid);
                        $this->audit()->log('workload.archive', 'success', $id->oid, $key);
                        $_SESSION['flash'] = ['message' => 'Komponente archiviert. Die Runtime beendet sie nach dem laufenden Lauf; die Historie bleibt erhalten.', 'ok' => true];
                        $to = '/admin/komponenten';
                    } elseif ($verb === 'loeschen') {
                        if (($_POST['confirm'] ?? '') !== '1') {
                            throw new \InvalidArgumentException('Bitte das Löschen bestätigen.');
                        }
                        $cfg->delete($wid, ($_POST['force'] ?? '') === '1');
                        $this->audit()->log('workload.delete', 'success', $id->oid, $key);
                        $_SESSION['flash'] = ['message' => 'Komponente „' . $key . '“ gelöscht. Eine Runtime, die sie noch lokal hält, entfernt sie beim nächsten Abgleich selbst.', 'ok' => true];
                        $to = '/admin/komponenten';
                    } elseif ($verb === 'wiederherstellen') {
                        $cfg->unarchive($wid);
                        $this->audit()->log('workload.unarchive', 'success', $id->oid, $key);
                        $_SESSION['flash'] = ['message' => 'Komponente wiederhergestellt (deaktiviert, nicht zugewiesen).', 'ok' => true];
                    } elseif ($verb === 'aktiv') {
                        $cfg->setEnabled($wid, ($_POST['on'] ?? '') === '1');
                        $this->audit()->log('workload.toggle', 'success', $id->oid, $key);
                        $_SESSION['flash'] = ['message' => 'Status geändert.', 'ok' => true];
                    }
                }
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
                $to = $verb === 'neu' ? '/admin/komponenten/neu?modus=' . (($_POST['modus'] ?? '') === 'experte' ? 'experte' : 'assistent') . '&typ=' . rawurlencode((string) ($_POST['component'] ?? '')) : $to;
            }
            $this->redirect($to);
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $common = ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true, 'runtimes' => $cfg->runtimes(), 'providers' => $cfg->providers(), 'mcpChoices' => (new \BlogSite\Agents\McpServers(Db::pdo(), $this->clock()))->all(), 'catalogChoices' => (new \BlogSite\Catalog\CatalogRepository(Db::pdo(), $this->clock()))->choices(), 'knownFeeds' => (new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->knownTargets()['feeds'], 'mcpReported' => (new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->reportedTools(), 'modelChecks' => $cfg->modelChecks(), 'recipientList' => $cfg->recipients()];
        if ($verb === 'assistent') {
            $old = $_SESSION['old_form'] ?? [];
            unset($_SESSION['old_form']);
            $preview = $_SESSION['research_preview'] ?? null;
            unset($_SESSION['research_preview']);
            $typ = (string) ($_GET['typ'] ?? '');
            $this->render('komponente-neu', 'Neue Komponente', $common + ['plainDefault' => $this->encPolicy()->isPlain('result_import'), 'modus' => ($_GET['modus'] ?? '') === 'experte' ? 'experte' : 'assistent', 'typ' => isset(\BlogSite\Connect\ComponentPresets::all()[$typ]) ? $typ : '', 'old' => $old, 'preview' => $preview]);
            return;
        }
        if ($key !== '') {
            $w = $cfg->workload($key);
            if ($w === null) {
                $this->plain(404, 'Komponente nicht gefunden.');
                return;
            }
            $this->render('komponente-detail', 'Komponente: ' . $w['w']['name'], $common + $w + ['hist' => $cfg->history($key), 'tokens' => $cfg->tokenStats($key)]);
            return;
        }
        $arch = ($_GET['archiv'] ?? '') === '1';
        $items = $cfg->listWorkloads($arch);
        $deploy = [];
        foreach ($arch ? [] : $items as $it) {
            if ($it['active_conn']) {
                $deploy[$it['workload_key']] = $cfg->deployState((string) $it['workload_key']);
            }
        }
        $this->render('komponenten', 'Komponenten', $common + ['items' => $items, 'archive' => $arch, 'deploy' => $deploy]);
    }

    /** Monitoring und Vollbild-Monitormodus (ADR-UX-006): nur lesend, nur gemeldete technische Zahlen. */
    private function monitoring(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('control.view')) {
            $this->audit()->log('access.monitoring', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $period = is_string($_GET['zeitraum'] ?? null) && isset(\BlogSite\Connect\Cockpit::PERIODS[$_GET['zeitraum']]) ? $_GET['zeitraum'] : '24h';
        $only = is_string($_GET['runtime'] ?? null) && ctype_digit($_GET['runtime']) ? (int) $_GET['runtime'] : 0;
        $monitor = ($_GET['modus'] ?? '') === 'monitor';
        $refresh = in_array((int) ($_GET['refresh'] ?? 30), [10, 30, 60], true) ? (int) ($_GET['refresh'] ?? 30) : 30;
        $clock = $this->clock();
        $d = (new \BlogSite\Connect\Cockpit(Db::pdo(), $clock))->data($period);
        $m = new \BlogSite\Connect\Metrics(Db::pdo(), $clock);
        $comp = is_string($_GET['komponente'] ?? null) && preg_match('/^[a-z0-9][a-z0-9-]{1,40}$/', $_GET['komponente']) === 1 ? $_GET['komponente'] : '';
        $prov = is_string($_GET['provider'] ?? null) && preg_match('/^[a-z0-9_-]{1,30}$/', $_GET['provider']) === 1 ? $_GET['provider'] : '';
        $by = (new \BlogSite\Connect\Cockpit(Db::pdo(), $clock))->jobsBy($period, $comp, $prov);
        $series = [];
        foreach ($d['runtimes'] as $r) {
            if ($only === 0 || $only === $r['id']) {
                $series[$r['id']] = $m->series((int) $r['id'], $period);
            }
        }
        $this->render('monitoring', 'Monitoring', ['identity' => $id, 'csrf' => Session::csrfToken(), 'd' => $d, 'series' => $series, 'only' => $only, 'monitor' => $monitor, 'refresh' => $refresh, 'by' => $by, 'comp' => $comp, 'prov' => $prov,
            'queue' => (new \BlogSite\Mcp\Jobs(Db::pdo(), $clock))->overview(), 'certs' => (new \BlogSite\Azure\AzureConnections(Db::pdo(), $clock))->expiring(30), 'catalogStatus' => (new \BlogSite\Catalog\CatalogRepository(Db::pdo(), $clock))->monitorOverview(), 'intel' => (new \BlogSite\Knowledge\KnowledgeRepository(Db::pdo(), $clock))->intelligence(gmdate('Y-m-d H:i:s', time() - 30 * 86400))]);
    }

    /** Öffentliche age-Empfängerschlüssel (ADR-UX-005): nie ein privater Schlüssel. */
    /** Kurz-URL-Schlüssel verwalten (ADR-PUBLIC-006): Klartext nur einmal nach dem Anlegen, danach nur der Hash. */
    private function shortLinksAdmin(string $method, int $revokeId, string $verb = '', string $code = ''): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('admin')) {
            $this->audit()->log('access.shortlinks', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pdo = Db::pdo();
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
                if ($verb === 'create') { // Kurzlink erstellen: über denselben Dienst wie die Seite selbst (ADR-PUBLIC-006)
                    $svc = \BlogSite\ShortLinks\ShortLinks::provider($pdo);
                    if ($svc === null) {
                        throw new \InvalidArgumentException('Der Kurz-URL-Dienst ist ausgeschaltet oder nicht vollständig eingerichtet (SHORTLINK_PROVIDER, APP_URL mit https).');
                    }
                    $opts = [];
                    if (trim((string) ($_POST['code'] ?? '')) !== '') {
                        $opts['code'] = strtolower(trim((string) $_POST['code']));
                    }
                    if (trim((string) ($_POST['expires'] ?? '')) !== '') {
                        $opts['expiresAt'] = trim((string) $_POST['expires']) . 'T23:59:59Z';
                    }
                    try {
                        $r = $svc->create((string) ($_POST['url'] ?? ''), $opts);
                    } catch (\RuntimeException $e) {
                        throw new \InvalidArgumentException($e->getMessage());
                    }
                    $this->audit()->log('shortlink.create', 'success', $id->oid, $r['code']);
                    $_SESSION['shortlink_new_link'] = $r['short'];
                    $_SESSION['flash'] = ['message' => $r['created'] ? 'Kurzlink erstellt.' : 'Für dieses Ziel gab es schon einen Kurzlink.', 'ok' => true];
                } elseif ($verb === 'off' || $verb === 'on') {
                    $n = \BlogSite\ShortLinks\ShortLinkAdmin::setActive($pdo, $code, $verb === 'on');
                    $this->audit()->log($verb === 'on' ? 'shortlink.activate' : 'shortlink.deactivate', 'success', $id->oid, $code);
                    $_SESSION['flash'] = ['message' => $n === 1 ? ($verb === 'on' ? 'Kurzlink aktiviert.' : 'Kurzlink deaktiviert.') : 'Kurzlink nicht gefunden oder schon im gewünschten Zustand.', 'ok' => $n === 1];
                } elseif ($verb === 'bulk') {
                    $codes = array_values(array_filter((array) ($_POST['codes'] ?? []), 'is_string'));
                    $on = ($_POST['do'] ?? '') === 'on';
                    $n = \BlogSite\ShortLinks\ShortLinkAdmin::bulk($pdo, $codes, $on);
                    $this->audit()->log($on ? 'shortlink.bulk_activate' : 'shortlink.bulk_deactivate', 'success', $id->oid, (string) $n);
                    $_SESSION['flash'] = ['message' => $n . ($on ? ' Kurzlinks aktiviert.' : ' Kurzlinks deaktiviert.'), 'ok' => true];
                } elseif ($revokeId > 0) {
                    $pdo->prepare('UPDATE short_link_keys SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')->execute([gmdate('Y-m-d H:i:s'), $revokeId]);
                    $this->audit()->log('shortlink.key_revoke', 'success', $id->oid, (string) $revokeId);
                    $_SESSION['flash'] = ['message' => 'Schlüssel widerrufen.', 'ok' => true];
                } else {
                    $k = \BlogSite\ShortLinks\ShortLinkApi::createKey($pdo, (string) ($_POST['label'] ?? ''), (int) ($_POST['max_per_day'] ?? 200));
                    $this->audit()->log('shortlink.key_create', 'success', $id->oid, (string) $k['id']);
                    $_SESSION['shortlink_new_key'] = $k['key'];
                    $_SESSION['flash'] = ['message' => 'Schlüssel angelegt. Er wird nur jetzt einmal angezeigt.', 'ok' => true];
                }
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            $back = (string) ($_POST['back'] ?? '');
            $this->redirect(str_starts_with($back, '/admin/kurzlinks?') && !preg_match('/[\r\n\\\\]/', $back) ? $back : '/admin/kurzlinks');
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        $newKey = $_SESSION['shortlink_new_key'] ?? null;
        $newLink = $_SESSION['shortlink_new_link'] ?? null;
        unset($_SESSION['flash'], $_SESSION['shortlink_new_key'], $_SESSION['shortlink_new_link']);
        $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 200);
        $status = in_array($_GET['status'] ?? '', ['active', 'off'], true) ? (string) $_GET['status'] : 'all';
        $searchError = null;
        try {
            $found = \BlogSite\ShortLinks\ShortLinkAdmin::search($pdo, $q, $status, isset($_GET['c']) ? (string) $_GET['c'] : null);
        } catch (\InvalidArgumentException $e) {
            $found = ['rows' => [], 'next' => null, 'mode' => 'neueste'];
            $searchError = $e->getMessage();
        }
        $links = $found['rows'];
        $keys = $pdo->query('SELECT k.id, k.label, k.max_per_day, k.created_at, k.last_used_at, k.revoked_at, (SELECT COUNT(*) FROM short_links l WHERE l.key_id = k.id) AS links FROM short_link_keys k ORDER BY k.id DESC LIMIT 100')->fetchAll();
        $this->render('admin-kurzlinks', 'Kurz-URL', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true, 'keys' => $keys, 'newKey' => $newKey, 'newLink' => $newLink, 'links' => $links, 'searchError' => $searchError, 'next' => $found['next'], 'mode' => $found['mode'], 'q' => $q, 'status' => $status, 'cursor' => (string) ($_GET['c'] ?? ''), 'provider' => strtolower((string) Env::get('SHORTLINK_PROVIDER', 'local')), 'base' => rtrim((string) (Env::get('SHORTLINK_BASE_URL', '') ?: Env::get('APP_URL', '')), '/')]);
    }

    private function recipientsAdmin(string $method, int $rid, string $verb): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can($method === 'POST' ? 'workload.manage' : 'control.view')) {
            $this->audit()->log('access.recipients', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $cfg = new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock());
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
                if ($verb === 'stilllegen') {
                    $cfg->retireRecipient($rid);
                    $this->audit()->log('recipient.retire', 'success', $id->oid, (string) $rid);
                    $_SESSION['flash'] = ['message' => 'Empfänger stillgelegt. Bestehende Komponenten behalten ihn, bis du ihn ersetzt.', 'ok' => true];
                } elseif ($verb === 'rotieren') {
                    $n = $cfg->rotateRecipient($rid, (string) ($_POST['name'] ?? ''), (string) ($_POST['public_key'] ?? ''), $id->oid);
                    $this->audit()->log('recipient.rotate', 'success', $id->oid, (string) $rid, 'new ' . $n);
                    $_SESSION['flash'] = ['message' => 'Schlüssel ersetzt; betroffene Komponenten haben eine neue Version.', 'ok' => true];
                } else {
                    $cfg->addRecipient((string) ($_POST['name'] ?? ''), (string) ($_POST['public_key'] ?? ''), $id->oid);
                    $this->audit()->log('recipient.add', 'success', $id->oid);
                    $_SESSION['flash'] = ['message' => 'Empfänger angelegt.', 'ok' => true];
                }
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            $this->redirect('/admin/empfaenger');
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $this->render('empfaenger', 'Empfängerschlüssel', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true, 'items' => $cfg->recipients(), 'canManage' => $id->can('workload.manage')]);
    }

    /** Prüfsystem (ADR-PLATFORM-011): lesende Prüfungen bei einer Runtime anfordern und Ergebnisse mit Lösungshinweis zeigen. */
    private function probesAdmin(string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can($method === 'POST' ? 'workload.operate' : 'control.view')) {
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $probes = new \BlogSite\Connect\Probes(Db::pdo(), $this->clock());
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
                $probes->request((int) ($_POST['connection'] ?? 0), (string) ($_POST['type'] ?? ''), $_POST, $id->oid);
                $this->audit()->log('probe.request', 'success', $id->oid, (string) ($_POST['type'] ?? ''));
                $_SESSION['flash'] = ['message' => 'Prüfung angefordert. Das Ergebnis erscheint nach der nächsten Synchronisation der Runtime.', 'ok' => true];
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false] + (($_POST['back'] ?? '') === 'mcp' ? ['old' => ['name' => mb_substr((string) ($_POST['name'] ?? ''), 0, 80), 'url' => mb_substr((string) ($_POST['url'] ?? ''), 0, 300), 'connection' => (int) ($_POST['connection'] ?? 0)]] : []); // eingegebene Werte bleiben sichtbar (keine Zugangsdaten: Adresse mit Benutzer@ wird nicht übernommen)
                if (isset($_SESSION['flash']['old'])) { // nichts Geheimes in der Sitzung: ohne Benutzer@, Parameter und Fragment
                    $_SESSION['flash']['old']['url'] = preg_match('#//[^/]*@#', (string) $_SESSION['flash']['old']['url']) === 1 ? '' : (string) preg_replace('/[?#].*$/', '', (string) $_SESSION['flash']['old']['url']);
                }
            }
            $this->redirect(($_POST['back'] ?? '') === 'mcp' ? '/admin/agenten/mcp-quellen' : '/admin/pruefungen');
            return;
        }
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $cfg = new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock());
        $this->render('probes', 'Prüfungen', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true, 'runtimes' => $cfg->runtimes(), 'targets' => $probes->knownTargets(), 'rows' => $probes->recent(), 'types' => \BlogSite\Connect\Probes::TYPES]);
    }

    /** Azure-Verbindungen und Verarbeitungsgruppen (ADR-INFRA-008/009): nur Bezeichner und Zertifikat-Fingerabdrücke, keine Azure-Ressourcen werden angelegt. */
    private function azureAdmin(string $verb, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can($method === 'POST' ? 'runtime.manage' : 'control.view')) {
            $this->audit()->log('access.azure', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $az = new \BlogSite\Azure\AzureConnections(Db::pdo(), $this->clock());
        if ($verb === 'runtime-zertifikat') { // öffentliches Zertifikat der Runtime (nie ein Schlüssel)
            $cid = is_string($_GET['connection'] ?? null) ? (int) $_GET['connection'] : 0;
            $der = $cid > 0 ? $az->runtimeCertDer($cid) : null;
            if ($der === null) {
                $this->notFound();
                return;
            }
            $this->audit()->log('cert.download', 'success', $id->oid, 'runtime', substr(hash('sha256', $der), 0, 8));
            header('Content-Type: application/pkix-cert');
            header('Content-Disposition: attachment; filename="blogsite-runtime-' . $cid . '.cer"');
            header('Cache-Control: no-store');
            echo $der;
            return;
        }
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('connect-admin', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            $to = '/admin/azure';
            // Verbindungstest des BlogSite-Senders; legt das Ergebnis ab und setzt die Rückmeldung. @return bool bestanden
            $runTest = function (int $aid) use ($az): bool {
                $row = $az->get($aid);
                if ($row === null) {
                    throw new \InvalidArgumentException('Verbindung unbekannt.');
                }
                $qn = '';
                foreach ($az->groups() as $g) {
                    if ((int) $g['azure_id'] === $aid && $g['queue_name']) {
                        $qn = (string) $g['queue_name'];
                        break;
                    }
                }
                $steps = \BlogSite\Azure\AzureCheck::run($row, $qn, \BlogSite\Azure\QueueFactory::tokenFn($row), \BlogSite\Azure\QueueFactory::sender($row));
                $az->recordTest($aid, $steps);
                return !in_array(false, array_column($steps, 'ok'), true);
            };
            try {
                $p = static fn(string $k): string => trim((string) ($_POST[$k] ?? ''));
                if ($verb === 'verbindung') {
                    $aid = $az->save($p('name'), $p('tenant'), $p('subscription'), $p('rg'), $p('account'), $p('client'));
                    $to = '/admin/azure?id=' . $aid;
                    if ($p('then') === 'test') {
                        $good = $runTest($aid);
                        $_SESSION['flash'] = ['message' => $good ? 'Gespeichert. Verbindungstest bestanden.' : 'Gespeichert. Verbindungstest nicht bestanden: Details stehen unter „Verbindungstest“.', 'ok' => $good];
                        $to .= '#test';
                    } else {
                        $_SESSION['flash'] = ['message' => 'Azure-Verbindung gespeichert. Es wurde nichts in Azure angelegt – die Schritte stehen unten.', 'ok' => true];
                    }
                } elseif ($verb === 'gruppe') {
                    $az->saveGroup($p('name'), $p('description'), (int) $p('azure') ?: null, $p('queue'));
                    $_SESSION['flash'] = ['message' => 'Verarbeitungsgruppe gespeichert.', 'ok' => true];
                } elseif ($verb === 'mitglied') {
                    $az->setGroupMember((int) $p('group'), (int) $p('connection'), $p('on') === '1');
                    $_SESSION['flash'] = ['message' => 'Mitgliedschaft geändert. Die Runtime erhält die Queue mit der nächsten Konfiguration.', 'ok' => true];
                } elseif ($verb === 'identitaet') {
                    $aid = (int) $p('azure');
                    if ($p('cert') === '1') {
                        (new \BlogSite\Connect\AgentPush(Db::pdo(), $this->clock()))->enqueueCommand((int) $p('connection'), null, 'azure.cert', $id->oid);
                    } elseif ($p('revoke') === '1') {
                        $az->revokeIdentity($aid, (int) $p('connection'));
                    } else {
                        $az->planIdentity($aid, (int) $p('connection'), $p('client'));
                    }
                    $to = '/admin/azure?id=' . $aid;
                    $_SESSION['flash'] = ['message' => 'Runtime-Identität gespeichert.', 'ok' => true];
                } elseif ($verb === 'loeschen') {
                    $az->delete((int) $p('azure'));
                    $_SESSION['flash'] = ['message' => 'Azure-Verbindung entfernt (in Azure bleibt alles unverändert).', 'ok' => true];
                } elseif ($verb === 'gruppe-loeschen') {
                    $az->deleteGroup((int) $p('group'));
                    $_SESSION['flash'] = ['message' => 'Verarbeitungsgruppe entfernt (in Azure bleibt die Queue bestehen).', 'ok' => true];
                } elseif ($verb === 'test') {
                    $aid = (int) $p('azure');
                    $allOk = $runTest($aid);
                    $_SESSION['flash'] = ['message' => $allOk ? 'Verbindungstest bestanden. Ergebnis siehe unten.' : 'Verbindungstest nicht bestanden. Details und Hinweise stehen unten.', 'ok' => $allOk];
                    $to = '/admin/azure?id=' . $aid . '#test';
                } elseif ($verb === 'runtime-test') {
                    (new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->request((int) $p('connection'), 'azure', [], $id->oid);
                    $aid = (int) $p('azure');
                    $to = '/admin/azure?id=' . $aid . '#runtimes';
                    $_SESSION['flash'] = ['message' => 'Runtime-Test angefordert. Die Runtime führt ihn bei der nächsten Synchronisation aus; Ergebnis erscheint hier und unter „Prüfungen“.', 'ok' => true];
                }
                $this->audit()->log('azure.' . $verb, 'success', $id->oid);
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            $this->redirect($to);
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $sel = (int) ($_GET['id'] ?? 0);
        $groups = $az->groups();
        $queue = '';
        foreach ($groups as $g) {
            if ((int) $g['azure_id'] === $sel && $g['queue_name']) {
                $queue = (string) $g['queue_name'];
            }
        }
        $steps = $sel > 0 && $az->get($sel) && $queue !== '' ? $az->setupSteps($sel, $queue) : [];
        $cfg = new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock());
        $certRow = array_values(array_filter($this->certRows(), static fn($r) => $r['key'] === 'azure'))[0] ?? null;
        $connEdit = isset($_GET['bearbeiten']) ? $az->get((int) $_GET['bearbeiten']) : null;
        $groupEdit = null;
        foreach ($groups as $g) {
            if (isset($_GET['gruppe']) && $g['name'] === (string) $_GET['gruppe']) {
                $groupEdit = $g;
            }
        }
        $selRow = $sel > 0 ? $az->get($sel) : null;
        $lastProbe = [];
        foreach ((new \BlogSite\Connect\Probes(Db::pdo(), $this->clock()))->recent(60) as $pr) {
            if ($pr['type'] === 'azure' && !isset($lastProbe[$pr['runtime']])) {
                $lastProbe[$pr['runtime']] = $pr;
            }
        }
        $this->render('azure', 'Azure und Verarbeitungsgruppen', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true,
            'items' => $az->all(), 'groups' => $groups, 'runtimes' => $cfg->runtimes(), 'sel' => $sel, 'selRow' => $selRow, 'identities' => $sel > 0 ? $az->identities($sel) : [], 'steps' => $steps, 'cert' => $certRow,
            'connEdit' => $connEdit, 'groupEdit' => $groupEdit, 'membership' => $az->membership(), 'lastProbe' => $lastProbe, 'test' => $selRow && $selRow['last_test_json'] ? (json_decode((string) $selRow['last_test_json'], true) ?: []) : [], 'groupQueue' => $queue]);
    }

    /** Providerprofile (ADR-PLATFORM-008): Name, Anbieter, Modell, erlaubte Endpunkte, Kostenlimit und Secret-Referenz – nie ein Geheimnis. */
    private function providersAdmin(string $verb, string $name, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can($method === 'POST' ? 'workload.manage' : 'control.view')) {
            $this->audit()->log('access.providers', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $cfg = new \BlogSite\Connect\ConfigService(Db::pdo(), $this->clock());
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
                if ($verb === 'modelle') {
                    $cfg->requestModelDiscovery($name, (int) ($_POST['connection'] ?? 0), $id->oid);
                    $_SESSION['flash'] = ['message' => 'Abruf der Modellliste angefordert. Die Runtime holt ihn bei der nächsten Synchronisation ab und ruft die Liste mit dem lokalen Schlüssel ab (kostenlos, kein Modellaufruf).', 'ok' => true];
                } elseif ($verb === 'aktiv') {
                    $cfg->setProviderEnabled($name, ($_POST['on'] ?? '') === '1');
                    $_SESSION['flash'] = ['message' => 'Status geändert.', 'ok' => true];
                } else {
                    $ends = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($_POST['endpoints'] ?? '')) ?: [])));
                    $cost = trim((string) ($_POST['max_cost'] ?? ''));
                    $cfg->saveProvider((string) ($_POST['name'] ?? ''), (string) ($_POST['provider'] ?? ''), trim((string) ($_POST['model'] ?? '')) ?: null, $ends, trim((string) ($_POST['secret_ref'] ?? '')) ?: null, is_numeric($cost) ? (float) $cost : null);
                    $_SESSION['flash'] = ['message' => 'Providerprofil gespeichert. Den Schlüssel hinterlegst du lokal an der Runtime unter der angegebenen Referenz.', 'ok' => true];
                }
                $this->audit()->log('provider.save', 'success', $id->oid, $name !== '' ? $name : (string) ($_POST['name'] ?? ''));
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            $this->redirect('/admin/provider');
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $this->render('provider', 'KI-Provider', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true, 'items' => $cfg->providers(), 'runtimes' => $cfg->runtimes(), 'checks' => $cfg->modelChecks(), 'edit' => is_string($_GET['bearbeiten'] ?? null) && preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $_GET['bearbeiten']) === 1 ? $_GET['bearbeiten'] : '']);
    }

    /** @return array{method:string,uri:string,headers:array<string,string>,body:string}|null null = APP_URL fehlt (die Ziel-URI wird nie aus dem Host-Header abgeleitet) */
    private function connectRequest(string $method): ?array
    {
        $base = rtrim((string) Env::get('APP_URL', ''), '/');
        if ($base === '') {
            return null;
        }
        $headers = [];
        foreach (['content-digest' => 'HTTP_CONTENT_DIGEST', 'content-type' => 'CONTENT_TYPE', 'signature' => 'HTTP_SIGNATURE', 'signature-input' => 'HTTP_SIGNATURE_INPUT'] as $k => $srv) {
            if (isset($_SERVER[$srv]) && is_string($_SERVER[$srv])) {
                $headers[$k] = $_SERVER[$srv];
            }
        }
        return ['method' => $method, 'uri' => $base . (string) ($_SERVER['REQUEST_URI'] ?? '/'), 'headers' => $headers,
            'body' => (string) file_get_contents('php://input', false, null, 0, 13 * 1024 * 1024)];
    }

    private function connectVerifier(\PDO $pdo): \BlogSite\Connect\ConnectVerifier
    {
        return new \BlogSite\Connect\ConnectVerifier($pdo, $this->clock(), $this->audit(), $this->limiter());
    }

    private function connectApi(string $path, string $method): void
    {
        header('Content-Type: application/json; charset=utf-8');
        // Restriktives CORS: nur exakt eingetragene Origins einer Verbindung, nie "*", nie Credentials. Cookies spielen hier keine Rolle (Signatur).
        $origin = isset($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : null;
        if ($origin !== null) {
            header('Vary: Origin');
            if ((new \BlogSite\Connect\ConnectService(Db::pdo(), $this->clock()))->originAllowed($origin)) {
                header('Access-Control-Allow-Origin: ' . $origin);
                if ($method === 'OPTIONS') {
                    header('Access-Control-Allow-Methods: GET, POST');
                    header('Access-Control-Allow-Headers: content-type, content-digest, signature, signature-input');
                    header('Access-Control-Max-Age: 600');
                }
            }
        }
        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }
        $req = $this->connectRequest($method);
        if ($req === null) {
            http_response_code(503);
            echo '{"error":"not_configured"}';
            return;
        }
        $pdo = Db::pdo();
        $clock = $this->clock();
        $api = new \BlogSite\Connect\ConnectApi(new \BlogSite\Connect\ConnectService($pdo, $this->clock()), $this->connectVerifier($pdo), $this->audit(), $this->limiter(), $this->limiter()->subject(), new DraftRepository($pdo),
            new \BlogSite\Connect\AgentPush($pdo, $clock), static fn() => \BlogSite\Agents\Notifier::fromEnv($pdo, $clock)?->notifyNew(), $this->agentUsers(), new \BlogSite\Mcp\Jobs($pdo, $clock));
        [$status, $body] = $api->handle($path, $req);
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
    }

    /** Einstellungen (zuvor nur im Setup). Nur Rolle Admin, CSRF, Audit (nur Schlüsselnamen, nie Werte); DB-Zugangsdaten werden vor dem Speichern getestet. */
    private function settingsAdmin(string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('admin')) {
            $this->audit()->log('access.settings', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $writer = new \BlogSite\Setup\ConfigWriter($this->config . '/.env');
        $file = $writer->read();
        $guard = \BlogSite\Setup\ConfigGuard::ensure($this->config); // fehlende .htaccess-Sperren selbst wiederherstellen
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('settings-admin', $id->oid, 10, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            $r = \BlogSite\Admin\Settings::validate($_POST, $file);
            $flash = ['message' => 'Keine Änderungen.', 'ok' => true];
            if ($r['errors']) {
                $flash = ['message' => implode(' ', array_slice($r['errors'], 0, 3)), 'ok' => false];
                $_SESSION['flash_input'] = array_diff_key(array_filter($_POST, 'is_string'), ['csrf' => 1, 'DB_PASS' => 1, 'SMTP_PASS' => 1]); // Eingaben erhalten, nie das Passwort
            } elseif ($r['values']) {
                try {
                    if (array_intersect($r['changed'], \BlogSite\Admin\Settings::RISKY) && ($_POST['confirm_risky'] ?? '') !== '1') {
                        throw new \InvalidArgumentException('Anmeldung/URL ändern: bitte die Bestätigung ankreuzen – falsche Werte sperren die Anmeldung aus.');
                    }
                    if (array_filter($r['changed'], static fn($k) => str_starts_with($k, 'DB_'))) {
                        $merged = $r['values'] + $file;
                        try {
                            Db::test($merged);
                        } catch (\RuntimeException $e) {
                            throw new \InvalidArgumentException($e->getMessage() . ' Nichts wurde gespeichert.');
                        }
                    }
                    $writer->merge($r['values']);
                    $this->audit()->log('settings.save', 'success', $id->oid, null, implode(',', $r['changed']));
                    $flash = ['message' => count($r['values']) . ' Einstellung(en) gespeichert.', 'ok' => true];
                } catch (\InvalidArgumentException $e) {
                    $flash = ['message' => $e->getMessage(), 'ok' => false];
                }
            }
            $_SESSION['flash'] = $flash;
            $this->redirect('/admin/einstellungen');
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $local = is_file($this->config . '/.env.local') ? array_keys((new \BlogSite\Setup\ConfigWriter($this->config . '/.env.local'))->read()) : [];
        $values = [];
        foreach (array_keys(\BlogSite\Admin\Settings::FIELDS) as $k) {
            $values[$k] = \BlogSite\Admin\Settings::FIELDS[$k][2] === 'secret' ? '' : (string) Env::get($k, '');
        }
        $kept = $_SESSION['flash_input'] ?? [];
        unset($_SESSION['flash_input']);
        foreach ($kept as $k => $v) {
            if (isset($values[$k]) && \BlogSite\Admin\Settings::FIELDS[$k][2] !== 'secret') {
                $values[$k] = (string) $v;
            }
        }
        $secretSet = ['DB_PASS' => (Env::get('DB_PASS', '') ?? '') !== '', 'SMTP_PASS' => (Env::get('SMTP_PASS', '') ?? '') !== ''];
        $this->render('einstellungen', 'Einstellungen', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true, 'values' => $values, 'secretSet' => $secretSet, 'oauth' => ['connected' => (Env::get('MAIL_REFRESH_TOKEN', '') ?? '') !== '', 'account' => (string) Env::get('MAIL_OAUTH_ACCOUNT', ''), 'redirect' => rtrim((string) Env::get('APP_URL', ''), '/') . '/admin/oauth/mail/callback', 'ready' => \BlogSite\Agents\MailerFactory::delegatedAuth() !== null], 'shadowed' => array_values(array_intersect($local, array_keys(\BlogSite\Admin\Settings::FIELDS))), 'certs' => $this->certRows(), 'guard' => $guard, 'certDir' => realpath($this->config . '/certs') !== false, 'writable' => is_writable($this->config . '/.env') || (!is_file($this->config . '/.env') && is_writable($this->config))]);
    }

    /** OAuth-Anmeldung für den Mailversand (delegiert): start → Entra → callback speichert das Refresh-Token in config/.env (nie angezeigt). Nur Admin, State+PKCE, Audit. */
    private function mailOauth(string $step): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('admin')) {
            $this->audit()->log('access.mail-oauth', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        if (!$this->limiter()->allow('mail-oauth', $id->oid, 10, 600)) {
            $this->plain(429, 'Zu viele Versuche – bitte etwas warten.');
            return;
        }
        $writer = new \BlogSite\Setup\ConfigWriter($this->config . '/.env');
        $flash = ['message' => 'OAuth-Anmeldung nicht möglich.', 'ok' => false];
        try {
            if ($step === 'trennen') {
                if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                    $this->plain(403, 'Ungültige Anfrage.');
                    return;
                }
                $writer->merge(['MAIL_REFRESH_TOKEN' => '', 'MAIL_OAUTH_ACCOUNT' => '']);
                $this->audit()->log('mail.oauth.disconnect', 'success', $id->oid);
                $flash = ['message' => 'Verbindung getrennt, das gespeicherte Token wurde entfernt. In Entra kannst du den Zugriff zusätzlich widerrufen.', 'ok' => true];
            } else {
                $auth = \BlogSite\Agents\MailerFactory::delegatedAuth();
                if ($auth === null) {
                    $flash['message'] = 'Voraussetzungen fehlen: https-Basis-URL, Mandanten-ID, Anwendungs-ID der Versand-App sowie Zertifikat und Schlüssel müssen gespeichert sein.';
                } elseif ($step === 'start') {
                    $s = $auth->start();
                    $_SESSION['mail_oauth'] = ['state' => $s['state'], 'verifier' => $s['verifier'], 'oid' => $id->oid, 't' => time()];
                    $this->audit()->log('mail.oauth.start', 'success', $id->oid);
                    $this->redirect($s['url']);
                    return;
                } else {
                    $stored = $_SESSION['mail_oauth'] ?? null;
                    unset($_SESSION['mail_oauth']);
                    if (!is_array($stored) || ($stored['oid'] ?? '') !== $id->oid || time() - (int) ($stored['t'] ?? 0) > 600) {
                        throw new \BlogSite\Auth\OidcException('Sitzung der Anmeldung abgelaufen – bitte erneut starten');
                    }
                    $r = $auth->complete($_GET, $stored);
                    $writer->merge(['MAIL_REFRESH_TOKEN' => $r['refresh_token'], 'MAIL_OAUTH_ACCOUNT' => $r['account']]);
                    $this->audit()->log('mail.oauth.connect', 'success', $id->oid);
                    $flash = ['message' => 'Angemeldet' . ($r['account'] !== '' ? ' als ' . $r['account'] : '') . '. Das Refresh-Token ist gespeichert (nicht einsehbar). Versandweg „graph_oauth“ wählen und eine Testmail senden.', 'ok' => true];
                }
            }
        } catch (\BlogSite\Auth\OidcException $e) {
            $this->audit()->log('mail.oauth.' . $step, 'failure', $id->oid);
            $flash = ['message' => 'OAuth-Anmeldung fehlgeschlagen: ' . mb_substr($e->getMessage(), 0, 160), 'ok' => false];
        } catch (\Throwable) {
            $this->audit()->log('mail.oauth.' . $step, 'failure', $id->oid);
        }
        $_SESSION['flash'] = $flash;
        $this->redirect('/admin/einstellungen');
    }

    /** @return list<array{key:string,info:?array,next:?array}> */
    private function certRows(): array
    {
        $w = new \BlogSite\Setup\ConfigWriter($this->config . '/.env');
        $c = $w->read();
        $rows = [];
        foreach (\BlogSite\Admin\CertManager::WHICH as $which) {
            $cur = (string) ($c[strtoupper($which) . '_CERT_PATH'] ?? Env::get(strtoupper($which) . '_CERT_PATH', ''));
            $next = (string) ($c[strtoupper($which) . '_CERT_PATH_NEXT'] ?? '');
            $rows[] = ['key' => $which, 'info' => $cur === '' ? null : \BlogSite\Admin\CertFiles::publicInfo(\BlogSite\Admin\CertFiles::absolute($cur, $this->root)), 'next' => $next === '' ? null : \BlogSite\Admin\CertFiles::publicInfo(\BlogSite\Admin\CertFiles::absolute($next, $this->root))];
        }
        return $rows;
    }

    /** Zertifikat erzeugen / aktivieren / verwerfen / alte Dateien entfernen. Admin, CSRF, begrenzt, Audit (nur Fingerabdruck-Anfang). */
    private function certAction(string $which, string $action): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('admin')) {
            $this->audit()->log('access.cert', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        if (!$this->limiter()->allow('cert-admin', $id->oid, 6, 600)) {
            $this->plain(429, 'Zu viele Aktionen.');
            return;
        }
        $mgr = new \BlogSite\Admin\CertManager(new \BlogSite\Setup\ConfigWriter($this->config . '/.env'), $this->config, $this->root . '/public', getenv('OPENSSL_CONF') ?: null);
        $flash = ['message' => 'Aktion nicht möglich.', 'ok' => false];
        try {
            if ($action === 'erzeugen') {
                $r = $mgr->generate($which);
                $this->audit()->log('cert.generate', 'success', $id->oid, $which, substr($r['thumbprint'], 0, 8));
                $flash = ['message' => $r['activated'] ? 'Zertifikat erzeugt und aktiv. Lade das öffentliche .cer herunter und trage es in Entra ein.' : 'Neues Zertifikat liegt bereit (noch nicht aktiv). Lade das neue .cer herunter, trage es in Entra ein und aktiviere es danach.', 'ok' => true];
            } elseif ($action === 'aktivieren') {
                if (($_POST['confirm'] ?? '') !== '1') {
                    throw new \InvalidArgumentException('Bitte bestätigen, dass das neue Zertifikat in Entra bereits hochgeladen ist – sonst ist die Anmeldung bzw. der Versand gesperrt.');
                }
                $mgr->activate($which);
                $this->audit()->log('cert.activate', 'success', $id->oid, $which);
                $flash = ['message' => 'Neues Zertifikat ist jetzt aktiv. Das alte kannst du nach einem erfolgreichen Test entfernen.', 'ok' => true];
            } elseif ($action === 'verwerfen') {
                $mgr->discardNext($which);
                $this->audit()->log('cert.discard', 'success', $id->oid, $which);
                $flash = ['message' => 'Neues Zertifikat verworfen.', 'ok' => true];
            } else {
                $n = $mgr->cleanup($which);
                $this->audit()->log('cert.cleanup', 'success', $id->oid, $which, (string) $n);
                $flash = ['message' => $n . ' alte Zertifikatsdatei(en) entfernt.', 'ok' => true];
            }
        } catch (\InvalidArgumentException $e) {
            $flash = ['message' => $e->getMessage(), 'ok' => false];
        } catch (\Throwable) {
            $this->audit()->log('cert.' . $action, 'failure', $id->oid, $which);
            $flash = ['message' => 'Das Zertifikat konnte nicht erzeugt oder geschrieben werden (OpenSSL-Erweiterung und Schreibrechte auf config/ prüfen).', 'ok' => false];
        }
        $_SESSION['flash'] = $flash;
        $this->redirect('/admin/einstellungen');
    }

    /** Lädt ausschließlich das ÖFFENTLICHE Zertifikat herunter (DER, .cer). Admin, protokolliert, nie Schlüsselmaterial. */
    private function certDownload(string $which, bool $next = false): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('admin')) {
            $this->audit()->log('access.cert', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $path = (string) (new \BlogSite\Setup\ConfigWriter($this->config . '/.env'))->read()[strtoupper($which) . '_CERT_PATH' . ($next ? '_NEXT' : '')] ?? '';
        if ($path === '' && !$next) {
            $path = (string) Env::get(strtoupper($which) . '_CERT_PATH', '');
        }
        $info = $path === '' ? null : \BlogSite\Admin\CertFiles::publicInfo(\BlogSite\Admin\CertFiles::absolute($path, $this->root));
        if ($info === null) {
            $this->audit()->log('cert.download', 'failure', $id->oid, $which);
            $this->notFound();
            return;
        }
        $this->audit()->log('cert.download', 'success', $id->oid, $which, substr($info['sha1'], 0, 8));
        header('Content-Type: application/pkix-cert');
        header('Content-Disposition: attachment; filename="blogsite-' . $which . ($next ? '-neu' : '') . '.cer"');
        header('Cache-Control: no-store');
        echo $info['der'];
    }

    /** Sendet eine Testnachricht an das konfigurierte Teampostfach (gespeicherte Einstellungen). Nur Admin, CSRF, begrenzt; Inhalt ohne Geheimnisse. */
    private function testMail(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('admin')) {
            $this->audit()->log('access.settings', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        if (!$this->limiter()->allow('settings-testmail', $id->oid, 3, 600)) {
            $this->plain(429, 'Zu viele Testmails – bitte etwas warten.');
            return;
        }
        $to = \BlogSite\Agents\Notifier::parseRecipients(Env::get('NOTIFY_MAIL_TO'));
        $from = (string) Env::get('NOTIFY_MAIL_FROM');
        $transport = (string) Env::get('NOTIFY_MAIL_TRANSPORT', 'php');
        $flash = ['message' => 'Testmail nicht möglich: Teampostfach und eine gültige Absenderadresse müssen gespeichert sein.', 'ok' => false];
        if ($to && filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $mailer = \BlogSite\Agents\MailerFactory::fromEnv();
            if ($mailer === null) {
                $flash['message'] = "Versandweg „{$transport}“ ist nicht vollständig eingerichtet (Versand-App, Zertifikat bzw. SMTP-Angaben prüfen).";
            } else {
                try {
                    $sent = $mailer->send($to, $from, 'BlogSite Testmail', "Dies ist eine Testnachricht von BlogSite.\nVersandweg: {$transport}\nZeit: " . ($this->clock())()->format('Y-m-d H:i') . " UTC\nSie enthält keine Inhalte. Du musst nichts tun.");
                    $flash = $sent ? ['message' => 'Testmail an ' . count($to) . ' Adresse(n) übergeben (Versandweg ' . $transport . '). Bitte Postfach prüfen.', 'ok' => true]
                        : ['message' => "Versand über „{$transport}“ fehlgeschlagen" . (method_exists($mailer, 'lastError') && $mailer->lastError() ? ': ' . $mailer->lastError() : '.'), 'ok' => false];
                } catch (\Throwable $e) {
                    $flash = ['message' => "Versand über „{$transport}“ fehlgeschlagen: " . ($e instanceof \RuntimeException ? mb_substr($e->getMessage(), 0, 120) : 'Fehler ' . $e::class), 'ok' => false];
                }
            }
        }
        $this->audit()->log('settings.testmail', $flash['ok'] ? 'success' : 'failure', $id->oid, null, $transport);
        $_SESSION['flash'] = $flash;
        $this->redirect('/admin/einstellungen');
    }

    /** Admin-Dashboard (gemeldete Laufzeitdaten), Steuerbefehle und MCP-Quellen. $action: null | 'befehl' | 'mcp…'. */
    private function agentsAdmin(?string $action, string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can($method === 'POST' ? (str_starts_with((string) $action, 'mcp') ? 'mcp.manage' : 'workload.operate') : 'control.view')) {
            $this->audit()->log('access.agents', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pdo = Db::pdo();
        $now = $this->clock();
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('agent-admin', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            $flash = ['message' => 'Aktion nicht möglich.', 'ok' => false];
            [$verb, $arg] = $action === null ? ['', ''] : (explode(':', $action) + [1 => '']);
            try {
                if ($verb === 'befehl') {
                    $cid = (int) ($_POST['connection'] ?? 0);
                    $kind = (string) ($_POST['kind'] ?? '');
                    $key = trim((string) ($_POST['agent_key'] ?? ''));
                    $known = $this->connectionOf($pdo, $cid);
                    if (!$known) {
                        throw new \InvalidArgumentException('Verbindung unbekannt.');
                    }
                    $cmdId = (new \BlogSite\Connect\AgentPush($pdo, $now))->enqueueCommand($cid, $key === '' ? null : $key, $kind, $id->oid);
                    $this->audit()->log('agent.command', 'success', $id->oid, (string) $cid, $kind . ',' . substr($cmdId, 0, 12));
                    $flash = ['message' => 'Befehl hinterlegt. Der Agent holt ihn bei der nächsten Synchronisation ab; bis zur Bestätigung gilt er als ausstehend.', 'ok' => true];
                } elseif ($verb === 'mcp') {
                    $sid = (new \BlogSite\Agents\McpServers($pdo, $now))->save((string) ($_POST['name'] ?? ''), (string) ($_POST['url'] ?? ''), (string) ($_POST['description'] ?? ''), $this->mcpToolsInput((string) ($_POST['name'] ?? ''), (string) ($_POST['tools'] ?? ''), $_POST['tools_pick'] ?? []), $id->oid);
                    $this->audit()->log('mcp.save', 'success', $id->oid, (string) $sid);
                    $flash = ['message' => 'MCP-Server gespeichert.', 'ok' => true];
                } elseif ($verb === 'mcpaktiv') {
                    (new \BlogSite\Agents\McpServers($pdo, $now))->setEnabled((int) $arg, ($_POST['on'] ?? '') === '1');
                    $this->audit()->log('mcp.toggle', 'success', $id->oid, $arg, ($_POST['on'] ?? '') === '1' ? 'on' : 'off');
                    $flash = ['message' => 'MCP-Status geändert.', 'ok' => true];
                } elseif ($verb === 'mcploeschen') {
                    (new \BlogSite\Agents\McpServers($pdo, $now))->delete((int) $arg);
                    $this->audit()->log('mcp.delete', 'success', $id->oid, $arg);
                    $flash = ['message' => 'MCP-Server gelöscht.', 'ok' => true];
                }
            } catch (\InvalidArgumentException $e) {
                $flash = ['message' => $e->getMessage(), 'ok' => false];
            }
            $_SESSION['flash'] = $flash;
            $this->redirect(str_starts_with((string) $action, 'mcp') ? '/admin/agenten/mcp-quellen' : '/admin/agenten');
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        if ($action === 'mcpseite') {
            $this->render('mcp-quellen', 'MCP-Quellen', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true, 'old' => $message['old'] ?? [], 'mcp' => (new \BlogSite\Agents\McpServers($pdo, $now))->all(), 'reported' => (new \BlogSite\Connect\Probes($pdo, $now))->reportedTools(), 'runtimes' => (new \BlogSite\Connect\ConfigService($pdo, $now))->runtimes(), 'probeRows' => array_values(array_filter((new \BlogSite\Connect\Probes($pdo, $now))->recent(40), static fn($x) => $x['type'] === 'mcp' && str_starts_with($x['target'], 'https://')))]);
            return;
        }
        $mon = new \BlogSite\Agents\Monitor($pdo, $now, $this->tz());
        $rtOverview = (new \BlogSite\Connect\AgentPush($pdo, $now))->overview();
        $catRepo = new \BlogSite\Catalog\CatalogRepository($pdo, $now);
        $wantCat = [];
        foreach ((new \BlogSite\Connect\ConfigService($pdo, $now))->listWorkloads() as $w) {
            $wantCat[(string) $w['workload_key']] = array_values(array_filter((array) (json_decode((string) $w['definition'], true)['catalogs'] ?? []), 'is_string'));
        }
        $catalogsOf = [];
        foreach ($rtOverview as $rc) {
            foreach ($rc['agents'] as $ag) {
                $catalogsOf[$rc['name']][$ag['local_key']] = $catRepo->forAgent($wantCat[$ag['local_key']] ?? [], (string) $rc['name']);
            }
        }
        $this->render('agenten-admin', 'Agenten', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true, 'runtime' => $rtOverview, 'catalogsOf' => $catalogsOf, 'jobs' => $mon->recentJobs(), 'review' => $mon->reviewSummary()]);
    }

    /** Angehakte Werkzeuge (nur die des genannten Servers) plus Freitext zu einer kommagetrennten Liste. @param mixed $pick */
    private function mcpToolsInput(string $name, string $csv, mixed $pick): string
    {
        $out = [];
        foreach (is_array($pick) ? $pick : [] as $v) {
            if (is_string($v) && str_starts_with($v, $name . '/')) {
                $out[] = substr($v, strlen($name) + 1);
            }
        }
        return implode(',', array_merge($out, [$csv]));
    }

    /** Existiert die Verbindung (kein Autoren-Typ)? */
    private function connectionOf(\PDO $pdo, int $id): bool
    {
        $st = $pdo->prepare("SELECT 1 FROM connect_connections WHERE id = ? AND type != 'author_app'");
        $st->execute([$id]);
        return $st->fetchColumn() !== false;
    }

    /** Ansicht eines Ergebnisses mit Auftragskontext (Entwurf, Überarbeitung, Review); nur Metadaten, das Chiffrat bleibt verschlüsselt. */
    /** Review und Freigabe von KI-Texten aus öffentlichen MCP-Aufträgen (Liste und Einzelansicht; ADR-CONNECT-014). */
    private function freigabeView(?int $taskId): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('freigabe.view')) {
            $this->audit()->log('access.freigabe', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pdo = Db::pdo();
        $tasks = new \BlogSite\Agents\ReviewTasks($pdo, new DraftRepository($pdo), $this->clock());
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $common = ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $flash['message'] ?? null, 'ok' => $flash['ok'] ?? true];
        if ($taskId === null) {
            $this->render('freigabe-liste', 'Freigabe', $common + ['items' => $tasks->list($id, 60)]);
            return;
        }
        $task = $tasks->find($id, $taskId);
        if ($task === null || (int) ($task['is_plain'] ?? 0) !== 1) {
            $this->notFound();
            return;
        }
        $review = new \BlogSite\Editorial\PlainReview($pdo, $this->publishing(), $tasks);
        $dd = $review->defaults($task);
        $this->render('freigabe-ansicht', 'Freigabe', $common + ['task' => $task, 'd' => $dd, 'mcpMedia' => (new \BlogSite\Mcp\McpMedia($pdo))->forSlug((string) $dd['slug']), 'topics' => $review->topics(), 'canPublish' => $id->can('publish'), 'draftOk' => $id->can('draft.create') && $this->encPolicy()->isPlain('result_import')]);
    }

    private function freigabePost(int $taskId, string $verb): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('freigabe.view')) {
            $this->audit()->log('freigabe.' . $verb, 'denied', $id->oid, (string) $taskId, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        if (!$this->limiter()->allow('agent-task', $id->oid, 30, 60)) {
            $this->plain(429, 'Zu viele Aktionen.');
            return;
        }
        $pdo = Db::pdo();
        $tasks = new \BlogSite\Agents\ReviewTasks($pdo, new DraftRepository($pdo), $this->clock());
        $to = '/workspace/freigabe/' . $taskId;
        try {
            if ($verb === 'veroeffentlichen') {
                if (($_POST['confirm'] ?? '') !== '1') {
                    throw new DraftRejected('Bitte bestätige, dass du den Text gelesen hast und freigibst.');
                }
                $r = (new \BlogSite\Editorial\PlainReview($pdo, $this->publishing(), $tasks, new \BlogSite\Mcp\McpMedia($pdo)))->publish($id, $taskId, $_POST);
                $this->notifySubscribers($r['slug'], (string) ($_POST['lang'] ?? ''), $pdo);
                $this->audit()->log('freigabe.publish', 'success', $id->oid, (string) $taskId, $r['slug'] . ' v' . $r['version'] . (!empty($r['overwrote']) ? ' overwrite' : ''));
                $_SESSION['flash'] = ['message' => 'Veröffentlicht: „' . $r['slug'] . '“ (Version ' . $r['version'] . ', als KI-gestützt gekennzeichnet).', 'ok' => true];
                $to = '/workspace/freigabe';
            } elseif ($verb === 'entwurf') {
                $draft = (new \BlogSite\Editorial\PlainReview($pdo, $this->publishing(), $tasks))->toDraft($id, $taskId);
                $this->audit()->log('freigabe.draft', 'success', $id->oid, (string) $taskId, $draft);
                $_SESSION['flash'] = ['message' => 'Als Entwurf übernommen. Du kannst ihn jetzt bearbeiten.', 'ok' => true];
                $to = '/workspace/entwuerfe/' . $draft . '/bearbeiten';
            } elseif ($verb === 'pruefung') {
                $draft = (new \BlogSite\Editorial\PlainReview($pdo, $this->publishing(), $tasks))->toReview($id, $taskId);
                $this->audit()->log('freigabe.review', 'success', $id->oid, (string) $taskId, $draft);
                $_SESSION['flash'] = ['message' => 'Als Entwurf übernommen und zur Prüfung eingereicht. Ein Reviewer sieht ihn unter „Prüfen“.', 'ok' => true];
                $to = '/workspace/entwuerfe';
            } else {
                $code = $verb === 'abgearbeitet' ? 'geprueft' : ($verb === 'archivieren' ? 'archiviert' : (string) ($_POST['code'] ?? ''));
                $tasks->dismiss($id, $taskId, $code);
                $this->audit()->log('freigabe.' . $verb, 'success', $id->oid, (string) $taskId, $code);
                $_SESSION['flash'] = ['message' => $verb === 'abgearbeitet' ? 'Review als abgearbeitet markiert.' : ($verb === 'archivieren' ? 'Text archiviert.' : 'Text zurückgewiesen.'), 'ok' => true];
                $to = '/workspace/freigabe';
            }
        } catch (WorkflowDenied | DraftRejected $e) {
            $this->audit()->log('freigabe.' . $verb, 'denied', $id->oid, (string) $taskId, 'rule');
            $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
        }
        $this->redirect($to);
    }

    private function agentResultView(int $taskId): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('agent.results.read')) {
            $this->audit()->log('access.agent_results', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $task = (new \BlogSite\Agents\ReviewTasks(Db::pdo(), new DraftRepository(Db::pdo()), $this->clock()))->find($id, $taskId);
        if ($task === null) {
            $this->notFound();
            return;
        }
        $this->render('agenten-ergebnis', 'Ergebnis ansehen', ['identity' => $id, 'csrf' => Session::csrfToken(), 'task' => $task]);
    }

    private function taskPost(int $taskId, string $action): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('agent.results.read')) {
            $this->audit()->log('review_task.' . $action, 'denied', $id->oid, (string) $taskId, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        if (!$this->limiter()->allow('agent-task', $id->oid, 30, 60)) {
            $this->plain(429, 'Zu viele Aktionen.');
            return;
        }
        $tasks = new \BlogSite\Agents\ReviewTasks(Db::pdo(), new DraftRepository(Db::pdo()), $this->clock());
        try {
            if ($action === 'zuweisen' || $action === 'freigeben') {
                $action === 'zuweisen' ? $tasks->assign($id, $taskId) : $tasks->release($id, $taskId);
                $this->audit()->log('review_task.' . $action, 'success', $id->oid, (string) $taskId, null);
                $_SESSION['flash'] = ['message' => $action === 'zuweisen' ? 'Aufgabe dir zugewiesen (für ' . \BlogSite\Agents\ReviewTasks::ASSIGNMENT_HOURS . ' Stunden exklusiv).' : 'Zuweisung zurückgegeben.', 'ok' => true];
            } elseif ($action === 'uebernehmen') {
                $draft = $tasks->adopt($id, $taskId);
                $this->audit()->log('review_task.adopt', 'success', $id->oid, (string) $taskId, $draft);
                $_SESSION['flash'] = ['message' => 'Als Entwurf übernommen: ' . $draft . '. Lade ihn unter „Entwürfe“, öffne ihn lokal in der Autoren-App und reiche ihn zur Prüfung ein.', 'ok' => true];
            } else {
                $tasks->dismiss($id, $taskId, (string) ($_POST['code'] ?? ''));
                $this->audit()->log('review_task.dismiss', 'success', $id->oid, (string) $taskId, (string) $_POST['code']);
                $_SESSION['flash'] = ['message' => ($_POST['code'] ?? '') === 'geprueft' ? 'Review als abgearbeitet markiert.' : 'Ergebnis verworfen.', 'ok' => true];
            }
        } catch (WorkflowDenied | DraftRejected $e) {
            $this->audit()->log('review_task.' . $action, 'denied', $id->oid, (string) $taskId, 'rule');
            $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
        }
        $this->redirect('/workspace/agenten');
    }

    /** Ergebnisliste und Chiffrat-Download für Redakteure. Der Server kann nichts lesen; Entschlüsselung nur lokal. */
    private function agentResults(?int $resultId): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('agent.results.read')) {
            $this->audit()->log('access.agent_results', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $mon = new \BlogSite\Agents\Monitor(Db::pdo(), $this->clock(), $this->tz());
        if ($resultId === null) {
            $message = $_SESSION['flash'] ?? null;
            unset($_SESSION['flash']);
            $this->render('agenten-ergebnisse', 'Agenten-Ergebnisse', ['identity' => $id, 'csrf' => Session::csrfToken(), 'tasks' => (new \BlogSite\Agents\ReviewTasks(Db::pdo(), new DraftRepository(Db::pdo()), $this->clock()))->list($id), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true]);
            return;
        }
        $bytes = $mon->resultCiphertext($resultId);
        if ($bytes === null) {
            $this->notFound();
            return;
        }
        $this->audit()->log('agent.result_download', 'success', $id->oid, (string) $resultId);
        $plain = $mon->resultIsPlain($resultId);
        header('Content-Type: ' . ($plain ? 'text/markdown; charset=utf-8' : 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="agent-ergebnis-' . $resultId . ($plain ? '.md' : '.age') . '"');
        header('X-Content-Type-Options: nosniff');
        echo $bytes;
    }

    /* ---------------- Anmeldung ---------------- */

    private function login(): void
    {
        if (!$this->limiter()->allow('login', $this->limiter()->subject(), 10, 60)) {
            $this->plain(429, 'Zu viele Anfragen. Bitte warte einen Moment.');
            return;
        }
        $oidc = $this->oidc();
        if (!$oidc) {
            $this->plain(503, 'Die Anmeldung ist noch nicht konfiguriert.');
            return;
        }
        $this->session();
        $silent = ($_GET['r'] ?? '') === '1' && Session::identity() !== null; // stille Neubestätigung nur für bestehende Sitzungen
        try {
            $req = $oidc->startAuthorization($silent);
        } catch (OidcException $e) {
            $this->logOidcFailure('login-start', $e);
            $this->plain(502, 'Der Identity Provider ist nicht erreichbar.');
            return;
        }
        $_SESSION['oidc'] = ['state' => $req['state'], 'nonce' => $req['nonce'], 'verifier' => $req['verifier']]
            + ($silent ? ['silent' => true, 'return' => \BlogSite\Auth\SessionRevalidation::safeReturn(is_string($_GET['to'] ?? null) ? $_GET['to'] : null)] : []);
        $this->redirect($req['url']);
    }

    private function callback(): void
    {
        $this->session();
        $audit = $this->audit();
        $stored = $_SESSION['oidc'] ?? null;
        unset($_SESSION['oidc']); // einmalig verwendbar (Replay-Schutz)
        $oidc = $this->oidc();
        if (!$oidc || !is_array($stored)) {
            $audit->log('auth.login', 'failure', null, null, 'no_flow');
            $this->plain(400, 'Anmeldung nicht möglich. Bitte starte sie erneut.');
            return;
        }
        if (($stored['silent'] ?? false) === true) {
            $this->finishRevalidation($oidc, $stored, $audit);
            return;
        }
        try {
            $identity = $oidc->completeAuthorization($_GET, $stored);
        } catch (OidcException $e) {
            $this->logOidcFailure('login', $e);
            $audit->log('auth.login', 'failure', null, null, 'oidc_rejected');
            $this->plain(403, 'Anmeldung abgelehnt.');
            return;
        }
        $oauthReturn = is_string($_SESSION['oauth_return'] ?? null) ? $_SESSION['oauth_return'] : null; // laufende MCP-Zustimmung fortsetzen
        Session::login($identity);
        (new \BlogSite\Auth\UserDirectory(Db::pdo(), $this->clock()))->touch($identity);
        $audit->log('auth.login', 'success', $identity->oid);
        $this->redirect($oauthReturn !== null && preg_match('#^/oauth/authorize\?[A-Za-z0-9=&%._~:+/-]{1,1500}$#', $oauthReturn) === 1 ? $oauthReturn : '/workspace');
    }

    /** Ergebnis der stillen Neubestätigung: bei jedem Fehler wird die Sitzung beendet (fail closed) und eine normale Anmeldung verlangt. */
    private function finishRevalidation(OidcClient $oidc, array $stored, AuditLog $audit): void
    {
        $oid = (string) ($_SESSION['oid'] ?? '');
        try {
            $identity = $oidc->completeAuthorization($_GET, $stored);
            $changed = Session::refresh($identity);
        } catch (OidcException) {
            $changed = null;
            $why = 'idp_refused';
        }
        if ($changed === null) {
            $audit->log('auth.revalidate', 'failure', $oid !== '' ? $oid : null, null, $why ?? 'subject_mismatch');
            Session::destroy();
            $this->redirect('/auth/login');
            return;
        }
        (new \BlogSite\Auth\UserDirectory(Db::pdo(), $this->clock()))->touch($identity, false);
        $audit->log('auth.revalidate', 'success', $identity->oid, null, $changed ? 'roles_changed' : 'unchanged');
        $this->redirect((string) ($stored['return'] ?? '/workspace'));
    }

    private function logout(): void
    {
        $this->session();
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->audit()->log('auth.logout', 'denied', Session::identity()?->oid, null, 'csrf');
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        $this->audit()->log('auth.logout', 'success', Session::identity()?->oid);
        Session::destroy();
        $this->redirect('/');
    }

    private function workspace(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('personal.area')) { // Anmeldung allein gewährt keine Rechte
            $this->audit()->log('access.workspace', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Für diesen Bereich fehlt dir eine Rolle.');
            return;
        }
        $review = null; // Hinweis auf offene Prüfaufgaben nur für Redakteure (Zahl und Alter, keine Inhalte)
        if ($id->can('agent.results.read')) {
            $review = (new \BlogSite\Agents\Monitor(Db::pdo(), $this->clock(), $this->tz()))->reviewSummary();
        }
        $this->render('workspace', 'Arbeitsbereich', ['identity' => $id, 'csrf' => Session::csrfToken(), 'review' => $review]);
    }

    /* ---------------- Verschlüsselte Entwürfe ---------------- */

    /** Gemeinsame Prüfung: angemeldet, Rolle mit draft.create. Sonst null (Antwort ist bereits gesendet). */
    private function authorOrDeny(string $object): ?\BlogSite\Auth\Identity
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return null;
        }
        if (!$id->can('draft.create')) {
            $this->audit()->log('access.drafts', 'denied', $id->oid, null, $object);
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return null;
        }
        return $id;
    }

    private function drafts(string $method): void
    {
        $id = $this->authorOrDeny('list');
        if (!$id) {
            return;
        }
        $repo = new DraftRepository(Db::pdo());
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('draft-upload', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Uploads. Bitte warte einen Moment.');
                return;
            }
            $f = $_FILES['draft'] ?? null;
            $flash = ['message' => 'Upload fehlgeschlagen.', 'ok' => false];
            $policy = new \BlogSite\Editorial\EncryptionPolicy(Db::pdo());
            if ($policy->isOff('draft_upload')) {
                $f = null;
                $flash = ['message' => 'Das Hochladen von Entwürfen ist in den Verschlüsselungs-Einstellungen gesperrt.', 'ok' => false];
            }
            if (is_array($f) && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
                $targetId = preg_match('/^entwurf-([0-9A-Z]{26})\.(age|md|json)$/', (string) ($f['name'] ?? ''), $m) ? $m[1] : null;
                try {
                    $bytes = (string) file_get_contents($f['tmp_name']);
                    if (DraftRepository::isAge($bytes)) {
                        $r = $repo->save($id->oid, $targetId, $bytes);
                    } elseif ($policy->isPlain('draft_upload')) {
                        $r = $repo->savePlain($id->oid, $targetId, $bytes);
                    } else {
                        throw new DraftRejected('Nur mit age verschlüsselte Dateien werden angenommen (Klartext ist in den Verschlüsselungs-Einstellungen nicht erlaubt).');
                    }
                    $this->audit()->log($r['created'] ? 'draft.create' : 'draft.update', 'success', $id->oid, $r['id']);
                    $flash = ['message' => ($r['created'] ? 'Neuer Entwurf ' : 'Entwurf aktualisiert: ') . $r['id'] . ' (Version ' . $r['version'] . ').', 'ok' => true];
                } catch (DraftRejected $e) {
                    $this->audit()->log('draft.upload', 'denied', $id->oid, $targetId, 'rejected');
                    $flash = ['message' => $e->getMessage(), 'ok' => false];
                }
            } elseif (is_array($f) && in_array($f['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                $flash = ['message' => 'Datei zu groß.', 'ok' => false];
            }
            $_SESSION['flash'] = $flash;
            $this->redirect('/workspace/entwuerfe');
            return;
        }
        $this->render('drafts', 'Entwürfe', ['identity' => $id, 'csrf' => Session::csrfToken(), 'drafts' => $repo->listFor($id->oid), 'assigned' => (new \BlogSite\Editorial\Access(Db::pdo()))->assignedDrafts($id->oid), 'others' => \BlogSite\Editorial\Access::global($id) ? (new \BlogSite\Editorial\Access(Db::pdo()))->allOthersDrafts($id->oid) : [], 'plainUpload' => (new \BlogSite\Editorial\EncryptionPolicy(Db::pdo()))->isPlain('draft_upload'), 'uploadOff' => (new \BlogSite\Editorial\EncryptionPolicy(Db::pdo()))->isOff('draft_upload'), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true]);
    }

    /** Thema-Vorschläge für das Artikelformular. @return list<string> */
    private function topicNames(): array
    {
        return array_map('strval', Db::pdo()->query('SELECT name FROM topics ORDER BY name')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Neuer Text und Bearbeiten eines eigenen Klartext-Entwurfs im Editor (ADR-UX-008). */
    private function draftEdit(?string $draftId, string $method): void
    {
        $id = $this->authorOrDeny('edit');
        if (!$id) {
            return;
        }
        $pdo = Db::pdo();
        $repo = new DraftRepository($pdo);
        $plainOk = $this->encPolicy()->isPlain('draft_upload');
        $form = \BlogSite\Editorial\ArticleForm::empty();
        $isOwner = true;
        $d = null;
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $flash = ['message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true];
        if ($draftId !== null) {
            $d = $repo->findAny($draftId);
            $acc = new \BlogSite\Editorial\Access($pdo);
            if ($d && !$acc->canEditDraft($id, $d)) {
                $d = null; // fremde Entwürfe ohne Recht: nicht unterscheidbar von „nicht vorhanden“
            }
            $isOwner = $d !== null && hash_equals((string) $d['author_oid'], $id->oid);
            if (!$d || (int) $d['is_plain'] !== 1 || $d['status'] !== 'DRAFT') {
                $_SESSION['flash'] = ['message' => $d && (int) $d['is_plain'] !== 1 ? 'Dieser Entwurf ist verschlüsselt und nur in der Autoren-App bearbeitbar.' : 'Entwurf nicht gefunden oder nicht mehr bearbeitbar (nur Status Entwurf).', 'ok' => false];
                $this->redirect('/workspace/entwuerfe');
                return;
            }
            $form = \BlogSite\Editorial\ArticleForm::fromMarkdown(\BlogSite\Editorial\DraftMedia::split((string) $d['body_plain'])['markdown']);
        }
        if ($method === 'POST' && $plainOk) {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('draft-upload', $id->oid, 30, 60)) {
                $this->plain(429, 'Zu viele Aktionen. Bitte warte einen Moment.');
                return;
            }
            $form = \BlogSite\Editorial\ArticleForm::fromPost($_POST);
            try {
                $md = \BlogSite\Editorial\ArticleForm::compose($form);
                $md = (new \BlogSite\Editorial\DraftMedia($pdo))->compose($md, $d ? \BlogSite\Editorial\DraftMedia::split((string) $d['body_plain'])['media'] : [], $id->oid);
                if ($draftId !== null && !$isOwner) {
                    $r = $repo->editPlainAs($draftId, $id->oid, $md) + ['created' => false];
                } else {
                    $r = $repo->savePlain($id->oid, $draftId, $md);
                }
                $this->audit()->log($r['created'] ? 'draft.create' : 'draft.update', 'success', $id->oid, $r['id']);
                if (($_POST['act'] ?? '') === 'publish' && Env::get('SINGLE_PERSON_EXCEPTION') === '1' && $id->can('publish') && $id->can('review.perform')) {
                    // Ein-Personen-Betrieb (dokumentierte Ausnahme): dieselben drei Schritte mit denselben Regeln und Audit-Einträgen
                    $pub = $this->publishing();
                    $pub->submit($id, $r['id'], '');
                    $h = $pdo->prepare('SELECT manifest_hash FROM drafts WHERE id = ?');
                    $h->execute([$r['id']]);
                    $pub->approve($id, $r['id'], (string) $h->fetchColumn());
                    $res = $pub->publishStored($id, $r['id']);
                    $this->notifySubscribers($res['slug'], '', Db::pdo());
                    $this->audit()->log('workflow.publizieren', 'success', $id->oid, $r['id']);
                    $_SESSION['flash'] = ['message' => 'Veröffentlicht: „' . $res['slug'] . '“.', 'ok' => true];
                    $this->redirect('/workspace/artikel');
                    return;
                }
                if (($_POST['act'] ?? '') === 'submit') {
                    $this->publishing()->submit($id, $r['id'], '');
                    $this->audit()->log('workflow.einreichen', 'success', $id->oid, $r['id']);
                    $_SESSION['flash'] = ['message' => 'Gespeichert und zur Prüfung eingereicht.', 'ok' => true];
                    $this->redirect('/workspace/entwuerfe');
                    return;
                }
                $_SESSION['flash'] = ['message' => 'Gespeichert (Version ' . $r['version'] . ').', 'ok' => true];
                $this->redirect('/workspace/entwuerfe/' . $r['id'] . '/bearbeiten');
                return;
            } catch (WorkflowDenied | DraftRejected $e) {
                $flash = ['message' => $e->getMessage(), 'ok' => false]; // Eingaben bleiben erhalten
            }
        }
        $this->render('entwurf-bearbeiten', $draftId === null ? 'Neuer Text' : 'Entwurf bearbeiten', ['identity' => $id, 'csrf' => Session::csrfToken(), 'f' => $form, 'draftId' => $draftId, 'plainOk' => $plainOk, 'isOwner' => $isOwner, 'canManage' => $draftId !== null && (new \BlogSite\Editorial\Access($pdo))->canManage($id, 'draft', $draftId), 'ownerOid' => $d['author_oid'] ?? null,
            'topics' => $this->topicNames(), 'message' => $flash['message'], 'ok' => $flash['ok'],
            'canQuickPublish' => Env::get('SINGLE_PERSON_EXCEPTION') === '1' && $id->can('publish') && $id->can('review.perform')]);
    }

    /** Markdown-Vorschau für den Editor (Umschalten von der Markdown- zur Textansicht). */
    private function mdPreview(): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id || !($id->can('draft.create') || $id->can('publish'))) {
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null) || !$this->limiter()->allow('md-preview', $id->oid, 120, 60)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        $body = (string) ($_POST['body'] ?? '');
        if (strlen($body) > Publishing::MAX_PACKAGE) {
            $this->plain(413, 'Zu groß.');
            return;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        $did = (string) ($_POST['entwurf'] ?? '');
        echo \BlogSite\Editorial\DraftMedia::rewriteHtml(\BlogSite\Markdown::toHtml($body), DraftRepository::validId($did) ? $did : null);
    }

    /** Bildpool für den Editor: GET = Liste (JSON), POST = Bild hochladen (JSON). */
    private function imagePool(string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id || !$id->can('draft.create')) {
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $media = new \BlogSite\Mcp\McpMedia(Db::pdo());
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        if ($method === 'GET') {
            echo json_encode(['images' => array_map(static fn(array $r): array => ['sha' => $r['sha256'], 'path' => 'media/' . $r['sha256'] . '.' . $r['ext'], 'alt' => $r['alt'], 'w' => (int) $r['width'], 'h' => (int) $r['height'], 'slug' => $r['slug'], 'mcp' => str_starts_with((string) $r['owner'], 'mcp:')], $media->pool($id->oid))], JSON_UNESCAPED_UNICODE);
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null) || !$this->limiter()->allow('image-upload', $id->oid, 20, 60)) {
            http_response_code(403);
            echo json_encode(['error' => 'Ungültige Anfrage oder zu viele Uploads.']);
            return;
        }
        $f = $_FILES['image'] ?? null;
        try {
            if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name']) || (int) $f['size'] > \BlogSite\Mcp\McpMedia::MAX_BYTES) {
                throw new \InvalidArgumentException('Bitte ein Bild (JPEG, PNG oder WebP, höchstens 2 MB) wählen.');
            }
            $r = $media->uploadUser($id->oid, ['dataBase64' => base64_encode((string) file_get_contents((string) $f['tmp_name'])), 'alt' => $_POST['alt'] ?? '', 'caption' => $_POST['caption'] ?? '', 'creator' => $_POST['creator'] ?? '', 'license' => $_POST['license'] ?? '', 'source' => $_POST['source'] ?? '']);
            $this->audit()->log('image.upload', 'success', $id->oid, substr((string) $r['sha256'], 0, 12));
            $row = Db::pdo()->prepare('SELECT ext, alt FROM mcp_media WHERE id = ?');
            $row->execute([$r['mediaId']]);
            $x = $row->fetch();
            echo json_encode(['sha' => $r['sha256'], 'path' => 'media/' . $r['sha256'] . '.' . $x['ext'], 'alt' => $x['alt']], JSON_UNESCAPED_UNICODE);
        } catch (\InvalidArgumentException $e) {
            http_response_code(422);
            echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /** Bild für die Anzeige im Editor (Entwurf, Pool oder veröffentlicht). */
    private function imageServe(string $sha): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id || !($id->can('draft.create') || $id->can('publish'))) {
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pdo = Db::pdo();
        $body = null;
        $did = (string) ($_GET['entwurf'] ?? '');
        if (DraftRepository::validId($did)) {
            $d = (new DraftRepository($pdo))->findAny($did);
            $acc = new \BlogSite\Editorial\Access($pdo);
            if ($d && (int) $d['is_plain'] === 1 && ($acc->canEditDraft($id, $d) || $acc->canReviewDraft($id, $did))) {
                $body = (string) $d['body_plain'];
            }
        }
        $img = (new \BlogSite\Editorial\DraftMedia($pdo))->serve($sha, $body, $id->oid);
        if (!$img) {
            $this->notFound();
            return;
        }
        header('Content-Type: ' . $img['mime']);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header(!empty($img['private']) ? 'Cache-Control: private, no-store' : 'Cache-Control: private, max-age=3600');
        echo $img['bytes'];
    }

    /** Zugriff verwalten: Besitzer (oder Administrator/Reviewer) weist Benutzern „Bearbeiten“ und „Prüfen“ zu (ADR-IAM-015). */
    private function accessPage(string $kind, string $ref, string $method): void
    {
        $id = $this->authorOrDeny('access');
        if (!$id) {
            return;
        }
        $k = $kind === 'entwurf' ? 'draft' : 'article';
        $acc = new \BlogSite\Editorial\Access(Db::pdo());
        if (!$acc->canManage($id, $k, $ref)) {
            $this->audit()->log('access.assignment', 'denied', $id->oid, $k . ':' . $ref, 'no_owner');
            $this->notFound();
            return;
        }
        $back = $k === 'draft' ? '/workspace/entwuerfe' : '/workspace/artikel';
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('assignment', $id->oid, 60, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            try {
                $user = (string) ($_POST['user'] ?? '');
                $role = (string) ($_POST['role'] ?? '');
                if (($_POST['op'] ?? '') === 'remove') {
                    $acc->unassign($id, $k, $ref, $user, $role);
                    $flash = 'Zuweisung entfernt.';
                } else {
                    $acc->assign($id, $k, $ref, $user, $role);
                    $flash = 'Zugewiesen.';
                }
                $this->audit()->log('assignment.' . (($_POST['op'] ?? '') === 'remove' ? 'remove' : 'add'), 'success', $id->oid, $k . ':' . $ref, $role);
                $_SESSION['flash'] = ['message' => $flash, 'ok' => true];
            } catch (WorkflowDenied | DraftRejected $e) {
                $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
            }
            $this->redirect('/workspace/zugriff/' . $kind . '/' . $ref);
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $title = '';
        if ($k === 'article') {
            $t = Db::pdo()->prepare('SELECT title FROM articles WHERE id = ?');
            $t->execute([$ref]);
            $title = (string) $t->fetchColumn();
        }
        $this->render('zugriff', 'Zugriff', ['identity' => $id, 'csrf' => Session::csrfToken(), 'kind' => $kind, 'ref' => $ref, 'title' => $title, 'back' => $back, 'owner' => $acc->owner($k, $ref),
            'list' => $acc->list($k, $ref), 'candidates' => ['edit' => $acc->candidates('edit'), 'review' => $acc->candidates('review')], 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true]);
    }

    /** Veröffentlichte Artikel; „Bearbeiten“ startet einen Klartext-Entwurf, der den Artikel als neue Version ersetzt. */
    private function articleList(): void
    {
        $id = $this->authorOrDeny('articles');
        if (!$id) {
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $pdo = Db::pdo();
        if (($_GET['ansicht'] ?? '') === 'archiv') {
            $this->redirect('/workspace/archiv');
            return;
        }
        $archive = false;
        $q = $pdo->prepare('SELECT id, slug, lang, kind, title, is_test_data, owner_oid, published_at FROM articles WHERE status = ? ORDER BY is_test_data, published_at DESC LIMIT 500');
        $q->execute([$archive ? 'archived' : 'published']);
        $rows = $q->fetchAll();
        $archivedCount = (int) $pdo->query("SELECT COUNT(*) FROM articles WHERE status = 'archived'")->fetchColumn();
        $global = \BlogSite\Editorial\Access::global($id);
        $mine = [];
        if (!$global) {
            $m = $pdo->prepare("SELECT ref FROM editorial_assignments WHERE kind = 'article' AND user_oid = ? AND role = 'edit'");
            $m->execute([$id->oid]);
            $mine = array_flip(array_map('strval', $m->fetchAll(\PDO::FETCH_COLUMN)));
        }
        foreach ($rows as &$r) {
            $own = $r['owner_oid'] !== null && hash_equals((string) $r['owner_oid'], $id->oid);
            $r['can_edit'] = $global || $own || isset($mine[(string) $r['id']]);
            $r['can_manage'] = $global || $own;
        }
        unset($r);
        $this->render('artikel-liste', 'Artikel', ['identity' => $id, 'csrf' => Session::csrfToken(), 'rows' => $rows, 'archive' => $archive, 'archivedCount' => $archivedCount, 'canArchive' => $id->can('publish'), 'plainOk' => $this->encPolicy()->isPlain('draft_upload'), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true]);
    }

    /** Text eines Artikels: als Fragment (?teil=1) für das Overlay, sonst als Seite. */
    private function articleView(int $articleId): void
    {
        $id = $this->authorOrDeny('article-view');
        if (!$id) {
            return;
        }
        $s = Db::pdo()->prepare('SELECT title, body_html FROM articles WHERE id = ?');
        $s->execute([$articleId]);
        $a = $s->fetch();
        if (!$a) {
            $this->plain(404, 'Artikel nicht gefunden.');
            return;
        }
        if (($_GET['teil'] ?? '') === '1') {
            header('Content-Type: text/html; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo (string) $a['body_html'];
            return;
        }
        $this->render('artikel-ansicht', (string) $a['title'], ['identity' => $id, 'title' => $a['title'], 'html' => $a['body_html']]);
    }

    private function archivePage(): void
    {
        $id = $this->authorOrDeny('archive');
        if (!$id) {
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $this->render('archiv', 'Archiv', ['identity' => $id, 'csrf' => Session::csrfToken(), 'items' => (new \BlogSite\Editorial\Archive(Db::pdo()))->list(), 'canRestore' => $id->can('publish'), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true]);
    }

    private function archiveDownload(int $itemId): void
    {
        $id = $this->authorOrDeny('archive-download');
        if (!$id) {
            return;
        }
        $f = (new \BlogSite\Editorial\Archive(Db::pdo()))->download($itemId);
        if (!$f) {
            $this->plain(404, 'Nicht gefunden.');
            return;
        }
        $this->audit()->log('archive.download', 'success', $id->oid, (string) $itemId);
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . $f[0] . '"');
        header('Content-Length: ' . strlen($f[1]));
        echo $f[1];
    }

    private function articleArchivePost(int $articleId, bool $archive): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        if (!$this->limiter()->allow('workflow', $id->oid, 60, 60)) {
            $this->plain(429, 'Zu viele Anfragen.');
            return;
        }
        try {
            $this->publishing()->setArticleArchived($id, $articleId, $archive);
            $this->audit()->log($archive ? 'article.archive' : 'article.unarchive', 'success', $id->oid, (string) $articleId);
            $_SESSION['flash'] = ['message' => $archive ? 'Artikel archiviert und von der öffentlichen Seite genommen.' : 'Artikel aus dem Archiv zurückgeholt und wieder veröffentlicht.', 'ok' => true];
        } catch (WorkflowDenied | DraftRejected $e) {
            $this->audit()->log($archive ? 'article.archive' : 'article.unarchive', 'denied', $id->oid, (string) $articleId, 'rule');
            $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
        }
        $this->redirect($archive ? '/workspace/artikel' : '/workspace/archiv');
    }

    /** Meldet einen soeben veröffentlichten Artikel den E-Mail-Abonnenten (ADR-PUBLIC-007); Fehler dürfen die Veröffentlichung nie stören. */
    private function notifySubscribers(string $slug, string $lang, \PDO $pdo): void
    {
        try {
            $subs = \BlogSite\Subscriptions\Subscriptions::fromEnv($pdo);
            if ($subs && $slug !== '') {
                foreach ($lang !== '' ? [$lang] : \BlogSite\I18n::ALL as $l) {
                    $subs->notifyArticle($slug, $l);
                }
            }
        } catch (\Throwable $e) {
            error_log('BlogSite subscriptions failed: ' . $e::class);
        }
    }

    private function articleMovePost(int $articleId): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        if (!$this->limiter()->allow('workflow', $id->oid, 60, 60)) {
            $this->plain(429, 'Zu viele Anfragen.');
            return;
        }
        $area = (string) ($_POST['area'] ?? '');
        try {
            $this->publishing()->moveArticle($id, $articleId, $area);
            $this->audit()->log('article.move', 'success', $id->oid, (string) $articleId, $area);
            $_SESSION['flash'] = ['message' => 'Artikel verschoben nach „' . (['blog' => 'Technischer Blog', 'recherche' => 'KI-Recherche', 'outside' => 'Persönlicher Blog'][$area] ?? $area) . '“. Die alte Adresse leitet weiter.', 'ok' => true];
        } catch (WorkflowDenied | DraftRejected $e) {
            $this->audit()->log('article.move', 'denied', $id->oid, (string) $articleId, 'rule');
            $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
        }
        $this->redirect('/workspace/artikel');
    }

    private function articleEdit(int $articleId): void
    {
        $id = $this->authorOrDeny('article-edit');
        if (!$id) {
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        $pdo = Db::pdo();
        try {
            if (!$this->encPolicy()->isPlain('draft_upload')) {
                throw new DraftRejected('Bearbeiten im Editor speichert Klartext. Ein Administrator muss dafür „Entwürfe hochladen“ auf Klartext stellen (Verschlüsselung).');
            }
            $f = \BlogSite\Editorial\ArticleForm::fromArticle($pdo, $articleId);
            if ($f === null || !(new \BlogSite\Editorial\Access($pdo))->canEditArticle($id, $articleId)) {
                throw new DraftRejected('Dieser Artikel ist dir nicht zum Bearbeiten zugewiesen. Bitte den Besitzer, einen Administrator oder Reviewer um die Zuweisung.');
            }
            $open = $pdo->prepare("SELECT id FROM drafts WHERE author_oid = ? AND published_article_id = ? AND status = 'DRAFT' AND is_plain = 1 LIMIT 1");
            $open->execute([$id->oid, $articleId]);
            $draft = $open->fetchColumn();
            if ($draft === false) {
                $r = (new DraftRepository($pdo))->savePlain($id->oid, null, (new \BlogSite\Editorial\DraftMedia($pdo))->compose(\BlogSite\Editorial\ArticleForm::compose($f), [], $id->oid));
                $v = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM article_versions WHERE article_id = ?');
                $v->execute([$articleId]);
                $pdo->prepare('UPDATE drafts SET published_article_id = ?, version_no = ? WHERE id = ? AND author_oid = ?')->execute([$articleId, (int) $v->fetchColumn(), $r['id'], $id->oid]);
                $draft = $r['id'];
                $this->audit()->log('article.edit_start', 'success', $id->oid, (string) $articleId);
            }
            $this->redirect('/workspace/entwuerfe/' . $draft . '/bearbeiten');
            return;
        } catch (DraftRejected $e) {
            $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
        }
        $this->redirect('/workspace/artikel');
    }

    private function publishing(): Publishing
    {
        return new Publishing(Db::pdo(), new Workflow(Env::get('SINGLE_PERSON_EXCEPTION') === '1'));
    }

    private function queuePage(string $area): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        $perm = $area === 'pruefungen' ? 'review.perform' : 'publish';
        $assignedReviewer = $area === 'pruefungen' && \BlogSite\Editorial\Hub::hasReviewAssignments($id, Db::pdo());
        if ((!$id->can($perm) && !$assignedReviewer) || in_array(Authorization::AGENT, $id->roles, true)) {
            $this->audit()->log('access.' . $area, 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $pub = $this->publishing();
        $this->render($area, $area === 'pruefungen' ? 'Prüfungen' : 'Veröffentlichung', [
            'identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true,
            'items' => $area === 'pruefungen' ? $pub->reviewQueue($id) : $pub->publishQueue($id),
            'versions' => $area === 'veroeffentlichen' ? $pub->articleVersions($id) : [],
            'ownInReview' => $area === 'pruefungen' ? (function () use ($id): int {
                $c = Db::pdo()->prepare("SELECT COUNT(*) FROM drafts WHERE status = 'IN_REVIEW' AND author_oid = ?");
                $c->execute([$id->oid]);
                return (int) $c->fetchColumn();
            })() : 0,
            'reviewPlain' => $this->encPolicy()->isPlain('review'), 'reviewOff' => $this->encPolicy()->isOff('review'),
            'publishPlain' => $this->encPolicy()->isPlain('publish'), 'publishOff' => $this->encPolicy()->isOff('publish'),
        ]);
    }

    private function encPolicy(): \BlogSite\Editorial\EncryptionPolicy
    {
        return new \BlogSite\Editorial\EncryptionPolicy(Db::pdo());
    }

    /** Klartext-Entwurf im Browser prüfen (nur wenn die Richtlinie 'Prüfen' = Klartext erlaubt). */
    private function reviewPlainView(string $draftId): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        $r = $this->encPolicy()->isPlain('review') ? $this->publishing()->reviewPlain($id, $draftId) : null;
        if ($r === null) {
            $this->audit()->log('draft.review_view', 'denied', $id->oid, $draftId);
            $this->notFound();
            return;
        }
        $this->audit()->log('draft.review_view', 'success', $id->oid, $draftId);
        $this->render('pruefung-ansicht', 'Prüfung', ['identity' => $id, 'csrf' => Session::csrfToken(), 'item' => $r]);
    }

    /** Verschlüsselungs-Richtlinie (ADR-CONNECT-015): globaler Schalter und je Methode. Nur Administratoren. */
    private function encryptionAdmin(string $method): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!$id->can('admin')) {
            $this->audit()->log('access.encryption', 'denied', $id->oid, null, 'no_role');
            $this->plain(403, 'Dafür fehlt dir eine Rolle.');
            return;
        }
        $pol = $this->encPolicy();
        if ($method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$this->limiter()->allow('encryption-admin', $id->oid, 10, 60)) {
                $this->plain(429, 'Zu viele Aktionen.');
                return;
            }
            $wasOff = $pol->globalOff();
            if (($_POST['global'] ?? 'on') === 'off' && !$wasOff && ($_POST['confirm_off'] ?? '') !== '1') {
                $_SESSION['flash'] = ['message' => 'Bitte bestätige, dass Inhalte unverschlüsselt auf dem Server liegen dürfen.', 'ok' => false];
                $this->redirect('/admin/verschluesselung');
                return;
            }
            $pol->save($_POST, $id->oid);
            $this->audit()->log('encryption.policy', 'success', $id->oid, ($_POST['global'] ?? 'on') === 'off' ? 'global=off' : 'global=on');
            $_SESSION['flash'] = ['message' => 'Verschlüsselungs-Einstellungen gespeichert.', 'ok' => true];
            $this->redirect('/admin/verschluesselung');
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $this->render('verschluesselung', 'Verschlüsselung', ['identity' => $id, 'csrf' => Session::csrfToken(), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true, 'policy' => $pol->snapshot()]);
    }

    private function reviewCipher(string $draftId): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        $bytes = $this->encPolicy()->isOff('review') ? null : $this->publishing()->reviewCiphertext($id, $draftId);
        if ($bytes === null) {
            $this->audit()->log('draft.review_download', 'denied', $id->oid, $draftId);
            $this->notFound();
            return;
        }
        $this->audit()->log('draft.review_download', 'success', $id->oid, $draftId);
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="entwurf-' . $draftId . '.age"');
        header('X-Content-Type-Options: nosniff');
        echo $bytes;
    }

    /** Zustandswechsel per POST: CSRF, Rate-Limit, Fachregeln im Publishing-Service, Audit mit neutraler Kennung. */
    private function workflowPost(string $area, string $draftId, string $action): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        if (!$this->limiter()->allow('workflow', $id->oid, 60, 60)) {
            $this->plain(429, 'Zu viele Anfragen.');
            return;
        }
        $pub = $this->publishing();
        $pol = $this->encPolicy();
        if (($area === 'pruefungen' && $pol->isOff('review')) || ($action === 'publizieren' && $pol->isOff('publish'))) {
            $_SESSION['flash'] = ['message' => 'Diese Methode ist in den Verschlüsselungs-Einstellungen gesperrt.', 'ok' => false];
            $this->redirect('/workspace/' . $area);
            return;
        }
        $msg = ['einreichen' => 'Zur Prüfung eingereicht.', 'zurueckziehen' => 'Zurückgezogen. Eine Freigabe gilt nicht mehr.', 'neufassung' => 'Neue Fassung begonnen. Die öffentliche Fassung bleibt bis zur nächsten Veröffentlichung bestehen.', 'freigeben' => 'Freigegeben.', 'ablehnen' => 'Abgelehnt und an den Autor zurückgegeben.', 'publizieren' => 'Veröffentlicht.', 'archivieren' => 'Archiviert.'][$action];
        try {
            match ($action) {
                'einreichen' => $pub->submit($id, $draftId, (string) ($_POST['hash'] ?? '')),
                'zurueckziehen' => $pub->withdraw($id, $draftId),
                'neufassung' => $pub->newVersion($id, $draftId),
                'freigeben' => $pub->approve($id, $draftId, (string) ($_POST['hash'] ?? '')),
                'ablehnen' => $pub->reject($id, $draftId),
                'archivieren' => $pub->archive($id, $draftId),
                'publizieren' => $this->doPublish($pub, $id, $draftId),
            };
            $this->audit()->log('workflow.' . $action, 'success', $id->oid, $draftId);
            $flash = ['message' => $msg, 'ok' => true];
        } catch (WorkflowDenied | DraftRejected $e) {
            $this->audit()->log('workflow.' . $action, 'denied', $id->oid, $draftId, 'rule');
            $flash = ['message' => $e->getMessage(), 'ok' => false];
        }
        $_SESSION['flash'] = $flash;
        $this->redirect('/workspace/' . $area);
    }

    private function restorePost(int $articleId, int $versionNo): void
    {
        $this->session();
        $id = Session::identity();
        if (!$id) {
            $this->redirect('/auth/login');
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        if (!$this->limiter()->allow('workflow', $id->oid, 60, 60)) {
            $this->plain(429, 'Zu viele Anfragen.');
            return;
        }
        try {
            $new = $this->publishing()->restoreVersion($id, $articleId, $versionNo);
            $this->audit()->log('article.restore', 'success', $id->oid, $articleId . ':v' . $versionNo . '->v' . $new);
            $_SESSION['flash'] = ['message' => 'Neue Version ' . $new . ' angelegt: Wiederherstellung von Version ' . $versionNo . ' (die bisherigen Versionen bleiben erhalten).', 'ok' => true];
        } catch (WorkflowDenied | DraftRejected $e) {
            $this->audit()->log('article.restore', 'denied', $id->oid, (string) $articleId, 'rule');
            $_SESSION['flash'] = ['message' => $e->getMessage(), 'ok' => false];
        }
        $this->redirect(($_POST['back'] ?? '') === 'versionen' ? '/workspace/artikel/' . $articleId . '/versionen' : '/workspace/veroeffentlichen');
    }

    /** Versionsverlauf, Einzelansicht (?v=) und Vergleich (?von=&nach=) eines veröffentlichten Artikels. */
    private function articleVersions(int $articleId, string $mode): void
    {
        $id = $this->authorOrDeny('article-versions');
        if (!$id) {
            return;
        }
        $vs = new \BlogSite\Editorial\Versions(Db::pdo());
        $article = $vs->article($articleId);
        if (!$article) {
            $this->plain(404, 'Artikel nicht gefunden.');
            return;
        }
        $message = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $list = $vs->list($articleId);
        $nums = array_map(static fn(array $r): int => (int) $r['version_no'], $list);
        $view = null;
        $diff = null;
        $from = (int) ($_GET['von'] ?? 0);
        $to = (int) ($_GET['nach'] ?? 0);
        if ($mode === 'vergleich') {
            if (!in_array($from, $nums, true) || !in_array($to, $nums, true)) {
                $this->plain(404, 'Version nicht gefunden.');
                return;
            }
            $diff = $vs->diff($articleId, $from, $to, ($_GET['voll'] ?? '') === '1');
        } elseif (isset($_GET['v'])) {
            $view = $vs->get($articleId, (int) $_GET['v']);
            if (!$view) {
                $this->plain(404, 'Version nicht gefunden.');
                return;
            }
        }
        $this->render('artikel-versionen', 'Versionen', ['identity' => $id, 'csrf' => Session::csrfToken(), 'article' => $article, 'list' => $list, 'view' => $view, 'diff' => $diff, 'from' => $from, 'to' => $to, 'canRestore' => $id->can('publish'), 'message' => $message['message'] ?? null, 'ok' => $message['ok'] ?? true]);
    }

    private function doPublish(Publishing $pub, \BlogSite\Auth\Identity $id, string $draftId): void
    {
        $f = $_FILES['package'] ?? null;
        if (($f === null || ($f['error'] ?? 0) === UPLOAD_ERR_NO_FILE) && $this->encPolicy()->isPlain('publish')) {
            $res = $pub->publishStored($id, $draftId); // Klartext-Entwurf: der gespeicherte Text wird veröffentlicht
            $this->notifySubscribers($res['slug'], '', Db::pdo());
            return;
        }
        if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name']) || ($f['size'] ?? 0) > Publishing::MAX_PACKAGE) {
            throw new DraftRejected('Veröffentlichungspaket fehlt oder ist zu groß (max. 12 MB).');
        }
        $res = $pub->publish($id, $draftId, (string) file_get_contents($f['tmp_name']));
        $this->notifySubscribers($res['slug'], '', Db::pdo());
    }

    private function draftItem(string $draftId, string $action, string $method): void
    {
        $id = $this->authorOrDeny($action);
        if (!$id) {
            return;
        }
        $repo = new DraftRepository(Db::pdo());
        if ($action === 'chiffrat' && $method === 'GET') {
            $d = $repo->find($draftId, $id->oid);
            if (!$d) {
                $this->notFound(); // fremde und unbekannte IDs sind nicht unterscheidbar
                return;
            }
            if ((int) ($d['is_plain'] ?? 0) === 1) {
                $this->notFound(); // Klartext-Entwurf: es gibt kein Chiffrat
                return;
            }
            $this->audit()->log('draft.download', 'success', $id->oid, $draftId);
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="entwurf-' . $draftId . '.age"');
            header('X-Content-Type-Options: nosniff');
            echo $d['ciphertext'];
            return;
        }
        if ($action === 'loeschen' && $method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            $done = $repo->delete($draftId, $id->oid);
            $this->audit()->log('draft.delete', $done ? 'success' : 'denied', $id->oid, $draftId);
            $_SESSION['flash'] = ['message' => $done ? 'Entwurf gelöscht.' : 'Entwurf nicht gefunden oder nicht löschbar.', 'ok' => $done];
            $this->redirect('/workspace/entwuerfe');
            return;
        }
        $this->notFound();
    }

    /* ---------------- Einrichtung ---------------- */

    private function setup(string $path, string $method): void
    {
        $secret = $this->setupSecret();
        $sub = new FileRateLimiter($this->config . '/rate', $secret);
        $subject = substr(hash_hmac('sha256', \BlogSite\Security\RateLimiter::clientIp($_SERVER), $secret), 0, 16);
        if (!$sub->allow('setup', $subject, 60, 60)) {
            $this->plain(429, 'Zu viele Anfragen.');
            return;
        }
        $this->session();
        $token = new BootstrapToken($this->config . '/bootstrap.json');
        $authorized = $this->setupAuthorized();

        if ($path === '/setup/token' && $method === 'POST') {
            if (!Session::csrfValid($_POST['csrf'] ?? null)) {
                $this->plain(403, 'Ungültige Anfrage.');
                return;
            }
            if (!$sub->allow('setup-token', $subject, 5, 60) || !$token->verify((string) ($_POST['token'] ?? ''))) {
                $this->setupPage('token', null, 'Token ungültig, abgelaufen oder zu viele Versuche.', 403);
                return;
            }
            session_regenerate_id(true);
            $_SESSION['setup_ok'] = time();
            $this->redirect('/setup');
            return;
        }
        if (!$authorized) {
            $this->setupPage('token', null, null, $path === '/setup' ? 200 : 403);
            return;
        }
        $_SESSION['setup_ok'] = time(); // gleitende Frist, 30 Minuten Inaktivität
        $wizard = new Wizard($this->root, $this->config, new SetupState($this->config . '/setup-state.json'));

        if ($path === '/setup/cert.cer' && $method === 'GET') {
            // Ausschließlich das öffentliche Zertifikat ist herunterladbar (SETUP-005).
            $file = $this->config . '/certs/blogsite-entra.cer';
            if (!is_file($file)) {
                $this->notFound();
                return;
            }
            header('Content-Type: application/pkix-cert');
            header('Content-Disposition: attachment; filename="blogsite-entra.cer"');
            readfile($file);
            return;
        }
        if ($path === '/setup' && $method === 'GET') {
            $this->setupPage('overview', $wizard, $this->flash());
            return;
        }
        if (!preg_match('#^/setup/step/(0[1-9]|1[0-4])$#', $path, $m)) {
            $this->notFound();
            return;
        }
        $step = $m[1];
        if ($method === 'GET') {
            if (!$wizard->unlocked($step)) {
                $this->flash('Zuerst die vorherigen Schritte abschließen.', false);
                $this->redirect('/setup');
                return;
            }
            $this->setupPage('step', $wizard, $this->flash(), 200, $step);
            return;
        }
        if (!Session::csrfValid($_POST['csrf'] ?? null)) {
            $this->plain(403, 'Ungültige Anfrage.');
            return;
        }
        if ($step === '14') {
            $this->finishSetup($wizard, $token);
            return;
        }
        $pdo = null;
        if (in_array($step, ['11', '13'], true)) {
            try {
                $pdo = Db::pdo();
                $pdo->query('SELECT 1');
            } catch (\Throwable) {
                $pdo = null;
            }
        }
        $r = $wizard->submit($step, $_POST, $pdo);
        $this->flash($r['message'], $r['ok']);
        $leave = $r['ok'] && (!in_array($step, ['05', '09', '10', '12'], true) || in_array($_POST['action'] ?? '', ['skip', 'finish'], true));
        $this->redirect($leave ? '/setup' : '/setup/step/' . $step);
    }

    private function finishSetup(Wizard $wizard, BootstrapToken $token): void
    {
        $r = $wizard->finish();
        if (!$r['ok']) {
            $this->flash($r['message'], false);
            $this->redirect('/setup/step/14');
            return;
        }
        try {
            $this->audit()->log('setup.completed', 'success', (new SetupState($this->config . '/setup-state.json'))->all()['admin']['oid'] ?? null);
        } catch (\Throwable) {
            error_log('BlogSite setup audit unavailable');
        }
        $token->invalidate();
        (new SetupState($this->config . '/setup-state.json'))->clear();
        unset($_SESSION['setup_ok']);
        $this->redirect('/');
    }

    private function setupAuthorized(): bool
    {
        return isset($_SESSION['setup_ok']) && time() - (int) $_SESSION['setup_ok'] < 1800;
    }

    /** Setzt (mit Argumenten) oder liest und löscht die einmalige Statusmeldung. @return array{message:string,ok:bool}|null */
    private function flash(?string $message = null, bool $ok = true): ?array
    {
        if ($message !== null) {
            $_SESSION['flash'] = ['message' => $message, 'ok' => $ok];
            return null;
        }
        $f = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return is_array($f) ? $f : null;
    }

    /** Anmeldung im Setup-Modus (Schritt 07): nur mit autorisierter Setup-Sitzung, ohne Datenbank. */
    private function setupAuth(string $path, string $method): void
    {
        $secret = $this->setupSecret();
        $sub = new FileRateLimiter($this->config . '/rate', $secret);
        $subject = substr(hash_hmac('sha256', \BlogSite\Security\RateLimiter::clientIp($_SERVER), $secret), 0, 16);
        $this->session();
        if ($method !== 'GET' || !$this->setupAuthorized() || !in_array($path, ['/auth/login', '/auth/callback'], true) || !$sub->allow('setup-auth', $subject, 20, 60)) {
            $this->notFound();
            return;
        }
        $state = new SetupState($this->config . '/setup-state.json');
        $oidc = $this->oidc();
        if (!$oidc) {
            $this->plain(503, 'Die Anmeldung ist noch nicht vollständig konfiguriert (Schritte 03 bis 05).');
            return;
        }
        if ($path === '/auth/login') {
            try {
                $req = $oidc->startAuthorization();
            } catch (OidcException $e) {
                $this->logOidcFailure('setup-start', $e);
                $this->plain(502, 'Der Identity Provider ist nicht erreichbar.');
                return;
            }
            $_SESSION['oidc'] = ['state' => $req['state'], 'nonce' => $req['nonce'], 'verifier' => $req['verifier']];
            $this->redirect($req['url']);
            return;
        }
        $stored = $_SESSION['oidc'] ?? null;
        unset($_SESSION['oidc']);
        try {
            if (!is_array($stored)) {
                throw new OidcException('kein Ablauf');
            }
            $identity = $oidc->completeAuthorization($_GET, $stored);
        } catch (OidcException $e) {
            $this->logOidcFailure('setup', $e);
            $this->flash('Anmeldung abgelehnt. Prüfe Redirect-URI, Zertifikat und Tenant.', false);
            $this->redirect('/setup/step/07');
            return;
        }
        // Keine regulaere Sitzung im Setup-Modus: nur die Administratorrolle wird bestaetigt.
        if (!in_array(Authorization::ADMIN, $identity->roles, true)) {
            $state->update(static function (array $s) use ($identity) {
                $s['admin_denied'] = ['roles' => $identity->roles, 'at' => time()];
                unset($s['admin']);
                return $s;
            });
            $this->flash('Anmeldung erfolgreich, aber die Rolle BlogSite.Admin fehlt. Weise sie in Entra zu und melde dich erneut an.', false);
            $this->redirect('/setup/step/07');
            return;
        }
        $state->update(static function (array $s) use ($identity) {
            $s['admin'] = ['oid' => $identity->oid, 'tid' => $identity->tid, 'name' => $identity->name, 'at' => time()];
            unset($s['admin_denied']);
            return $s;
        });
        $state->done('07');
        $this->flash('Anmeldung und Administratorrolle bestätigt.', true);
        $this->redirect('/setup/step/07');
    }

    /** @param Wizard|string|null $data */
    private function setupPage(string $mode, Wizard|string|null $data = null, ?array $flash = null, int $status = 200, string $step = ''): void
    {
        $vars = ['mode' => $mode, 'csrf' => Session::csrfToken(), 'flash' => $flash];
        if ($mode === 'token') {
            $vars['flash'] = $data !== null ? ['message' => (string) $data, 'ok' => false] : null;
        } elseif ($mode === 'overview') {
            $vars['steps'] = $data->overview();
        } else {
            $vars['step'] = $step;
            $vars['label'] = Wizard::STEPS[$step][0];
            $vars['optional'] = Wizard::STEPS[$step][1];
            $vars['status'] = $step === '01' ? 'always' : (new SetupState($this->config . '/setup-state.json'))->status($step);
            $viewPdo = null;
            if ($step === '13') {
                try {
                    $viewPdo = Db::pdo();
                    $viewPdo->query('SELECT 1');
                } catch (\Throwable) {
                    $viewPdo = null;
                }
            }
            $vars['d'] = $data->view($step, $viewPdo);
            if ($step === '01') {
                $pdo = null;
                try {
                    $pdo = Db::pdo();
                    $pdo->query('SELECT 1');
                } catch (\Throwable) {
                    $pdo = null;
                }
                $https = ($_SERVER['HTTPS'] ?? '') === 'on' || in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true); // Loopback nur für die Entwicklung
                $vars['checks'] = (new SystemCheck())->run($this->config, $this->root . '/public', $https, $pdo);
                $vars['blocked'] = SystemCheck::blocks($vars['checks']);
                (new SetupState($this->config . '/setup-state.json'))->done('01');
            }
        }
        http_response_code($status);
        $this->render('setup', 'Einrichtung', $vars);
    }

    /** Vor der Konfiguration existiert kein APP_SECRET: ein eigener, nur lokal gespeicherter Zufallswert (0600) für die Limits. */
    private function setupSecret(): string
    {
        $s = Env::get('APP_SECRET');
        if ($s && strlen($s) >= 32) {
            return $s;
        }
        $f = $this->config . '/setup.secret';
        if (!is_file($f)) {
            if (!is_dir($this->config)) {
                mkdir($this->config, 0700, true);
            }
            file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);
            @chmod($f, 0600);
        }
        return (string) file_get_contents($f);
    }

    /* ---------------- Hilfen ---------------- */

    private function session(): void
    {
        Session::start($this->config . '/sessions', str_starts_with((string) Env::get('APP_URL', ''), 'https://'), $this->policy());
    }

    private function policy(): \BlogSite\Auth\SessionPolicy
    {
        return \BlogSite\Auth\SessionPolicy::fromEnv(Env::get('SESSION_REVALIDATE_SECONDS'));
    }

    /**
     * Stille Neubestätigung der Rollen bei Entra. GET: Weiterleitung (prompt=none) und Rückkehr zur Seite; schreibende Anfragen werden
     * nicht ausgeführt (kein Datenverlust durch Umleitung), die Person lädt die Seite neu. Ohne konfigurierte Anmeldung (Dev) nicht aktiv.
     * @return bool true = Anfrage wurde hier beantwortet
     */
    private function revalidate(string $path, string $method): bool
    {
        if (!preg_match('#^/(workspace|admin|audit)(/|$)#', $path) || !$this->oidc()) {
            return false;
        }
        $this->session();
        $d = \BlogSite\Auth\SessionRevalidation::decide(Session::identity() !== null, Session::revalidatedAt(), $this->policy(), time(), $method);
        if ($d === 'redirect') {
            $q = (string) ($_SERVER['QUERY_STRING'] ?? '');
            $this->redirect('/auth/login?r=1&to=' . rawurlencode($path . ($q !== '' ? '?' . $q : '')));
            return true;
        }
        if ($d === 'deny') {
            $this->plain(409, 'Deine Sitzung muss kurz bei Microsoft bestätigt werden. Die Aktion wurde nicht ausgeführt: Bitte lade die Seite neu und wiederhole sie.');
            return true;
        }
        return false;
    }

    private function secret(): string
    {
        $s = Env::get('APP_SECRET');
        if (!$s || strlen($s) < 32) {
            throw new \RuntimeException('APP_SECRET fehlt');
        }
        return $s;
    }

    private function limiter(): RateLimiter
    {
        return new RateLimiter(Db::pdo(), $this->secret());
    }

    private function audit(): AuditLog
    {
        return new AuditLog(Db::pdo(), $this->limiter()->subject());
    }

    /** Ursache einer abgelehnten Anmeldung ins Server-Log (feste Meldung + Fehlercode von Entra; nie Codes, Tokens oder Namen). */
    private function logOidcFailure(string $ctx, OidcException $e): void
    {
        $err = is_string($_GET['error'] ?? null) ? preg_replace('/[^a-z_]/', '', substr((string) $_GET['error'], 0, 40)) : '';
        $aad = is_string($_GET['error_description'] ?? null) && preg_match('/AADSTS\d{4,7}/', (string) $_GET['error_description'], $m) ? $m[0] : '';
        error_log(sprintf('BlogSite oidc[%s]: %s%s%s', $ctx, $e->getMessage(), $err !== '' ? ' error=' . $err : '', $aad !== '' ? ' ' . $aad : ''));
    }

    private function oidc(): ?OidcClient
    {
        $tenant = Env::get('ENTRA_TENANT_ID');
        $client = Env::get('ENTRA_CLIENT_ID');
        $base = rtrim((string) Env::get('APP_URL', ''), '/');
        $cert = Env::get('ENTRA_CERT_PATH');
        $key = Env::get('ENTRA_KEY_PATH');
        if (!$tenant || !$client || !str_starts_with($base, 'http') || !$cert || !$key || !is_file($cert) || !is_file($key)) {
            return null;
        }
        // Redirect-URI aus der konfigurierten Basis-URL, nie aus dem Host-Header
        return new OidcClient($tenant, $client, $base . '/auth/callback', (string) file_get_contents($cert), (string) file_get_contents($key), new CurlHttp());
    }

    private function redirect(string $to): void
    {
        http_response_code(302);
        header('Location: ' . $to);
    }

    private function notFound(): void
    {
        $this->plain(404, 'Nicht gefunden');
    }

    private function plain(int $status, string $text): void
    {
        http_response_code($status);
        $this->render('plainmsg', 'Hinweis', ['text' => $text]);
    }

    /** @param array<string,mixed> $vars */
    private function render(string $template, string $title, array $vars): void
    {
        header('Content-Type: text/html; charset=utf-8');
        echo View::render('layout-app', ['title' => $title, 'identity' => $vars['identity'] ?? null, 'csrf' => $vars['csrf'] ?? '', 'content' => View::render($template, $vars)]);
    }
}
