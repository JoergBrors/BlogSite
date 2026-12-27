<?php
declare(strict_types=1);

namespace BlogSite\Connect;

/**
 * Verständliche Fehlermeldungen mit Lösungsvorschlag (ADR-UX-005) und Konfigurations-Vorabprüfung.
 * Enthält nur feste Texte und Codes, nie Werte aus Geheimnissen.
 */
final class Hints
{
    /** @var array<string,array{title:string,action:string,link:string}> */
    private const MAP = [
        'no_recipients' => ['title' => 'Kein Verschlüsselungsempfänger eingerichtet', 'action' => 'Empfänger eintragen', 'link' => '#konfiguration'],
        'secret_missing' => ['title' => 'KI-Zugangsdaten fehlen auf der Runtime', 'action' => 'Provider einrichten', 'link' => '/admin/provider'],
        'budget_day' => ['title' => 'Tageslimit der Kosten erreicht', 'action' => 'Budget prüfen', 'link' => '#konfiguration'],
        'budget_exceeded' => ['title' => 'Kostenlimit je Lauf überschritten', 'action' => 'Budget prüfen', 'link' => '#konfiguration'],
        'setup_required' => ['title' => 'Einrichtung erforderlich', 'action' => 'Konfiguration prüfen', 'link' => '#konfiguration'],
        'interrupted' => ['title' => 'Lauf wurde unterbrochen (Neustart der Runtime)', 'action' => 'Diagnose öffnen', 'link' => '/admin/verbindungen'],
        'provider_timeout' => ['title' => 'Der Anbieter hat nicht rechtzeitig geantwortet', 'action' => 'Laufzeitlimit prüfen', 'link' => '#konfiguration'],
        'invalid_output' => ['title' => 'Die Antwort des Anbieters war unbrauchbar', 'action' => 'Anweisungen prüfen', 'link' => '#konfiguration'],
        'batch_unsupported' => ['title' => 'Batch ist hier nicht möglich (nur „openai“ ohne eigenes Gateway und ohne KI-Websuche) – Ausführungsmodus auf „Batch bevorzugen“ oder „Live“ ändern', 'action' => 'Modus ändern', 'link' => '#konfiguration'],
        'batch_pending' => ['title' => 'Batch läuft beim Anbieter – das Ergebnis wird automatisch abgeholt (bis zu 24 Stunden)', 'action' => 'Abwarten', 'link' => '#konfiguration'],
        'batch_failed' => ['title' => 'Der Batch beim Anbieter ist fehlgeschlagen – erneut ausführen oder Modus „Live“ wählen', 'action' => 'Modus ändern', 'link' => '#konfiguration'],
        'batch_expired' => ['title' => 'Der Batch ist nach 24 Stunden abgelaufen – erneut ausführen oder Modus „Live“ wählen', 'action' => 'Modus ändern', 'link' => '#konfiguration'],
        'missed' => ['title' => 'Lauf wurde verpasst (Runtime war nicht aktiv)', 'action' => 'Runtime prüfen', 'link' => '/admin/verbindungen'],
    ];

    /** @return array{title:string,action:string,link:string}|null */
    public static function describe(?string $code): ?array
    {
        return $code !== null ? (self::MAP[$code] ?? null) : null;
    }

    /** Text für Tabellenzellen: verständlich, Code bleibt als Titel erhalten. */
    public static function label(?string $code): string
    {
        if ($code === null || $code === '') {
            return '';
        }
        return self::MAP[$code]['title'] ?? $code;
    }

    /**
     * Vorabprüfung einer Workload-Definition. Leere Liste = betriebsbereit.
     * Die Runtime prüft zusätzlich lokal (Secrets) und führt bei Fehlern keine Läufe aus.
     *
     * @param array<string,mixed> $def
     * @return list<string> Fehlercodes
     */
    public static function health(array $def): array
    {
        $issues = [];
        if (($def['component'] ?? '') !== 'mcp-worker' && ($def['delivery'] ?? '') !== 'plain' && (!is_array($def['recipients'] ?? null) || $def['recipients'] === [])) {
            $issues[] = 'no_recipients';
        }
        return $issues;
    }
}
