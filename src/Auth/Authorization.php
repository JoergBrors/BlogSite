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
    // Control Plane (ADR-PLATFORM-007). „Platform Administrator“ ist die bestehende Rolle ADMIN (Alias, kein zweites Rollensystem).
    public const RUNTIME_ADMIN = 'BlogSite.RuntimeAdmin';
    public const WORKLOAD_ADMIN = 'BlogSite.WorkloadAdmin';
    public const WORKLOAD_OPERATOR = 'BlogSite.WorkloadOperator';
    public const MCP_ADMIN = 'BlogSite.McpAdmin';
    public const SECURITY_ADMIN = 'BlogSite.SecurityAdmin';
    public const VIEWER = 'BlogSite.Viewer';

    public const ROLES = [self::USER, self::AUTHOR, self::EDITOR, self::REVIEWER, self::PUBLISHER, self::ADMIN, self::AUDITOR, self::AGENT,
        self::RUNTIME_ADMIN, self::WORKLOAD_ADMIN, self::WORKLOAD_OPERATOR, self::MCP_ADMIN, self::SECURITY_ADMIN, self::VIEWER];

    /** Rollen der Control Plane; keine hat redaktionelle Rechte. */
    public const CONTROL = [self::ADMIN, self::RUNTIME_ADMIN, self::WORKLOAD_ADMIN, self::WORKLOAD_OPERATOR, self::MCP_ADMIN, self::SECURITY_ADMIN, self::AUDITOR, self::VIEWER];

    private const HUMAN = [self::USER, self::AUTHOR, self::EDITOR, self::REVIEWER, self::PUBLISHER, self::ADMIN, self::AUDITOR,
        self::RUNTIME_ADMIN, self::WORKLOAD_ADMIN, self::WORKLOAD_OPERATOR, self::MCP_ADMIN, self::SECURITY_ADMIN, self::VIEWER];

    /** Redaktionelle Aufsicht (ADR-IAM-015, ersetzt für Admin die Trennung aus ADR-IAM-003): Administrator und Reviewer dürfen alles redaktionell bearbeiten und prüfen; Veröffentlichen bleibt dem Publisher vorbehalten. */
    private const MATRIX = [
        'personal.area' => self::HUMAN,
        'draft.create' => [self::AUTHOR, self::EDITOR, self::REVIEWER, self::ADMIN],
        'content.edit' => [self::AUTHOR, self::EDITOR, self::REVIEWER, self::ADMIN],
        'review.perform' => [self::REVIEWER, self::ADMIN],
        'editorial.all' => [self::REVIEWER, self::ADMIN],
        'publish' => [self::PUBLISHER],
        'admin' => [self::ADMIN],
        'audit.read' => [self::AUDITOR, self::SECURITY_ADMIN],
        'agent.submit' => [self::AGENT],
        'agent.results.read' => [self::EDITOR],
        'freigabe.view' => [self::EDITOR, self::REVIEWER, self::PUBLISHER, self::ADMIN], // Review und Freigabe von KI-Texten (ADR-CONNECT-014); Veröffentlichen bleibt 'publish'
        'control.view' => self::CONTROL,
        'runtime.manage' => [self::ADMIN, self::RUNTIME_ADMIN],
        'workload.manage' => [self::ADMIN, self::WORKLOAD_ADMIN],
        'workload.operate' => [self::ADMIN, self::WORKLOAD_ADMIN, self::WORKLOAD_OPERATOR],
        'mcp.manage' => [self::ADMIN, self::MCP_ADMIN],
        'security.manage' => [self::ADMIN, self::SECURITY_ADMIN],
        'agentusers.manage' => [self::ADMIN, self::SECURITY_ADMIN, self::RUNTIME_ADMIN],
    ];

    /** @param list<mixed> $claim @return list<string> nur bekannte App Roles */
    public static function filterRoles(array $claim): array
    {
        return array_values(array_unique(array_filter($claim, static fn($r) => is_string($r) && in_array($r, self::ROLES, true))));
    }

    /** App-Rollen, die eine Berechtigung gewähren (Deny by Default: unbekannt = keine). @return list<string> */
    public static function rolesFor(string $permission): array
    {
        return self::MATRIX[$permission] ?? [];
    }

    /** @param list<string> $roles */
    public static function can(array $roles, string $permission): bool
    {
        $allowed = self::MATRIX[$permission] ?? [];
        return (bool) array_intersect($roles, $allowed);
    }
}
