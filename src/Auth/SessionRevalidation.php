<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/**
 * Entscheidungen zur stillen Neubestätigung (prompt=none). Rollenentzug oder Deaktivierung in Entra wirken so nach höchstens
 * `revalidate` Sekunden (statt erst nach Ablauf der Sitzung). Reine Funktionen, damit sie ohne Entra testbar sind.
 */
final class SessionRevalidation
{
    /** @return 'none'|'redirect'|'deny' none = weiter, redirect = GET zur stillen Neubestätigung, deny = schreibende Anfrage nicht ausführen */
    public static function decide(bool $authenticated, int $revalidatedAt, SessionPolicy $p, int $now, string $method): string
    {
        if (!$authenticated || !$p->revalidationDue($revalidatedAt, $now)) {
            return 'none';
        }
        return in_array($method, ['GET', 'HEAD'], true) ? 'redirect' : 'deny';
    }

    /** Nur lokale Pfade im geschützten Bereich als Rücksprungziel (kein Open Redirect), sonst /workspace. */
    public static function safeReturn(?string $to): string
    {
        if (!is_string($to) || strlen($to) > 300 || !preg_match('#^/(workspace|admin|audit)(/[A-Za-z0-9._~%-]*)*(\?[A-Za-z0-9=&%._~:+-]*)?$#', $to) || str_contains($to, '//') || str_contains($to, '..')) {
            return '/workspace';
        }
        return $to;
    }
}
