<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use DateTimeZone;
use PDO;

/** Daten für das Admin-Dashboard: letzte/nächste Ausführung, Zustände, Warnungen. Enthält keine Inhalte, nur neutrale Betriebsdaten. */
final class Monitor
{
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now, private readonly DateTimeZone $tz)
    {
    }

    /**
     * Offene Prüfaufgaben (nur Zahlen und Alter, keine Inhalte). Warnung, wenn die älteste Aufgabe länger als $warnDays Tage offen ist.
     * @return array{open:int, oldest:?string, overdue:bool}
     */
    public function reviewSummary(int $warnDays = 3): array
    {
        $row = $this->pdo->query("SELECT COUNT(*) AS n, MIN(created_at) AS oldest FROM review_tasks WHERE state = 'open'")->fetch();
        $oldest = $row['oldest'] ?: null;
        $overdue = $oldest !== null && $oldest < $this->ts(($this->now)()->modify("-{$warnDays} days"));
        return ['open' => (int) $row['n'], 'oldest' => $oldest, 'overdue' => $overdue];
    }

    /** @return list<array<string,mixed>> */
    public function recentJobs(int $limit = 25): array
    {
        return $this->pdo->query('SELECT j.id, a.agent_key, a.local_key, j.state, j.trigger_kind, j.attempts, j.max_attempts, j.available_at, j.started_at, j.finished_at, j.error_code, j.cost_cents, j.provider_run_id FROM agent_jobs j JOIN agents a ON a.id = j.agent_id ORDER BY j.id DESC LIMIT ' . (int) $limit)->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function results(int $limit = 50): array
    {
        return $this->pdo->query('SELECT r.id, a.agent_key, r.created_at, LENGTH(r.ciphertext) AS bytes, r.cipher_sha256 FROM agent_results r JOIN agents a ON a.id = r.agent_id ORDER BY r.id DESC LIMIT ' . (int) $limit)->fetchAll();
    }

    public function resultIsPlain(int $id): bool
    {
        $st = $this->pdo->prepare('SELECT is_plain FROM agent_results WHERE id = ?');
        $st->execute([$id]);
        return (int) $st->fetchColumn() === 1;
    }

    public function resultCiphertext(int $id): ?string
    {
        $st = $this->pdo->prepare('SELECT ciphertext FROM agent_results WHERE id = ?');
        $st->execute([$id]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    private function ts(\DateTimeImmutable $t): string
    {
        return $t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
