<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use BlogSite\Auth\Authorization;
use BlogSite\Auth\Identity;

/**
 * Freigabeprozess nach ADR-IAM-006 und SEC-09:
 * DRAFT → IN_REVIEW → APPROVED → PUBLISHED → ARCHIVED.
 * Vier-Augen-Prinzip, Bindung der Freigabe an den Inhalts-Hash, Agenten können nie freigeben oder veröffentlichen.
 */
final class Workflow
{
    /** Ein-Personen-Ausnahme muss ausdrücklich genehmigt und aktiviert werden (SEC-09). */
    public function __construct(private readonly bool $singlePersonException = false)
    {
    }

    /** Ist das Vier-Augen-Prinzip ausgeschaltet (Ein-Personen-Freigabe, SEC-09)? */
    public function singlePerson(): bool
    {
        return $this->singlePersonException;
    }

    public function edit(Version $v, Identity $actor, string $newHash): Version
    {
        $this->require($actor, 'content.edit');
        if ($v->status === Status::Published || $v->status === Status::Archived) {
            throw new WorkflowDenied('Veröffentlichte Fassungen werden nicht verändert; neue Fassung anlegen.');
        }
        $contributors = array_values(array_unique([...$v->contributors, $actor->oid]));
        // Jede Änderung macht eine bestehende Freigabe ungültig.
        return $v->with(Status::Draft, $newHash, $contributors);
    }

    public function submitForReview(Version $v, Identity $actor): Version
    {
        $this->require($actor, 'content.edit');
        $this->expect($v, Status::Draft);
        return $v->with(Status::InReview);
    }

    /** @param bool $assigned dem Entwurf ausdrücklich als Prüfer zugewiesen (ersetzt das globale Prüfrecht, nie die übrigen Regeln) */
    public function approve(Version $v, Identity $actor, bool $assigned = false): Version
    {
        $assigned ? $this->requireHuman($actor) : $this->require($actor, 'review.perform');
        $this->expect($v, Status::InReview);
        if (!$this->singlePersonException && in_array($actor->oid, $v->contributors, true)) {
            throw new WorkflowDenied('Eigene Änderungen dürfen nicht selbst geprüft werden (Vier-Augen-Prinzip).');
        }
        return $v->with(Status::Approved, null, null, $v->contentHash, $actor->oid);
    }

    public function reject(Version $v, Identity $actor, bool $assigned = false): Version
    {
        $assigned ? $this->requireHuman($actor) : $this->require($actor, 'review.perform');
        $this->expect($v, Status::InReview);
        return $v->with(Status::Draft);
    }

    public function publish(Version $v, Identity $actor): Version
    {
        $this->require($actor, 'publish');
        $this->expect($v, Status::Approved);
        if ($v->approvedHash === null || !hash_equals($v->approvedHash, $v->contentHash)) {
            throw new WorkflowDenied('Die Freigabe gilt nicht für die aktuelle Fassung.');
        }
        return $v->with(Status::Published, null, null, $v->approvedHash, $v->approvedBy);
    }

    public function archive(Version $v, Identity $actor): Version
    {
        $this->require($actor, 'publish');
        $this->expect($v, Status::Published);
        return $v->with(Status::Archived, null, null, $v->approvedHash, $v->approvedBy);
    }

    private function requireHuman(Identity $actor): void
    {
        if (in_array(Authorization::AGENT, $actor->roles, true)) {
            throw new WorkflowDenied('KI-Agenten dürfen nicht prüfen oder veröffentlichen.');
        }
    }

    private function require(Identity $actor, string $permission): void
    {
        // Agenten besitzen weder Prüf- noch Publikationsrechte, unabhängig von weiteren Rollen.
        if (in_array(Authorization::AGENT, $actor->roles, true) && in_array($permission, ['review.perform', 'publish'], true)) {
            throw new WorkflowDenied('KI-Agenten dürfen nicht prüfen oder veröffentlichen.');
        }
        if (!$actor->can($permission)) {
            throw new WorkflowDenied('Berechtigung fehlt.');
        }
    }

    private function expect(Version $v, Status $expected): void
    {
        if ($v->status !== $expected) {
            throw new WorkflowDenied("Ungültiger Zustand: {$v->status->value}, erwartet {$expected->value}.");
        }
    }
}
