<?php
declare(strict_types=1);

namespace BlogSite;

/**
 * Rechtliche Seiten (ADR-LEGAL-001). Betreiberdaten stammen ausschließlich aus der Konfiguration (Admin → Einstellungen).
 * Es werden keine Angaben erfunden: Solange Pflichtfelder fehlen oder LEGAL_REVIEWED nicht bestätigt ist, zeigen die Seiten nur einen neutralen Hinweis.
 */
final class Legal
{
    public const REQUIRED = ['LEGAL_NAME', 'LEGAL_STREET', 'LEGAL_CITY', 'LEGAL_EMAIL'];
    public const OPTIONAL = ['LEGAL_COUNTRY', 'LEGAL_PHONE', 'LEGAL_REGISTER', 'LEGAL_VAT', 'LEGAL_RESPONSIBLE'];
    public const PAGES = ['impressum', 'datenschutz', 'disclaimer'];

    /** @param array<string,string>|null $env */
    public static function data(?array $env = null): array
    {
        $d = [];
        foreach (array_merge(self::REQUIRED, self::OPTIONAL) as $k) {
            $d[$k] = trim((string) ($env !== null ? ($env[$k] ?? '') : Env::get($k, '')));
        }
        return $d;
    }

    /** @return list<string> fehlende Pflichtfelder */
    public static function missing(?array $env = null): array
    {
        $d = self::data($env);
        return array_values(array_filter(self::REQUIRED, static fn($k) => $d[$k] === ''));
    }

    public static function reviewed(?array $env = null): bool
    {
        $v = $env !== null ? ($env['LEGAL_REVIEWED'] ?? '') : Env::get('LEGAL_REVIEWED', '');
        return in_array((string) $v, ['1', 'true'], true);
    }

    /** Inhalte dürfen nur erscheinen, wenn alles vollständig und vom Betreiber bestätigt ist. */
    public static function ready(?array $env = null): bool
    {
        return self::missing($env) === [] && self::reviewed($env);
    }
}
