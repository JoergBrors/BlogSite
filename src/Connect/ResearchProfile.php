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

    public const GENERIC_TASK = 'Zu einem Thema recherchieren und zusammenfassen';
    private const RULES = ' Nenne zu jeder Aussage die Quelle (Catalog-Eintrag), kennzeichne Unsicheres als solches und erfinde nichts. Nutze ausschließlich die bereitgestellten Catalog-Daten.';

    /** @return array<string,array{task:string,instructions:string}> Aufgabe und Anweisungen passend zum Recherchetyp. */
    public static function tasks(): array
    {
        $t = [
            'security' => ['Sicherheitslage aus dem Security Radar zusammenfassen', 'Fasse neue Schwachstellen, Sicherheitsmeldungen und Patches des Zeitraums zusammen. Ordne nach Schweregrad, nenne betroffene Produkte und Versionen sowie empfohlene Maßnahmen.'],
            'azure' => ['Azure-Änderungen und Retirements zusammenfassen', 'Fasse neue Azure-Funktionen, Änderungen und Abkündigungen (Retirements) des Zeitraums zusammen. Nenne Termine, betroffene Dienste und notwendige Maßnahmen.'],
            'm365' => ['Microsoft-365-Neuerungen und Änderungen zusammenfassen', 'Fasse Roadmap-Einträge, Message-Center-Hinweise und Änderungen für Microsoft 365 des Zeitraums zusammen. Nenne Termine, Auswirkungen auf Administratoren und Anwender sowie Maßnahmen.'],
            'apple' => ['Apple-Enterprise-Neuerungen zusammenfassen', 'Fasse Neuerungen, Sicherheitsupdates und Änderungen für Apple-Geräte im Unternehmenseinsatz (Verwaltung, MDM, Releases) des Zeitraums zusammen.'],
            'community' => ['Community-Themen und Diskussionen zusammenfassen', 'Fasse die wichtigsten Themen, Trends und Praxiserfahrungen aus den Community-Quellen des Zeitraums zusammen. Trenne belegte Fakten von Meinungen.'],
            'trend' => ['Trends im Zeitraum analysieren', 'Analysiere wiederkehrende Themen, Häufungen und Veränderungen im Zeitraum. Beschreibe Trends mit Belegen und trenne Beobachtung von Interpretation.'],
            'detail' => ['Technische Detailanalyse erstellen', 'Erstelle eine technische Detailanalyse zu den ausgewählten Einträgen: Versionen, Abhängigkeiten, Fakten und Belege. Weise auf Widersprüche zwischen Quellen hin.'],
            'compare' => ['Produkte vergleichen', 'Vergleiche die betroffenen Produkte oder Versionen anhand der Fakten der Catalogs (Funktionen, Versionen, Termine). Stelle Unterschiede tabellarisch dar.'],
            'release' => ['Releases und Versionen analysieren', 'Fasse neue Releases und Versionsänderungen des Zeitraums zusammen: Neuerungen, Breaking Changes, Fehlerbehebungen und Update-Empfehlung.'],
        ];
        $o = [];
        foreach ($t as $k => [$task, $ins]) {
            $o[$k] = ['task' => $task, 'instructions' => $ins . self::RULES];
        }
        return $o;
    }

    /** @return array{task:string,instructions:string}|null null = Typ „custom“ behält die Vorgabe */
    public static function taskFor(string $type): ?array
    {
        return self::tasks()[$type] ?? null;
    }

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
