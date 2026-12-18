<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/**
 * Sitzungslaufzeiten. Rollenänderungen wirken spätestens nach $absolute Sekunden, weil danach neu
 * angemeldet werden muss. Die Werte sind VORSCHLÄGE; die Revalidierungsfrist ist laut ADR-IAM-005 vor der Abnahme festzulegen.
 */
final class SessionPolicy
{
    public function __construct(public readonly int $idle = 1800, public readonly int $absolute = 3600)
    {
    }

    public function expired(int $loginAt, int $lastSeen, int $now): bool
    {
        return $now - $lastSeen > $this->idle || $now - $loginAt > $this->absolute;
    }
}
