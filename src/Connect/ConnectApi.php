<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use BlogSite\Security\{AuditLog, RateLimiter};

/** /api/connect/*: Kopplung (ohne Signatur, mit Kopplungscode), Status und Zertifikatserneuerung (signiert). Antworten JSON. */
final class ConnectApi
{
    public const SERVER_API = 2; // 2: autonome Agenten (Push, ADR-CONNECT-009); additiv zu 1

    public function __construct(
        private readonly ConnectService $svc,
        private readonly ConnectVerifier $verifier,
        private readonly AuditLog $audit,
        private readonly RateLimiter $limiter,
        private readonly string $subject,
        private readonly ?\BlogSite\Editorial\DraftRepository $drafts = null,
        private readonly ?AgentPush $push = null,
        private readonly ?\Closure $afterResult = null, // z. B. Benachrichtigung; Fehler dürfen die Antwort nie beeinflussen
        private readonly ?\BlogSite\Identity\AgentUsers $agentUsers = null,
        private readonly ?\BlogSite\Mcp\Jobs $jobs = null,
    ) {
    }

    /** @param array{method:string,uri:string,headers:array<string,string>,body:string} $req @return array{0:int,1:array<string,mixed>} */
    public function handle(string $path, array $req): array
    {
        $isDraft = (bool) preg_match('#^/api/connect/drafts(/[0-9A-Z]{26})?$#', $path, $dm);
        $isPush = (bool) preg_match('#^/api/connect/agent/(sync|events|results|commands/ack|definition|auth/exchange|jobs|catalogs|engineering)$#', $path, $pm);
        if (strlen($req['body']) > ($isDraft ? \BlogSite\Editorial\DraftRepository::MAX_BYTES + 1 : ($isPush ? ($pm[1] === 'results' ? 12 * 1024 * 1024 : (in_array($pm[1], ['catalogs', 'engineering'], true) ? 1048576 : 131072)) : 16384))) {
            return [413, ['error' => 'too_large']];
        }
        if ($path === '/api/connect/pair') {
            return $req['method'] === 'POST' ? $this->pair($req['body']) : [405, ['error' => 'method_not_allowed']];
        }
        $routes = ['/api/connect/status' => ['GET'], '/api/connect/renew' => ['POST']];
        if ($isDraft) {
            $routes[$path] = isset($dm[1]) ? ['POST'] : ['GET', 'POST']; // Liste/Neuanlage ohne ID, Aktualisierung mit ID
        }
        if ($isPush) {
            $routes[$path] = ['POST'];
        }
        if (!isset($routes[$path])) {
            return [404, ['error' => 'not_found']];
        }
        if (!in_array($req['method'], $routes[$path], true)) {
            return [405, ['error' => 'method_not_allowed']];
        }
        if (!$this->limiter->allow('connect-req', $this->subject, 300, 60)) { // begrenzt Fehlversuche und Audit-Einträge unauthentifizierter Absender
            return [429, ['error' => 'rate_limited']];
        }
        $who = $this->verifier->authenticate($req, $path === '/api/connect/status');
        if ($who === null) {
            return [401, ['error' => 'unauthorized']];
        }
        if ($who['limited']) {
            return [429, ['error' => 'rate_limited']];
        }
        if ($isDraft) {
            return $this->draft($who, $req, $dm[1] ?? null);
        }
        if ($isPush) {
            return $this->agentPush($who, $req['body'], $pm[1]);
        }
        if ($path === '/api/connect/status') {
            return [200, ['status' => $who['status'], 'name' => $who['name'], 'scopes' => $who['scopes'], 'api' => self::SERVER_API]];
        }
        $in = json_decode($req['body'], true);
        $fp = is_array($in) && is_string($in['certificate'] ?? null) ? $this->svc->stageRenewal($who['connection_id'], $in['certificate']) : null;
        if ($fp === null) {
            return [400, ['error' => 'bad_request']];
        }
        $this->audit->log('connect.renew.staged', 'success', $who['oid'], null, substr($fp, 0, 12));
        return [200, ['staged' => $fp]];
    }

    /**
     * Verschlüsselte Entwürfe für den zugeordneten Autor. Nur Status DRAFT; Einreichen, Prüfen und Freigeben bleiben der Weboberfläche
     * (Rollen, Review, Manifest-Freigabe) vorbehalten und sind über Connect nie möglich.
     * @param array<string,mixed> $who @param array{method:string,body:string} $req @return array{0:int,1:array<string,mixed>}
     */
    private function draft(array $who, array $req, ?string $suffix): array
    {
        if (!in_array('author.submit', $who['scopes'], true) || $who['status'] !== 'active' || $this->drafts === null) {
            $this->audit->log('connect.draft', 'denied', $who['oid'], null, 'no_scope');
            return [403, ['error' => 'forbidden']];
        }
        $owner = $this->svc->ownerOf($who['connection_id']);
        if ($owner === null) {
            $this->audit->log('connect.draft', 'denied', $who['oid'], null, 'no_owner');
            return [403, ['error' => 'no_owner']];
        }
        if (!$this->limiter->allow('connect-draft', $who['oid'], 30, 60)) {
            return [429, ['error' => 'rate_limited']];
        }
        if ($req['method'] === 'GET') {
            return [200, ['drafts' => array_map(static fn($d) => ['id' => $d['id'], 'status' => $d['status'], 'version' => (int) $d['version_no'], 'size' => (int) $d['size'], 'updated_at' => $d['updated_at']], $this->drafts->listFor($owner))]];
        }
        try {
            $r = $this->drafts->save($owner, $suffix === null ? null : ltrim($suffix, '/'), $req['body']);
        } catch (\BlogSite\Editorial\DraftRejected $e) {
            $this->audit->log('connect.draft', 'denied', $who['oid'], null, 'rejected');
            return [422, ['error' => 'rejected', 'message' => $e->getMessage()]];
        }
        $this->audit->log($r['created'] ? 'draft.create' : 'draft.update', 'success', $who['oid'], $r['id'], 'via_connect,owner=' . substr(hash('sha256', $owner), 0, 8));
        return [$r['created'] ? 201 : 200, $r];
    }

    /**
     * Push-Schnittstelle autonomer Agenten (ADR-CONNECT-009): nur über die eigene, aktive Verbindung; kein globaler Scope, keine Veröffentlichung.
     * @param array<string,mixed> $who @return array{0:int,1:array<string,mixed>}
     */
    private function agentPush(array $who, string $body, string $op): array
    {
        $need = $op === 'results' ? 'agent.result' : 'agent.sync';
        if (!in_array($need, $who['scopes'], true) || $who['status'] !== 'active' || $this->push === null) {
            $this->audit->log('connect.agent.' . $op, 'denied', $who['oid'], null, 'no_scope');
            return [403, ['error' => 'forbidden']];
        }
        if (!$this->limiter->allow('connect-push', $who['oid'], 120, 60)) {
            return [429, ['error' => 'rate_limited']];
        }
        $in = json_decode($body, true);
        if (!is_array($in) || array_is_list($in)) {
            return [400, ['error' => 'bad_request']];
        }
        $cid = (int) $who['connection_id'];
        try {
            switch ($op) {
                case 'sync':
                    $out = [200, $this->push->sync($cid, $in)];
                    break;
                case 'events':
                    $out = [200, $this->push->events($cid, $in)];
                    break;
                case 'definition':
                    $out = [200, $this->push->propose($cid, $in)];
                    break;
                case 'auth/exchange':
                    // Einlösen eines runtime-gebundenen, einmaligen Autorisierungscodes (ADR-IAM-013); einheitlicher Fehler, kein Hinweis auf den Grund
                    $u = $this->agentUsers !== null && is_string($in['code'] ?? null) && is_string($in['verifier'] ?? null) ? $this->agentUsers->exchange($cid, $in['code'], $in['verifier']) : null;
                    $out = $u === null ? [400, ['error' => 'invalid_grant']] : [200, ['user' => ['oid' => $u['oid'], 'name' => $u['name']], 'role' => $u['role'], 'sv' => $u['sv']]];
                    break;
                case 'catalogs':
                    $out = [200, $this->push->catalogs($cid, $in)];
                    break;
                case 'commands/ack':
                    $out = [200, $this->push->ack($cid, $in)];
                    break;
                case 'engineering':
                    $out = [200, $this->push->engineering($cid, $in)];
                    break;
                case 'jobs':
                    // Auftragsabruf und Statusmeldung der Runtime (ADR-CONNECT-012): nur Gruppenmitglieder, nur eigene Aufträge
                    $jid = is_string($in['jobId'] ?? null) && preg_match('/^[0-9A-Z]{26}$/', $in['jobId']) === 1 ? $in['jobId'] : throw new \InvalidArgumentException('jobId');
                    if ($this->jobs === null) {
                        $out = [404, ['error' => 'not_found']];
                    } elseif (($in['op'] ?? '') === 'claim') {
                        $c = $this->jobs->claim($cid, $jid);
                        $out = $c === null ? [404, ['error' => 'gone']] : [200, $c];
                    } elseif (($in['op'] ?? '') === 'report') {
                        $out = [200, ['applied' => $this->jobs->report($cid, $jid, (string) ($in['state'] ?? ''), is_string($in['code'] ?? null) ? $in['code'] : null)]];
                    } else {
                        throw new \InvalidArgumentException('op');
                    }
                    break;
                default:
                    $out = $this->push->result($cid, $in);
                    if (in_array($out[0], [200, 201], true) && $out[1]['duplicate'] === false && $this->afterResult) {
                        try {
                            ($this->afterResult)();
                        } catch (\Throwable $e) {
                            error_log('BlogSite after-result failed: ' . $e::class);
                        }
                    }
            }
        } catch (\InvalidArgumentException) {
            $this->audit->log('connect.agent.' . $op, 'denied', $who['oid'], null, 'bad_request');
            return [400, ['error' => 'bad_request']];
        } catch (StaleAssignment) {
            $this->audit->log('connect.agent.' . $op, 'denied', $who['oid'], null, 'not_assigned');
            return [409, ['error' => 'not_assigned']];
        }
        $this->audit->log('connect.agent.' . $op, $out[0] < 400 ? 'success' : 'denied', $who['oid'], null, $out[0] < 400 ? ($out[1]['duplicate'] ?? false ? 'duplicate' : 'ok') : (string) ($out[1]['error'] ?? 'error'));
        return $out;
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function pair(string $body): array
    {
        // Schutz vor automatisiertem Raten: je Absender und global begrenzt (einheitliche Antwort)
        if (!$this->limiter->allow('connect-pair', $this->subject, 10, 600) || !$this->limiter->allow('connect-pair-all', 'all', 60, 3600)) {
            return [429, ['error' => 'rate_limited']];
        }
        $in = json_decode($body, true);
        $res = is_array($in) && is_string($in['code'] ?? null) && is_string($in['certificate'] ?? null) && is_string($in['proof'] ?? null) && is_int($in['created'] ?? null)
            ? $this->svc->pair($in['code'], $in['certificate'], $in['proof'], $in['created']) : null;
        if ($res === null) {
            $this->audit->log('connect.pair', 'denied', null, null, 'invalid');
            return [400, ['error' => 'invalid_pairing']];
        }
        $this->audit->log('connect.pair', 'success', 'connect:' . $res['connection_id'], null, substr($res['fingerprint'], 0, 12));
        return [200, $res + ['api' => self::SERVER_API]];
    }
}
