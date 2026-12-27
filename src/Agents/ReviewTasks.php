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
    /** Eine Zuweisung gilt so lange exklusiv; danach darf jeder Redakteur die Aufgabe übernehmen (verhindert liegengebliebene Aufgaben). */
    public const ASSIGNMENT_HOURS = 48;
    public const DISMISS_CODES = ['unbrauchbar', 'duplikat', 'ungenau', 'sonstiges', 'geprueft', 'archiviert'];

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

    /** Sicht und Entscheidung im Freigabe-Modul (ADR-CONNECT-014): Redakteure, Reviewer und Publisher; nie Agenten. */
    private function guardFreigabe(Identity $a): void
    {
        if (!$a->can('freigabe.view') || in_array(Authorization::AGENT, $a->roles, true)) {
            throw new WorkflowDenied('Berechtigung fehlt.');
        }
    }

    /** SQL-Bedingung: Aufgabe ist frei oder dem Akteur zugewiesen oder die fremde Zuweisung ist abgelaufen. @return array{0:string,1:list<string>} */
    private function free(Identity $a): array
    {
        $limit = ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->modify('-' . self::ASSIGNMENT_HOURS . ' hours')->format('Y-m-d H:i:s');
        return ['(assigned_to IS NULL OR assigned_to = ? OR assigned_at < ?)', [$a->oid, $limit]];
    }

    /** Weist die Aufgabe dem Akteur zu (atomar; nur eine Person gewinnt). @throws WorkflowDenied|DraftRejected */
    public function assign(Identity $actor, int $taskId): void
    {
        $this->guard($actor);
        [$cond, $args] = $this->free($actor);
        $u = $this->pdo->prepare("UPDATE review_tasks SET assigned_to = ?, assigned_at = ? WHERE id = ? AND state = 'open' AND {$cond}");
        $u->execute([$actor->oid, $this->ts(), $taskId, ...$args]);
        if ($u->rowCount() !== 1) {
            $own = $this->pdo->prepare("SELECT COUNT(*) FROM review_tasks WHERE id = ? AND state = 'open' AND assigned_to = ?"); // unverändert (gleiche Sekunde) zählt nicht als Änderung
            $own->execute([$taskId, $actor->oid]);
            if ((int) $own->fetchColumn() === 1) {
                return;
            }
            throw new DraftRejected('Die Aufgabe ist nicht offen oder bereits jemand anderem zugewiesen.');
        }
    }

    /** Gibt die eigene Zuweisung zurück. @throws WorkflowDenied|DraftRejected */
    public function release(Identity $actor, int $taskId): void
    {
        $this->guard($actor);
        $u = $this->pdo->prepare("UPDATE review_tasks SET assigned_to = NULL, assigned_at = NULL WHERE id = ? AND state = 'open' AND assigned_to = ?");
        $u->execute([$taskId, $actor->oid]);
        if ($u->rowCount() !== 1) {
            throw new DraftRejected('Die Aufgabe ist dir nicht zugewiesen.');
        }
    }

    /** @return list<array<string,mixed>> */
    public function list(Identity $actor, int $limit = 50): array
    {
        $this->guardFreigabe($actor);
        return $this->pdo->query('SELECT t.id, t.result_id, t.state, t.assigned_to, t.assigned_at, t.draft_id, t.dismiss_code, t.created_at, t.resolved_at, t.mcp_job_id, a.agent_key, LENGTH(r.ciphertext) AS bytes, IF(r.is_plain = 1, SUBSTRING(r.ciphertext, 1, 400), NULL) AS head, r.cipher_sha256, r.is_plain,
            j.operation AS job_op, j.payload AS job_payload
            FROM review_tasks t JOIN agent_results r ON r.id = t.result_id JOIN agents a ON a.id = t.agent_id LEFT JOIN mcp_jobs j ON j.id = t.mcp_job_id ORDER BY t.state = \'open\' DESC, t.id DESC LIMIT ' . (int) $limit)->fetchAll();
    }

    /** Eine Aufgabe mit Auftragskontext (nur Metadaten; das Ergebnis selbst bleibt verschlüsselt). @return array<string,mixed>|null */
    public function find(Identity $actor, int $taskId): ?array
    {
        $this->guardFreigabe($actor);
        $st = $this->pdo->prepare('SELECT t.id, t.result_id, t.state, t.assigned_to, t.assigned_at, t.draft_id, t.dismiss_code, t.created_at, t.resolved_at, t.mcp_job_id, a.agent_key, LENGTH(r.ciphertext) AS bytes, r.cipher_sha256, r.is_plain, CASE WHEN r.is_plain = 1 THEN r.ciphertext END AS plain_text,
            j.operation AS job_op, j.payload AS job_payload
            FROM review_tasks t JOIN agent_results r ON r.id = t.result_id JOIN agents a ON a.id = t.agent_id LEFT JOIN mcp_jobs j ON j.id = t.mcp_job_id WHERE t.id = ?');
        $st->execute([$taskId]);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    /** Übernimmt das Chiffrat als Entwurf des Redakteurs. @return string Entwurfs-ID @throws WorkflowDenied|DraftRejected */
    public function adopt(Identity $actor, int $taskId, ?string $markdown = null): string
    {
        $this->guard($actor);
        $pl = $this->pdo->prepare('SELECT r.is_plain FROM review_tasks t JOIN agent_results r ON r.id = t.result_id WHERE t.id = ?');
        $pl->execute([$taskId]);
        $plainResult = (int) $pl->fetchColumn() === 1;
        $policy = new \BlogSite\Editorial\EncryptionPolicy($this->pdo);
        if ($policy->isOff('result_import')) {
            throw new DraftRejected('Die Übernahme von Agent-Ergebnissen ist in den Verschlüsselungs-Einstellungen gesperrt.');
        }
        if ($plainResult && !$policy->isPlain('result_import')) {
            throw new DraftRejected('Unverschlüsseltes Ergebnis: Text kopieren oder als .md laden und in der Autoren-App einfügen (Entwürfe sind verschlüsselt). Administratoren können die Übernahme als Klartext-Entwurf in den Verschlüsselungs-Einstellungen erlauben.');
        }
        [$cond, $args] = $this->free($actor);
        $claim = $this->pdo->prepare("UPDATE review_tasks SET state = 'adopted', resolved_by = ?, resolved_at = ? WHERE id = ? AND state = 'open' AND {$cond}");
        $claim->execute([$actor->oid, $this->ts(), $taskId, ...$args]);
        if ($claim->rowCount() !== 1) { // unbekannt oder bereits bearbeitet (auch bei gleichzeitigem Zugriff nur ein Gewinner)
            throw new DraftRejected('Diese Aufgabe ist nicht (mehr) offen oder jemand anderem zugewiesen.');
        }
        try {
            $c = $this->pdo->prepare('SELECT r.ciphertext FROM review_tasks t JOIN agent_results r ON r.id = t.result_id WHERE t.id = ?');
            $c->execute([$taskId]);
            $blob = (string) $c->fetchColumn();
            $saved = $plainResult ? $this->drafts->savePlain($actor->oid, null, $markdown ?? $blob) : $this->drafts->save($actor->oid, null, $blob);
        } catch (\Throwable $e) {
            $this->pdo->prepare("UPDATE review_tasks SET state = 'open', resolved_by = NULL, resolved_at = NULL WHERE id = ? AND state = 'adopted' AND draft_id IS NULL")->execute([$taskId]);
            throw $e;
        }
        $this->pdo->prepare('UPDATE review_tasks SET draft_id = ? WHERE id = ?')->execute([$saved['id'], $taskId]);
        return $saved['id'];
    }

    /** Reserviert die Aufgabe für die Veröffentlichung (atomar); bei einem Fehler wieder öffnen mit reopen(). @throws WorkflowDenied|DraftRejected */
    public function claimForPublishing(Identity $actor, int $taskId): void
    {
        $this->guardFreigabe($actor);
        [$cond, $args] = $this->free($actor);
        $u = $this->pdo->prepare("UPDATE review_tasks SET state = 'dismissed', resolved_by = ?, resolved_at = ?, dismiss_code = 'veroeffentlicht' WHERE id = ? AND state = 'open' AND {$cond}");
        $u->execute([$actor->oid, $this->ts(), $taskId, ...$args]);
        if ($u->rowCount() !== 1) {
            throw new DraftRejected('Diese Aufgabe ist nicht (mehr) offen oder jemand anderem zugewiesen.');
        }
    }

    public function reopen(int $taskId): void
    {
        $this->pdo->prepare("UPDATE review_tasks SET state = 'open', resolved_by = NULL, resolved_at = NULL, dismiss_code = NULL WHERE id = ? AND state = 'dismissed' AND dismiss_code = 'veroeffentlicht'")->execute([$taskId]);
    }

    /** @throws WorkflowDenied|DraftRejected */
    public function dismiss(Identity $actor, int $taskId, string $code): void
    {
        $this->guardFreigabe($actor);
        if (!in_array($code, self::DISMISS_CODES, true)) {
            throw new DraftRejected('Ungültiger Grund.');
        }
        [$cond, $args] = $this->free($actor);
        $u = $this->pdo->prepare("UPDATE review_tasks SET state = 'dismissed', resolved_by = ?, resolved_at = ?, dismiss_code = ? WHERE id = ? AND state = 'open' AND {$cond}");
        $u->execute([$actor->oid, $this->ts(), $code, $taskId, ...$args]);
        if ($u->rowCount() !== 1) {
            throw new DraftRejected('Diese Aufgabe ist nicht (mehr) offen oder jemand anderem zugewiesen.');
        }
    }

    public function openCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM review_tasks WHERE state = 'open'")->fetchColumn();
    }
}
