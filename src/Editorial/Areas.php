<?php

declare(strict_types=1);

namespace BlogSite\Editorial;

/** Veröffentlichungsbereiche (ADR-PUBLIC-001): Frontmatter/URL-Name ↔ articles.kind. Unbekannte Werte werden abgelehnt, nie still zu „blog“. */
final class Areas
{
    /** @var array<string,string> Bereich (Frontmatter, URL) → articles.kind */
    public const MAP = ['blog' => 'blog', 'recherche' => 'research', 'outside' => 'outside'];

    public static function valid(string $area): bool
    {
        return isset(self::MAP[$area]);
    }

    public static function kind(string $area): string
    {
        return self::MAP[$area] ?? throw new \InvalidArgumentException('Unbekannter Bereich.');
    }

    /** articles.kind → Bereichsname; Unbekanntes fällt auf „blog“ zurück (nur für Anzeige). */
    public static function area(string $kind): string
    {
        $a = array_search($kind, self::MAP, true);
        return $a === false ? 'blog' : (string) $a;
    }

    /** Wert aus Formular/Altdaten → gültiger Bereich (für Formulare mit Auswahlfeld). */
    public static function normalize(string $area): string
    {
        return self::valid($area) ? $area : 'blog';
    }
}
