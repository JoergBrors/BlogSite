<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use PDO;

/**
 * Globale Verschlüsselungsrichtlinie (ADR-CONNECT-015). Ein Schalter für alles ("Verschlüsselung aus") und je Methode eine Abweichung.
 * Je Methode: inherit (folgt dem globalen Schalter) | encrypted | plain | off (Methode gesperrt).
 * Standard: Verschlüsselung an. Nur Administratoren ändern die Richtlinie; jede Änderung wird auditiert.
 */
final class EncryptionPolicy
{
    /** Schlüsselpräfix in app_settings. Die Tests setzen ein eigenes Präfix, damit sie die echten Einstellungen nie überschreiben oder löschen. */
    public static string $prefix = 'encryption.';
    /** Methode => Beschriftung, Hilfe. */
    public const METHODS = [
        'draft_upload' => ['Entwürfe hochladen', 'Autoren laden Entwürfe hoch. Klartext: Markdown oder Paket (.md/.json) wird angenommen und im Server gespeichert.'],
        'review' => ['Prüfen (Import/Freigabe)', 'Reviewer prüfen eingereichte Entwürfe. Verschlüsselt: Chiffrat laden, in der Autoren-App importieren, Prüfsumme bestätigen. Klartext: Text im Browser lesen und freigeben.'],
        'publish' => ['Veröffentlichen', 'Verschlüsselt: Publisher lädt das Veröffentlichungspaket hoch. Klartext: Der gespeicherte Entwurf wird direkt veröffentlicht.'],
        'result_import' => ['Agent-Ergebnis übernehmen', 'Übernahme eines Agent-Ergebnisses als Entwurf. Klartext-Ergebnisse werden als Klartext-Entwurf übernommen.'],
        'mcp_results' => ['Ergebnisse öffentlicher MCP-Aufträge', 'Standard = Einstellung der Verarbeitungsgruppe (ADR-CONNECT-013).'],
    ];
    public const MODES = ['inherit' => 'Standard (folgt dem globalen Schalter)', 'encrypted' => 'Verschlüsselt', 'plain' => 'Klartext', 'off' => 'Gesperrt'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string,string> */
    private function all(): array
    {
        try {
            return $this->keyed("SELECT k, v FROM app_settings WHERE k LIKE ?") ?: [];
        } catch (\Throwable) {
            return []; // Migration 031 noch nicht eingespielt: Standard = verschlüsselt
        }
    }

    /** @return array<string,string> */
    private function keyed(string $sql): array
    {
        $s = $this->pdo->prepare($sql);
        $s->execute([self::$prefix . '%']);
        return $s->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    }

    public function globalOff(): bool
    {
        return ($this->all()[self::$prefix . 'global'] ?? 'on') === 'off';
    }

    /** Eingestellter Wert (inherit|encrypted|plain|off). */
    public function setting(string $method): string
    {
        $v = $this->all()[self::$prefix . 'm.' . $method] ?? 'inherit';
        return isset(self::MODES[$v]) ? $v : 'inherit';
    }

    /** Wirksamer Modus: encrypted | plain | off. */
    public function mode(string $method): string
    {
        $s = $this->setting($method);
        if ($s !== 'inherit') {
            return $s;
        }
        return $this->globalOff() ? 'plain' : 'encrypted';
    }

    public function isPlain(string $method): bool
    {
        return $this->mode($method) === 'plain';
    }

    public function isOff(string $method): bool
    {
        return $this->mode($method) === 'off';
    }

    /** MCP-Ergebnisse: ausdrücklich eingestellt oder (Standard) die Einstellung der Gruppe; globaler Schalter "aus" macht Klartext. */
    public function mcpPlain(bool $groupPlain): bool
    {
        return match ($this->setting('mcp_results')) {
            'plain' => true,
            'encrypted', 'off' => false,
            default => $groupPlain || $this->globalOff(),
        };
    }

    /** @param array<string,mixed> $in @return list<string> Fehler */
    public function save(array $in, string $byOid): array
    {
        $rows = [self::$prefix . 'global' => (($in['global'] ?? 'on') === 'off') ? 'off' : 'on'];
        foreach (array_keys(self::METHODS) as $m) {
            $v = is_string($in['m'][$m] ?? null) ? $in['m'][$m] : 'inherit';
            $rows[self::$prefix . 'm.' . $m] = isset(self::MODES[$v]) ? $v : 'inherit';
        }
        $st = $this->pdo->prepare('INSERT INTO app_settings (k, v, updated_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by)');
        foreach ($rows as $k => $v) {
            $st->execute([$k, $v, $byOid]);
        }
        return [];
    }

    /** @return array<string,string> Rohwerte für die Anzeige */
    public function snapshot(): array
    {
        $out = ['global' => $this->globalOff() ? 'off' : 'on'];
        foreach (array_keys(self::METHODS) as $m) {
            $out[$m] = $this->setting($m);
        }
        return $out;
    }
}
