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
    ) {
    }

    /** @param array{method:string,uri:string,headers:array<string,string>,body:string} $req @return array{0:int,1:array<string,mixed>} */
    public function handle(string $path, array $req): array
    {
        if (strlen($req['body']) > 16384) {
            return [413, ['error' => 'too_large']];
        }
        if ($path === '/api/connect/pair') {
            return $req['method'] === 'POST' ? $this->pair($req['body']) : [405, ['error' => 'method_not_allowed']];
        }
        $routes = ['/api/connect/status' => 'GET', '/api/connect/renew' => 'POST'];
        if (!isset($routes[$path])) {
            return [404, ['error' => 'not_found']];
        }
        if ($req['method'] !== $routes[$path]) {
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
