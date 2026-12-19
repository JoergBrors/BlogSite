<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use BlogSite\Auth\Authorization;
use BlogSite\Security\{AuditLog, RateLimiter};

/**
 * Agent-API /api/agent/* (nur Bearer-Access-Tokens, keine Sitzung, kein Cookie). Antworten sind JSON.
 * Scheduler (tick), Claim/Heartbeat, Ergebnis-Upload und Fehlermeldung sind getrennte Berechtigungen; es gibt keine Publikationsroute.
 */
final class AgentApi
{
    public function __construct(
        private readonly JobQueue $queue,
        private readonly Scheduler $scheduler,
        private readonly Registry $registry,
        private readonly MachineTokenVerifier $verifier,
        private readonly AuditLog $audit,
        private readonly RateLimiter $limiter,
        private readonly ?McpServers $mcp = null,
        private readonly ?\BlogSite\Pool\PoolService $pool = null,
        private readonly ?\Closure $afterResult = null, // z. B. Benachrichtigung; Fehler dürfen die Antwort nie beeinflussen
    ) {
    }

    /** @param array{oid:string,scopes:list<string>}|null $signed Connect-Identität (null = Entra-Bearer-Token) @return array{0:int,1:array<string,mixed>} [HTTP-Status, JSON-Körper] */
    public function handle(string $method, string $path, ?string $authorization, string $body, ?array $signed = null): array
    {
        if ($method !== 'POST') {
            return [405, ['error' => 'method_not_allowed']];
        }
        if ($signed !== null) { // bereits geprüfte Connect-Identität (RFC-9421-Signatur, ADR-CONNECT-002)
            $who = ['oid' => $signed['oid'], 'roles' => []];
        } else {
            if (!is_string($authorization) || !preg_match('/^Bearer ([A-Za-z0-9._~+\/=-]+)$/', $authorization, $m)) {
                return [401, ['error' => 'unauthorized']];
            }
            $who = $this->verifier->verify($m[1]);
            if ($who === null) {
                $this->audit->log('agent.auth', 'denied', null, null, 'bad_token');
                return [401, ['error' => 'unauthorized']];
            }
        }
        $oid = $who['oid'];
        $perm = match (true) {
            $path === '/api/agent/jobs/tick' => 'agent.tick',
            $path === '/api/agent/jobs/claim' => 'agent.claim',
            (bool) preg_match('#^/api/agent/jobs/\d{1,18}/(heartbeat|fail)$#', $path) => 'agent.claim',
            (bool) preg_match('#^/api/agent/jobs/\d{1,18}/result$#', $path) => 'agent.result',
            in_array($path, ['/api/agent/pool/config', '/api/agent/pool/key/propose', '/api/agent/pool/key/promote'], true) => 'agent.pool',
            default => null,
        };
        if ($perm === null) {
            return [404, ['error' => 'not_found']];
        }
        if ($signed !== null ? !in_array($perm, $signed['scopes'], true) : !Authorization::can($who['roles'], $perm)) {
            $this->audit->log('agent.' . $perm, 'denied', $oid, null, 'forbidden');
            return [403, ['error' => 'forbidden']];
        }
        if (!$this->limiter->allow('agent-api', $oid, 120, 60)) {
            return [429, ['error' => 'rate_limited']];
        }
        $in = $body === '' ? [] : json_decode($body, true);
        if (!is_array($in) || (strlen($body) > 12 * 1024 * 1024)) {
            return [400, ['error' => 'bad_request']];
        }
        if (str_starts_with($path, '/api/agent/pool/')) {
            return $this->pool($path, $oid, $in);
        }
        if ($path === '/api/agent/jobs/tick') {
            $n = $this->scheduler->tick();
            $this->audit->log('agent.tick', 'success', $oid, null, "created={$n}");
            return [200, ['created' => $n]];
        }
        if ($path === '/api/agent/jobs/claim') {
            $job = $this->queue->claim($oid);
            if ($job === null) {
                return [200, ['job' => null]];
            }
            $def = $this->registry->definition($job['agent_id'], $job['config_version']);
            $this->audit->log('agent.claim', 'success', $oid, (string) $job['id']);
            return [200, ['job' => ['id' => $job['id'], 'fence' => $job['fence'], 'lease_until' => $job['lease_until'], 'attempt' => $job['attempt'], 'definition' => $def, 'mcp_servers' => $this->mcp?->resolve($def['mcp_servers'] ?? []) ?? []]]];
        }
        preg_match('#^/api/agent/jobs/(\d+)/(heartbeat|fail|result)$#', $path, $p);
        $id = (int) $p[1];
        $fence = $in['fence'] ?? null;
        if (!is_int($fence) || $fence < 1) {
            return [400, ['error' => 'bad_request']];
        }
        switch ($p[2]) {
            case 'heartbeat':
                $r = $this->queue->heartbeat($id, $fence);
                return $r === 'ok' ? [200, ['lease_until' => $this->queue->row($id)['lease_until']]] : [409, ['error' => $r === 'budget' ? 'budget_exceeded' : 'stale']];
            case 'fail':
                $code = is_string($in['code'] ?? null) ? $in['code'] : 'runner_error';
                $r = $this->queue->fail($id, $fence, $code, ($in['retryable'] ?? false) === true, is_int($in['retry_after'] ?? null) ? $in['retry_after'] : null);
                $this->audit->log('agent.fail', $r === 'stale' ? 'denied' : 'success', $oid, (string) $id, $r);
                return $r === 'stale' ? [409, ['error' => 'stale']] : [200, ['state' => $r]];
            default: // result
                $raw = is_string($in['ciphertext_b64'] ?? null) ? base64_decode($in['ciphertext_b64'], true) : false;
                if ($raw === false) {
                    return [400, ['error' => 'bad_request']];
                }
                $cost = is_int($in['cost_cents'] ?? null) && $in['cost_cents'] >= 0 ? $in['cost_cents'] : null;
                $run = is_string($in['provider_run_id'] ?? null) && preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $in['provider_run_id']) ? $in['provider_run_id'] : null;
                $r = $this->queue->complete($id, $fence, $raw, $run, $cost);
                $this->audit->log('agent.result', in_array($r, ['ok', 'duplicate'], true) ? 'success' : 'denied', $oid, (string) $id, $r);
                if ($r === 'ok' && $this->afterResult) {
                    try {
                        ($this->afterResult)();
                    } catch (\Throwable $e) {
                        error_log('BlogSite after-result failed: ' . $e::class);
                    }
                }
                return match ($r) {
                    'ok', 'duplicate' => [200, ['state' => 'succeeded', 'duplicate' => $r === 'duplicate']],
                    'invalid' => [422, ['error' => 'not_age_ciphertext']],
                    default => [409, ['error' => $r]],
                };
        }
    }

    /** Pool-Konfiguration (ADR-INFRA-006). Nur die eigene Identität; die Antwort ist age-Chiffrat, nie Klartext. @param array<string,mixed> $in @return array{0:int,1:array<string,mixed>} */
    private function pool(string $path, string $oid, array $in): array
    {
        if ($this->pool === null) {
            return [503, ['error' => 'pool_unavailable']];
        }
        try {
            if ($path === '/api/agent/pool/config') {
                $b = $this->pool->bundleFor($oid);
                $this->audit->log('pool.config', $b ? 'success' : 'denied', $oid, null, $b ? 'v' . $b['version'] : 'unknown_identity');
                return $b ? [200, ['ciphertext_b64' => $b['ciphertext'], 'version' => $b['version'], 'recipients' => $b['recipients']]] : [404, ['error' => 'not_found']];
            }
            if ($path === '/api/agent/pool/key/propose') {
                $fp = $this->pool->proposeKey($oid, is_string($in['recipient'] ?? null) ? $in['recipient'] : '');
                $this->audit->log('pool.key.propose', 'success', $oid, null, $fp);
                return [200, ['fingerprint' => $fp, 'state' => 'waiting_for_confirmation']];
            }
            $ok = $this->pool->promoteKey($oid, is_string($in['fingerprint'] ?? null) ? $in['fingerprint'] : '');
            $this->audit->log('pool.key.promote', $ok ? 'success' : 'denied', $oid);
            return $ok ? [200, ['state' => 'active']] : [409, ['error' => 'not_confirmed']];
        } catch (\InvalidArgumentException) {
            return [422, ['error' => 'invalid']];
        } catch (\RuntimeException) {
            $this->audit->log('pool.error', 'failure', $oid);
            return [500, ['error' => 'pool_error']];
        }
    }
}
