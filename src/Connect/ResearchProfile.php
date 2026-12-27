<?php
declare(strict_types=1);

namespace BlogSite\Connect;

/** Einstellungen einer Catalog-basierten Recherche (ADR-RESEARCH-001/003): nur Auswahlwerte, keine Freitextfelder für Modelle, URLs oder Werkzeuge. */
final class ResearchProfile
{
    public const TYPES = ['security' => 'Security Radar', 'azure' => 'Azure Radar', 'm365' => 'Microsoft 365 Radar', 'apple' => 'Apple Enterprise Radar', 'community' => 'Community Radar', 'trend' => 'Trendanalyse', 'detail' => 'Technische Detailrecherche', 'compare' => 'Produktvergleich', 'release' => 'Release-Analyse', 'custom' => 'Eigene Recherche'];
    public const DEPTH = ['quick' => 'Schnellüberblick – wichtigste Änderungen', 'standard' => 'Standardanalyse – Auswirkungen und Maßnahmen', 'detail' => 'Technische Detailanalyse – Versionen, Abhängigkeiten, Fakten', 'deep' => 'Deep Research – umfassend, mit Referenzen'];
    public const DEPTH_ITEMS = ['quick' => 10, 'standard' => 25, 'detail' => 40, 'deep' => 60];
    public const PERIOD = ['since_last' => 'Seit dem letzten erfolgreichen Lauf', '24h' => 'Letzte 24 Stunden', '7d' => 'Letzte 7 Tage', '30d' => 'Letzte 30 Tage'];
    public const MODE = ['no_ai' => 'Ohne KI – regelbasierte Auswertung', 'batch_preferred' => 'Batch bevorzugen – kostenoptimiert', 'batch_only' => 'Ausschließlich Batch', 'adaptive' => 'Automatisch – nach Priorität und Budget', 'live' => 'Live – unmittelbare KI-Analyse'];
    public const OUTPUT = ['report' => 'Recherchebericht', 'draft' => 'Technischer Artikelentwurf', 'digest' => 'Security Digest', 'summary' => 'Management Summary', 'releases' => 'Release-Übersicht'];

    /** @return array{type:string,depth:string,period:string,mode:string,output:string,budgetEur:float,deepLinks:bool} */
    public static function defaults(): array
    {
        return ['type' => 'custom', 'depth' => 'standard', 'period' => 'since_last', 'mode' => 'adaptive', 'output' => 'report', 'budgetEur' => 1.0, 'deepLinks' => false];
    }

    /**
     * @param array<string,mixed> $r @return array{type:string,depth:string,period:string,mode:string,output:string,budgetEur:float,deepLinks:bool}
     * @throws \InvalidArgumentException
     */
    public static function validate(array $r): array
    {
        $d = self::defaults();
        foreach (['type' => self::TYPES, 'depth' => self::DEPTH, 'period' => self::PERIOD, 'mode' => self::MODE, 'output' => self::OUTPUT] as $k => $allowed) {
            $v = $r[$k] ?? $d[$k];
            if (!is_string($v) || !isset($allowed[$v])) {
                throw new \InvalidArgumentException("research.{$k} ungültig");
            }
            $d[$k] = $v;
        }
        $b = $r['budgetEur'] ?? $d['budgetEur'];
        if (!is_numeric($b) || $b < 0 || $b > 100) {
            throw new \InvalidArgumentException('research.budgetEur: 0–100');
        }
        $d['budgetEur'] = round((float) $b, 2);
        if (isset($r['deepLinks']) && !is_bool($r['deepLinks'])) {
            throw new \InvalidArgumentException('research.deepLinks: true oder false');
        }
        $d['deepLinks'] = ($r['deepLinks'] ?? false) === true;
        return $d;
    }

    /** @param array<string,mixed> $p Formularfelder rs_* @return array<string,mixed> */
    public static function fromForm(array $p): array
    {
        return ['type' => (string) ($p['rs_type'] ?? 'custom'), 'depth' => (string) ($p['rs_depth'] ?? 'standard'), 'period' => (string) ($p['rs_period'] ?? 'since_last'), 'mode' => (string) ($p['rs_mode'] ?? 'adaptive'),
            'output' => (string) ($p['rs_output'] ?? 'report'), 'budgetEur' => str_replace(',', '.', (string) ($p['rs_budget'] ?? '1')), 'deepLinks' => !empty($p['rs_deeplinks'])];
    }
}
