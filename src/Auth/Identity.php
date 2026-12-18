<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/** Authentifizierte Identität; maßgeblich sind tid und oid, nicht die E-Mail (ADR-IAM-005). */
final class Identity
{
    /** @param list<string> $roles */
    public function __construct(
        public readonly string $tid,
        public readonly string $oid,
        public readonly string $name,
        public readonly array $roles,
    ) {
    }

    public function can(string $permission): bool
    {
        return Authorization::can($this->roles, $permission);
    }
}
