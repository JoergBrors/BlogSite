<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use BlogSite\Security\{AuditLog, RateLimiter};

/** /api/connect/*: Kopplung (ohne Signatur, mit Kopplungscode), Status und Zertifikatserneuerung (signiert). Antworten JSON. */
final class ConnectApi
{
    public const SERVER_API = 1;

    public function __construct(
        private readonly ConnectService $svc,
        private readonly ConnectVerifier $verifier,
        private readonly AuditLog $audit,
        private readonly RateLimiter $limiter,
        private readonly string $subject,
        private readonly ?\BlogSite\Editorial\DraftRepository $drafts = null,
    ) {
    }

    /** @param array{method:string,uri:string,headers:array<string,string>,body:string} $req @return array{0:int,1:array<string,mixed>} */
    public function handle(string $path, array $req): array
    {
        $isDraft = (bool) preg_match('#^/api/connect/drafts(/[0-9A-Z]{26})?$#', $path, $dm);
        if (strlen($req['body']) > ($isDraft ? \BlogSite\Editorial\DraftRepository::MAX_BYTES + 1 : 16384)) {
            return [413, ['error' => 'too_large']];
        }
        if ($path === '/api/connect/pair') {
            return $req['method'] === 'POST' ? $this->pair($req['body']) : [405, ['error' => 'method_not_allowed']];
        }
        $routes = ['/api/connect/status' => ['GET'], '/api/connect/renew' => ['POST']];
        if ($isDraft) {
            $routes[$path] = isset($dm[1]) ? ['POST'] : ['GET', 'POST']; // Liste/Neuanlage ohne ID, Aktualisierung mit ID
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
