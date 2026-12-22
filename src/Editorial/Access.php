<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use BlogSite\Auth\Authorization as A;
use BlogSite\Auth\Identity;
use PDO;

/**
 * Redaktionelle Zugriffsregeln (ADR-IAM-015): Administrator und Reviewer (Recht 'editorial.all') sehen und bearbeiten alles.
 * Alle anderen nur Eigenes und Zugewiesenes; der Besitzer (oder editorial.all) vergibt „Bearbeiten“ und „Prüfen“ je Entwurf bzw. Artikel.
 */
final class Access
{
    /** Rollen, die einem Entwurf/Artikel zugewiesen werden dürfen. */
    public const ASSIGNABLE = ['edit' => [A::AUTHOR, A::EDITOR, A::REVIEWER, A::ADMIN], 'review' => [A::EDITOR, A::REVIEWER, A::PUBLISHER, A::ADMIN]];
    public const ROLE_LABEL = ['edit' => 'Bearbeiten', 'review' => 'Prüfen'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function global(Identity $a): bool
    {
        return $a->can('editorial.all') && !in_array(A::AGENT, $a->roles, true);
    }

    public function assigned(string $kind, string $ref, string $oid, string $role): bool
    {
        $s = $this->pdo->prepare('SELECT 1 FROM editorial_assignments WHERE kind = ? AND ref = ? AND user_oid = ? AND role = ?');
        $s->execute([$kind, $ref, $oid, $role]);
        return $s->fetchColumn() !== false;
    }

    /** @param array<string,mixed> $draft Zeile mit id, author_oid */
    public function canEditDraft(Identity $a, array $draft): bool
    {
        if (in_array(A::AGENT, $a->roles, true) || !$a->can('content.edit')) {
            return false;
        }
        return hash_equals((string) $draft['author_oid'], $a->oid) || self::global($a) || $this->assigned('draft', (string) $draft['id'], $a->oid, 'edit');
    }

    /** Prüfen darf, wer die Rolle global hat oder dem Entwurf als Prüfer zugewiesen ist (die Fachregeln des Workflows gelten zusätzlich). */
    public function canReviewDraft(Identity $a, string $draftId): bool
    {
        if (in_array(A::AGENT, $a->roles, true)) {
            return false;
        }
        return $a->can('review.perform') || $this->assigned('draft', $draftId, $a->oid, 'review');
    }

    public function canEditArticle(Identity $a, int $articleId): bool
    {
        if (in_array(A::AGENT, $a->roles, true) || !$a->can('content.edit')) {
            return false;
        }
        if (self::global($a)) {
            return true;
        }
        $s = $this->pdo->prepare('SELECT owner_oid FROM articles WHERE id = ?');
        $s->execute([$articleId]);
        $owner = $s->fetchColumn();
        return ($owner !== false && $owner !== null && hash_equals((string) $owner, $a->oid)) || $this->assigned('article', (string) $articleId, $a->oid, 'edit');
    }

    /** Besitzer oder editorial.all verwalten die Zuweisungen. @return ?string Besitzer-OID (null = unbekannt) */
    public function owner(string $kind, string $ref): ?string
    {
        $s = $kind === 'draft' ? $this->pdo->prepare('SELECT author_oid FROM drafts WHERE id = ?') : $this->pdo->prepare('SELECT owner_oid FROM articles WHERE id = ?');
        $s->execute([$ref]);
        $o = $s->fetchColumn();
        return $o === false || $o === null ? null : (string) $o;
    }

    public function exists(string $kind, string $ref): bool
    {
        $s = $kind === 'draft' ? $this->pdo->prepare('SELECT 1 FROM drafts WHERE id = ?') : $this->pdo->prepare("SELECT 1 FROM articles WHERE id = ? AND status = 'published'");
        $s->execute([$ref]);
        return $s->fetchColumn() !== false;
    }

    public function canManage(Identity $a, string $kind, string $ref): bool
    {
        if (in_array(A::AGENT, $a->roles, true) || !$this->exists($kind, $ref)) {
            return false;
        }
        $owner = $this->owner($kind, $ref);
        return self::global($a) || ($owner !== null && hash_equals($owner, $a->oid));
    }

    /** @return list<array{user_oid:string,role:string,roles:string}> */
    public function list(string $kind, string $ref): array
    {
        $s = $this->pdo->prepare('SELECT user_oid, role FROM editorial_assignments WHERE kind = ? AND ref = ? ORDER BY role, created_at');
        $s->execute([$kind, $ref]);
        $k = $this->pdo->prepare('SELECT roles FROM known_users WHERE oid = ?'); // getrennt abgefragt: known_users hat eine andere Sortierung (Collation) als die neueren Tabellen
        $out = [];
        foreach ($s->fetchAll() as $r) {
            $k->execute([$r['user_oid']]);
            $out[] = ['user_oid' => (string) $r['user_oid'], 'role' => (string) $r['role'], 'roles' => (string) ($k->fetchColumn() ?: '')];
        }
        return $out;
    }

    /** Bekannte Benutzer, die für die Rolle in Frage kommen (Entra-Rolle bei der letzten Anmeldung). @return list<array{oid:string,roles:string}> */
    public function candidates(string $role): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT oid, roles FROM known_users ORDER BY last_login DESC LIMIT 300')->fetchAll() as $u) {
            if (array_intersect(self::ASSIGNABLE[$role] ?? [], array_filter(explode(',', (string) $u['roles'])))) {
                $out[] = ['oid' => (string) $u['oid'], 'roles' => (string) $u['roles']];
            }
        }
        return $out;
    }

    /** @throws DraftRejected @throws WorkflowDenied */
    public function assign(Identity $actor, string $kind, string $ref, string $userOid, string $role): void
    {
        if (!isset(self::ASSIGNABLE[$role]) || !in_array($kind, ['draft', 'article'], true)) {
            throw new DraftRejected('Ungültige Zuweisung.');
        }
        if (!$this->canManage($actor, $kind, $ref)) {
            throw new WorkflowDenied('Nur der Besitzer oder Administratoren und Reviewer verwalten die Zuweisung.');
        }
        if ($owner = $this->owner($kind, $ref)) {
            if (hash_equals($owner, $userOid)) {
                throw new DraftRejected('Der Besitzer hat die Rechte bereits.');
            }
        }
        $ok = false;
        foreach ($this->candidates($role) as $c) {
            $ok = $ok || hash_equals($c['oid'], $userOid);
        }
        if (!$ok) {
            throw new DraftRejected('Dieser Benutzer ist unbekannt oder hat keine passende Rolle (' . implode(', ', array_map(static fn($r) => str_replace('BlogSite.', '', $r), self::ASSIGNABLE[$role])) . ').');
        }
        $this->pdo->prepare('INSERT IGNORE INTO editorial_assignments (kind, ref, user_oid, role, granted_by) VALUES (?,?,?,?,?)')->execute([$kind, $ref, $userOid, $role, $actor->oid]);
    }

    public function unassign(Identity $actor, string $kind, string $ref, string $userOid, string $role): void
    {
        if (!$this->canManage($actor, $kind, $ref)) {
            throw new WorkflowDenied('Nur der Besitzer oder Administratoren und Reviewer verwalten die Zuweisung.');
        }
        $this->pdo->prepare('DELETE FROM editorial_assignments WHERE kind = ? AND ref = ? AND user_oid = ? AND role = ?')->execute([$kind, $ref, $userOid, $role]);
    }

    /** Zugewiesene Entwürfe anderer (für „Mir zugewiesen“). @return list<array<string,mixed>> */
    public function assignedDrafts(string $oid): array
    {
        $s = $this->pdo->prepare("SELECT d.id, d.author_oid, d.status, d.version_no, d.is_plain, LENGTH(COALESCE(d.body_plain, d.ciphertext)) AS size, d.updated_at, GROUP_CONCAT(x.role) AS roles
            FROM editorial_assignments x JOIN drafts d ON d.id = x.ref WHERE x.kind = 'draft' AND x.user_oid = ? AND d.author_oid <> ? GROUP BY d.id ORDER BY d.updated_at DESC");
        $s->execute([$oid, $oid]);
        return $s->fetchAll();
    }

    /** Alle Entwürfe anderer (nur editorial.all). @return list<array<string,mixed>> */
    public function allOthersDrafts(string $oid): array
    {
        $s = $this->pdo->prepare('SELECT id, author_oid, status, version_no, is_plain, LENGTH(COALESCE(body_plain, ciphertext)) AS size, updated_at FROM drafts WHERE author_oid <> ? ORDER BY updated_at DESC LIMIT 200');
        $s->execute([$oid]);
        return $s->fetchAll();
    }
}
