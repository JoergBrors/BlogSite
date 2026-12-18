<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/** Rollen- und Berechtigungsmatrix nach ADR-IAM-002/003. Deny by Default; Rollen sind additiv. */
final class Authorization
{
    public const USER = 'BlogSite.User';
    public const AUTHOR = 'BlogSite.Author';
    public const EDITOR = 'BlogSite.Editor';
    public const REVIEWER = 'BlogSite.Reviewer';
    public const PUBLISHER = 'BlogSite.Publisher';
    public const ADMIN = 'BlogSite.Admin';
    public const AUDITOR = 'BlogSite.Auditor';
    public const AGENT = 'BlogSite.Agent';

    public const ROLES = [self::USER, self::AUTHOR, self::EDITOR, self::REVIEWER, self::PUBLISHER, self::ADMIN, self::AUDITOR, self::AGENT];

    private const HUMAN = [self::USER, self::AUTHOR, self::EDITOR, self::REVIEWER, self::PUBLISHER, self::ADMIN, self::AUDITOR];

    /** Admin erhält bewusst keine redaktionellen Rechte (ADR-IAM-003). */
    private const MATRIX = [
        'personal.area' => self::HUMAN,
        'draft.create' => [self::AUTHOR, self::EDITOR],
        'content.edit' => [self::AUTHOR, self::EDITOR],
        'review.perform' => [self::REVIEWER],
        'publish' => [self::PUBLISHER],
        'admin' => [self::ADMIN],
        'audit.read' => [self::AUDITOR],
        'agent.submit' => [self::AGENT],
        // Getrennte Berechtigungen für Maschinen (ADR-INFRA-005): Scheduler-Tick, Job-Claim, Ergebnis-Upload. Keine Publikation.
        'agent.tick' => [self::AGENT],
        'agent.claim' => [self::AGENT],
        'agent.result' => [self::AGENT],
        'agent.pool' => [self::AGENT], // Pool-Konfiguration abholen und Schlüsselaustausch (nur eigene Identität)
        'agent.results.read' => [self::EDITOR],
        'agent.manage' => [self::ADMIN],
    ];

    /** @param list<mixed> $claim @return list<string> nur bekannte App Roles */
    public static function filterRoles(array $claim): array
    {
        return array_values(array_unique(array_filter($claim, static fn($r) => is_string($r) && in_array($r, self::ROLES, true))));
    }

    /** @param list<string> $roles */
    public static function can(array $roles, string $permission): bool
    {
        $allowed = self::MATRIX[$permission] ?? [];
        return (bool) array_intersect($roles, $allowed);
    }
}
