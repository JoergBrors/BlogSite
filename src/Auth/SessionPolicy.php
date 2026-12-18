<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/**
 * Sitzungslaufzeiten. Rollenänderungen wirken spätestens nach $absolute Sekunden, weil danach neu
 * angemeldet werden muss. Die Werte sind VORSCHLÄGE; die Revalidierungsfrist ist laut ADR-IAM-005 vor der Abnahme festzulegen.
 */
final class SessionPolicy
{
    public const REVALIDATE_MIN = 300;
    public const REVALIDATE_MAX = 1800;

    /** @param int $revalidate Sekunden, nach denen die Rollen still bei Entra neu bestätigt werden müssen (Vorschlag 600) */
    public function __construct(public readonly int $idle = 1800, public readonly int $absolute = 3600, public readonly int $revalidate = 600)
    {
    }

    public static function fromEnv(?string $revalidate): self
    {
        $r = $revalidate !== null && ctype_digit($revalidate) ? (int) $revalidate : 600;
        return new self(1800, 3600, max(self::REVALIDATE_MIN, min(self::REVALIDATE_MAX, $r)));
    }

    public function revalidationDue(int $revalidatedAt, int $now): bool
    {
        return $now - $revalidatedAt > $this->revalidate;
    }

    public function expired(int $loginAt, int $lastSeen, int $now): bool
    {
        return $now - $lastSeen > $this->idle || $now - $loginAt > $this->absolute;
    }
}
