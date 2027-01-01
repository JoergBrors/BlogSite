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
        'iam.manage' => [self::ADMIN], // Identity und Access (ADR-IAM-016): fest im Code, nie konfigurierbar
    ];

    /** @var array{map:array<string,string>,grants:array<string,array{add:list<string>,remove:list<string>}>}|null */
    private static ?array $cfg = null;
    private static bool $loaded = false;

    /** Aktive IAM-Konfiguration (einmal je Anfrage); bei jedem Fehler gelten die Standardwerte im Code. */
    private static function cfg(): array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            try {
                self::$cfg = IamConfig::loadActive(\BlogSite\Db::pdo());
            } catch (\Throwable) {
                self::$cfg = null;
            }
        }
        return self::$cfg ?? IamConfig::empty();
    }

    /** Konfiguration neu laden (nach Änderung) oder für Tests setzen. */
    public static function reload(?array $cfg = null): void
    {
        self::$cfg = $cfg === null ? null : IamConfig::sanitize($cfg);
        self::$loaded = $cfg !== null;
    }

    /** Aktive Konfiguration für Anzeige und Simulator. */
    public static function config(): array
    {
        return self::cfg();
    }

    /** Rollenwerte aus dem Token, die weder Standardrolle noch konfiguriert zugeordnet sind (gültiges Format, höchstens 20). @param list<mixed> $claim @return list<string> */
    public static function unmappedClaims(array $claim): array
    {
        $map = self::cfg()['map'];
        $out = array_filter($claim, static fn($r) => is_string($r) && preg_match('/^[A-Za-z0-9._-]{2,64}$/', $r) === 1 && !in_array($r, self::ROLES, true) && !isset($map[$r]));
        return array_slice(array_values(array_unique($out)), 0, 20);
    }

    /** Alle bekannten Berechtigungen. @return list<string> */
    public static function permissions(): array
    {
        return array_keys(self::MATRIX);
    }

    /** Standardrollen einer Berechtigung laut Code. @return list<string> */
    public static function defaultRolesFor(string $permission): array
    {
        return self::MATRIX[$permission] ?? [];
    }

    /** @param list<mixed> $claim @return list<string> nur bekannte App Roles; zusätzliche Entra-Werte nur über das konfigurierte Mapping */
    public static function filterRoles(array $claim): array
    {
        $map = self::cfg()['map'];
        $out = [];
        foreach ($claim as $r) {
            if (!is_string($r)) {
                continue;
            }
            if (in_array($r, self::ROLES, true)) {
                $out[] = $r;
            } elseif (isset($map[$r])) {
                $out[] = $map[$r];
            }
        }
        return array_values(array_unique($out));
    }

    /** App-Rollen, die eine Berechtigung gewähren (Deny by Default: unbekannt = keine). @return list<string> */
    public static function rolesFor(string $permission): array
    {
        return IamConfig::effectiveRoles($permission, self::cfg());
    }

    /** @param list<string> $roles */
    public static function can(array $roles, string $permission): bool
    {
        $allowed = IamConfig::effectiveRoles($permission, self::cfg());
        return (bool) array_intersect($roles, $allowed);
    }
}
