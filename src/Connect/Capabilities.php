<?php
declare(strict_types=1);

namespace BlogSite\Connect;

/**
 * Versioniertes Capability-Register (ADR-CONNECT-021). Fähigkeit ist etwas anderes als Berechtigung, Konfiguration und momentane Verfügbarkeit.
 * Vorhandene Befehlsnamen des Agents (commands) bleiben maßgeblich; die übrigen Namen sind Abbildungen darauf, damit ältere Agents weiter passen.
 */
final class Capabilities
{
    public const VERSION = 1;

    /** Bezeichner des Auftrags → tatsächlich gemeldeter Befehl des Agents. */
    public const ALIASES = [
        'engineering.execute' => 'engineering.run',
        'catalog.fetch' => 'catalog.fetch',
        'catalog.probe' => 'catalog.probe',
        'catalog.dryrun' => 'engineering.run',
        'catalog.validate' => 'engineering.run',
        'engineering.quality' => 'engineering.run',
    ];

    /** Bekannte Fähigkeiten (Beschreibung); nur Anzeige. */
    public const KNOWN = [
        'catalog.fetch' => 'Quellen abrufen', 'catalog.parse' => 'RSS, Atom, JSON und CSV verarbeiten', 'catalog.lookup' => 'Externe Daten nachschlagen',
        'catalog.enrich' => 'Datensätze anreichern', 'catalog.probe' => 'Quellen prüfen', 'catalog.dryrun' => 'Isolierte Catalog-Ausführung',
        'catalog.validate' => 'Konfiguration prüfen', 'html.extract' => 'Technische Inhalte extrahieren', 'html.classify' => 'Inhalte klassifizieren',
        'knowledge.index' => 'Dokumente aufbereiten', 'engineering.execute' => 'Engineering-Aufträge durchführen', 'engineering.quality' => 'Quality Reports erzeugen',
        'research.run' => 'KI-Recherchen durchführen', 'provider.batch' => 'Batch-Verarbeitung',
    ];

    /** Nutzungszweck → erforderliche Fähigkeiten (in Agent-Schreibweise). */
    public const REQUIRES = [
        'engineering' => ['engineering.run'],
        'probe' => ['catalog.probe'],
        'adapter' => ['adapter.test'],
        'catalog' => ['catalog.fetch'],
    ];

    /** Erste Agent-Version mit engineering.run; gilt nur als abgeleiteter Rückfall, wenn der Agent keine Fähigkeiten meldet. */
    public const MIN_ENGINEERING_AGENT = '0.2.7';

    /** Meldung normalisieren: nur bekannte Form, höchstens 40 Einträge. @param mixed $raw @return list<string> */
    public static function normalize(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = $raw === '' ? [] : explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $x) {
            if (is_string($x) && preg_match('/^[a-z_.]{2,30}$/', $x) === 1) {
                $out[$x] = true;
            }
        }
        return array_slice(array_keys($out), 0, 40);
    }

    /** Gemeldete Fähigkeiten inklusive Abbildungen (umgekehrt: engineering.run ⇒ engineering.execute usw.). @param list<string> $reported @return list<string> */
    public static function expand(array $reported): array
    {
        $set = array_fill_keys($reported, true);
        foreach (self::ALIASES as $name => $cmd) {
            if (isset($set[$cmd])) {
                $set[$name] = true;
            }
        }
        return array_keys($set);
    }
}
