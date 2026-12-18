<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use PDO;

/**
 * Jobzustand in MariaDB (ADR-INFRA-005): atomarer Claim mit Lease, Fencing-Token, Backoff mit Jitter, idempotente Ergebnisse.
 * Zustände: queued → leased → running → succeeded | retry_wait → … | failed | cancelled. "succeeded" heißt nur: Ciphertext sicher abgelegt.
 * Alle Zeiten UTC; $now und $rand sind injizierbar (Tests).
 */
final class JobQueue
{
    public const MAX_RESULT_BYTES = 8 * 1024 * 1024;
    public const ERROR_CODES = ['provider_timeout', 'provider_rate_limited', 'provider_error', 'invalid_output', 'budget_exceeded', 'runner_error', 'cancelled'];

    public function __construct(private readonly PDO $pdo, private readonly \Closure $now, private readonly ?\Closure $rand = null)
    {
    }

    private function ts(?\DateTimeImmutable $t = null): string
    {
        return ($t ?? ($this->now)())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function plus(int $seconds): string
    {
        return $this->ts(($this->now)()->modify("+{$seconds} seconds"));
    }

    /** Legt einen Job an; doppelte Trigger (gleiche Idempotenzkennung) erzeugen keinen zweiten. @return int|null Job-ID, null bei Duplikat */
    public function enqueue(int $agentId, int $version, string $kind, ?\DateTimeImmutable $window, int $maxAttempts): ?int
    {
        $idem = hash('sha256', $kind === 'schedule' && $window ? "{$agentId}|{$version}|" . $window->setTimezone(new \DateTimeZone('UTC'))->format('c') : "manual|{$agentId}|" . bin2hex(random_bytes(16)));
        $st = $this->pdo->prepare('INSERT IGNORE INTO agent_jobs (agent_id, config_version, idempotency_key, trigger_kind, window_utc, state, max_attempts, available_at, created_at) VALUES (?,?,?,?,?,\'queued\',?,?,?)');
        $st->execute([$agentId, $version, $idem, $kind, $window ? $this->ts($window) : null, $maxAttempts, $this->ts(), $this->ts()]);
        return $st->rowCount() === 1 ? (int) $this->pdo->lastInsertId() : null;
    }

    /**
     * Beansprucht den ältesten fälligen Job eines aktiven Agenten unter Beachtung von Parallelität und Tagesbudget.
     * @return array{id:int,agent_id:int,fence:int,lease_until:string,attempt:int,config_version:int}|null
     */
    public function claim(string $workerOid): ?array
    {
        $this->reap();
        $now = $this->ts();
        $cands = $this->pdo->prepare("SELECT j.id, j.agent_id, j.config_version FROM agent_jobs j JOIN agents a ON a.id = j.agent_id WHERE a.enabled = 1 AND j.state IN ('queued','retry_wait') AND j.available_at <= ? ORDER BY j.available_at, j.id LIMIT 20");
        $cands->execute([$now]);
        foreach ($cands->fetchAll() as $c) {
            $def = (new Registry($this->pdo, $this->now))->definition((int) $c['agent_id'], (int) $c['config_version']);
            if ($def === null) {
                continue;
            }
            $this->pdo->beginTransaction();
            try {
                $this->pdo->prepare('SELECT id FROM agents WHERE id = ? FOR UPDATE')->execute([$c['agent_id']]); // serialisiert Claims je Agent
                $act = $this->pdo->prepare("SELECT COUNT(*) FROM agent_jobs WHERE agent_id = ? AND state IN ('leased','running')");
                $act->execute([$c['agent_id']]);
                if ((int) $act->fetchColumn() >= $def['concurrency'] || $this->dayBudgetExhausted((int) $c['agent_id'], $def)) {
                    $this->pdo->rollBack();
                    continue;
                }
                $lease = $this->plus($def['lease_seconds']);
                $up = $this->pdo->prepare("UPDATE agent_jobs SET state = 'leased', fence = fence + 1, attempts = attempts + 1, lease_until = ?, worker_oid = ?, started_at = COALESCE(started_at, ?), error_code = NULL WHERE id = ? AND state IN ('queued','retry_wait') AND available_at <= ?");
                $up->execute([$lease, $workerOid, $now, $c['id'], $now]);
                if ($up->rowCount() !== 1) { // ein anderer Worker war schneller
                    $this->pdo->rollBack();
                    continue;
                }
                $row = $this->pdo->query('SELECT fence, attempts FROM agent_jobs WHERE id = ' . (int) $c['id'])->fetch();
                $this->pdo->commit();
                return ['id' => (int) $c['id'], 'agent_id' => (int) $c['agent_id'], 'fence' => (int) $row['fence'], 'lease_until' => $lease, 'attempt' => (int) $row['attempts'], 'config_version' => (int) $c['config_version']];
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }
        return null;
    }

    /** Fehlende Kosten gelten nicht als 0: unbekannte Kosten werden mit dem Höchstwert je Lauf angesetzt. */
    private function dayBudgetExhausted(int $agentId, array $def): bool
    {
        $perDay = $def['budget']['max_cost_cents_per_day'];
        if ($perDay <= 0) {
            return false;
        }
        $st = $this->pdo->prepare("SELECT cost_cents FROM agent_jobs WHERE agent_id = ? AND state IN ('succeeded','failed') AND finished_at > ?");
        $st->execute([$agentId, $this->ts(($this->now)()->modify('-24 hours'))]);
        $sum = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) {
            $sum += $c === null ? $def['budget']['max_cost_cents_per_run'] : (int) $c;
        }
        return $sum >= $perDay;
    }

    /** Verlängert die Lease. @return 'ok'|'stale'|'budget' */
    public function heartbeat(int $jobId, int $fence): string
    {
        $row = $this->row($jobId);
        if (!$row || (int) $row['fence'] !== $fence || !in_array($row['state'], ['leased', 'running'], true)) {
            return 'stale';
        }
        $def = (new Registry($this->pdo, $this->now))->definition((int) $row['agent_id'], (int) $row['config_version']);
        $max = (new \DateTimeImmutable($row['started_at'], new \DateTimeZone('UTC')))->modify('+' . ($def['budget']['max_runtime_seconds'] ?? 900) . ' seconds');
        if (($this->now)() > $max) {
            $this->finish($jobId, $fence, 'failed', 'budget_exceeded');
            return 'budget';
        }
        $up = $this->pdo->prepare("UPDATE agent_jobs SET state = 'running', lease_until = ? WHERE id = ? AND fence = ? AND state IN ('leased','running')");
        $up->execute([$this->plus((int) ($def['lease_seconds'] ?? 120)), $jobId, $fence]);
        return $up->rowCount() === 1 ? 'ok' : 'stale';
    }

    /**
     * Speichert das verschlüsselte Ergebnis idempotent. Veraltete Worker (falscher Fence) überschreiben nichts.
     * @return 'ok'|'duplicate'|'stale'|'conflict'|'invalid'
     */
    public function complete(int $jobId, int $fence, string $ciphertext, ?string $providerRunId, ?int $costCents): string
    {
        if (strlen($ciphertext) > self::MAX_RESULT_BYTES || !\BlogSite\Editorial\DraftRepository::isAge($ciphertext)) {
            return 'invalid'; // nie Klartext ablegen
        }
        $hash = hash('sha256', $ciphertext);
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM agent_jobs WHERE id = ? FOR UPDATE');
            $st->execute([$jobId]);
            $row = $st->fetch();
            if (!$row || (int) $row['fence'] !== $fence) {
                $this->pdo->rollBack();
                return 'stale';
            }
            if ($row['state'] === 'succeeded') {
                $r = $this->pdo->prepare('SELECT cipher_sha256 FROM agent_results WHERE job_id = ?');
                $r->execute([$jobId]);
                $this->pdo->rollBack();
                return hash_equals((string) $r->fetchColumn(), $hash) ? 'duplicate' : 'conflict';
            }
            if (!in_array($row['state'], ['leased', 'running'], true)) {
                $this->pdo->rollBack();
                return 'stale';
            }
            $this->pdo->prepare('INSERT INTO agent_results (job_id, agent_id, ciphertext, cipher_sha256, created_at) VALUES (?,?,?,?,?)')->execute([$jobId, $row['agent_id'], $ciphertext, $hash, $this->ts()]);
            $this->pdo->prepare('INSERT INTO review_tasks (result_id, agent_id, created_at) VALUES (?,?,?)')->execute([(int) $this->pdo->lastInsertId(), $row['agent_id'], $this->ts()]); // Prüfaufgabe atomar mit dem Ergebnis
            $this->pdo->prepare("UPDATE agent_jobs SET state = 'succeeded', finished_at = ?, lease_until = NULL, provider_run_id = ?, cost_cents = ?, error_code = NULL WHERE id = ?")
                ->execute([$this->ts(), $providerRunId !== null ? substr($providerRunId, 0, 80) : null, $costCents, $jobId]);
            $this->pdo->commit();
            return 'ok';
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Meldet einen Fehler. Vorübergehend und Versuche übrig → retry_wait mit exponentiellem Backoff + Jitter (Retry-After wird beachtet). @return 'retry'|'failed'|'stale' */
    public function fail(int $jobId, int $fence, string $code, bool $retryable, ?int $retryAfter = null): string
    {
        $code = in_array($code, self::ERROR_CODES, true) ? $code : 'runner_error';
        $row = $this->row($jobId);
        if (!$row || (int) $row['fence'] !== $fence || !in_array($row['state'], ['leased', 'running'], true)) {
            return 'stale';
        }
        if ($retryable && (int) $row['attempts'] < (int) $row['max_attempts'] && $code !== 'budget_exceeded') {
            $delay = max(self::backoff((int) $row['attempts'], $this->rand), min(max((int) $retryAfter, 0), 3600));
            $up = $this->pdo->prepare("UPDATE agent_jobs SET state = 'retry_wait', available_at = ?, lease_until = NULL, error_code = ? WHERE id = ? AND fence = ? AND state IN ('leased','running')");
            $up->execute([$this->plus($delay), $code, $jobId, $fence]);
            return $up->rowCount() === 1 ? 'retry' : 'stale';
        }
        return $this->finish($jobId, $fence, 'failed', $code) ? 'failed' : 'stale';
    }

    /** 30 s · 2^(n-1), höchstens 1 h, ±20 % Jitter. */
    public static function backoff(int $attempt, ?\Closure $rand = null): int
    {
        $base = min(3600, 30 * (2 ** max(0, $attempt - 1)));
        $j = $rand ? $rand() : mt_rand(0, 1000) / 1000;       // 0..1
        return (int) round($base * (0.8 + 0.4 * $j));
    }

    /** Abgelaufene Leases: Worker-Absturz. Erneut einreihen oder (Versuche erschöpft) als failed markieren. @return int Anzahl */
    public function reap(): int
    {
        $st = $this->pdo->prepare("SELECT id, fence, attempts, max_attempts FROM agent_jobs WHERE state IN ('leased','running') AND lease_until < ?");
        $st->execute([$this->ts()]);
        $n = 0;
        foreach ($st->fetchAll() as $r) {
            if ((int) $r['attempts'] >= (int) $r['max_attempts']) {
                $n += (int) $this->finish((int) $r['id'], (int) $r['fence'], 'failed', 'runner_error');
            } else {
                $up = $this->pdo->prepare("UPDATE agent_jobs SET state = 'retry_wait', available_at = ?, lease_until = NULL, error_code = 'runner_error' WHERE id = ? AND fence = ? AND state IN ('leased','running')");
                $up->execute([$this->plus(self::backoff((int) $r['attempts'], $this->rand)), $r['id'], $r['fence']]);
                $n += $up->rowCount();
            }
        }
        return $n;
    }

    public function cancel(int $jobId): bool
    {
        $up = $this->pdo->prepare("UPDATE agent_jobs SET state = 'cancelled', finished_at = ?, lease_until = NULL, error_code = 'cancelled', fence = fence + 1 WHERE id = ? AND state IN ('queued','leased','running','retry_wait')");
        $up->execute([$this->ts(), $jobId]);
        return $up->rowCount() === 1; // fence+1: ein noch laufender Worker kann nichts mehr schreiben
    }

    private function finish(int $jobId, int $fence, string $state, string $code): bool
    {
        $up = $this->pdo->prepare("UPDATE agent_jobs SET state = ?, finished_at = ?, lease_until = NULL, error_code = ? WHERE id = ? AND fence = ? AND state IN ('leased','running')");
        $up->execute([$state, $this->ts(), $code, $jobId, $fence]);
        return $up->rowCount() === 1;
    }

    /** @return array<string,mixed>|null */
    public function row(int $jobId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM agent_jobs WHERE id = ?');
        $st->execute([$jobId]);
        return $st->fetch() ?: null;
    }
}
