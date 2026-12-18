<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use BlogSite\Auth\{Authorization, Identity};
use BlogSite\Editorial\{DraftRejected, DraftRepository, WorkflowDenied};
use PDO;

/**
 * Prüfaufgaben zu Agenten-Ergebnissen. Eine Aufgabe entsteht atomar mit dem Ergebnis (JobQueue::complete). Ein Redakteur übernimmt das Chiffrat
 * als eigenen Entwurf (Status DRAFT, er ist dann Autor – Vier-Augen-Prinzip bleibt) oder verwirft es mit festem Code. Der Server liest nie Klartext;
 * Veröffentlichung geht nur über den normalen Ablauf Review → Freigabe → Publisher.
 */
final class ReviewTasks
{
    public const DISMISS_CODES = ['unbrauchbar', 'duplikat', 'ungenau', 'sonstiges'];

    public function __construct(private readonly PDO $pdo, private readonly DraftRepository $drafts, private readonly \Closure $now)
    {
    }

    private function ts(): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function guard(Identity $a): void
    {
        if (!$a->can('agent.results.read') || !$a->can('draft.create') || in_array(Authorization::AGENT, $a->roles, true)) {
            throw new WorkflowDenied('Berechtigung fehlt.');
        }
    }

    /** @return list<array<string,mixed>> */
    public function list(Identity $actor, int $limit = 50): array
    {
        $this->guard($actor);
        return $this->pdo->query('SELECT t.id, t.result_id, t.state, t.draft_id, t.dismiss_code, t.created_at, t.resolved_at, a.agent_key, LENGTH(r.ciphertext) AS bytes, r.cipher_sha256
            FROM review_tasks t JOIN agent_results r ON r.id = t.result_id JOIN agents a ON a.id = t.agent_id ORDER BY t.state = \'open\' DESC, t.id DESC LIMIT ' . (int) $limit)->fetchAll();
    }

    /** Übernimmt das Chiffrat als Entwurf des Redakteurs. @return string Entwurfs-ID @throws WorkflowDenied|DraftRejected */
    public function adopt(Identity $actor, int $taskId): string
    {
        $this->guard($actor);
        $claim = $this->pdo->prepare("UPDATE review_tasks SET state = 'adopted', resolved_by = ?, resolved_at = ? WHERE id = ? AND state = 'open'");
        $claim->execute([$actor->oid, $this->ts(), $taskId]);
        if ($claim->rowCount() !== 1) { // unbekannt oder bereits bearbeitet (auch bei gleichzeitigem Zugriff nur ein Gewinner)
            throw new DraftRejected('Diese Aufgabe ist nicht (mehr) offen.');
        }
        try {
            $c = $this->pdo->prepare('SELECT r.ciphertext FROM review_tasks t JOIN agent_results r ON r.id = t.result_id WHERE t.id = ?');
            $c->execute([$taskId]);
            $saved = $this->drafts->save($actor->oid, null, (string) $c->fetchColumn());
        } catch (\Throwable $e) {
            $this->pdo->prepare("UPDATE review_tasks SET state = 'open', resolved_by = NULL, resolved_at = NULL WHERE id = ? AND state = 'adopted' AND draft_id IS NULL")->execute([$taskId]);
            throw $e;
        }
        $this->pdo->prepare('UPDATE review_tasks SET draft_id = ? WHERE id = ?')->execute([$saved['id'], $taskId]);
        return $saved['id'];
    }

    /** @throws WorkflowDenied|DraftRejected */
    public function dismiss(Identity $actor, int $taskId, string $code): void
    {
        $this->guard($actor);
        if (!in_array($code, self::DISMISS_CODES, true)) {
            throw new DraftRejected('Ungültiger Grund.');
        }
        $u = $this->pdo->prepare("UPDATE review_tasks SET state = 'dismissed', resolved_by = ?, resolved_at = ?, dismiss_code = ? WHERE id = ? AND state = 'open'");
        $u->execute([$actor->oid, $this->ts(), $code, $taskId]);
        if ($u->rowCount() !== 1) {
            throw new DraftRejected('Diese Aufgabe ist nicht (mehr) offen.');
        }
    }

    public function openCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM review_tasks WHERE state = 'open'")->fetchColumn();
    }
}
