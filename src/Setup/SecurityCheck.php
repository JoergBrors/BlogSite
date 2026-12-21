<?php
declare(strict_types=1);

namespace BlogSite\Setup;

use PDO;

/** Sicherheitsprüfung vor dem Abschluss (Setup-ADR Schritt 11). Fehler blockieren, Warnungen nicht. */
final class SecurityCheck
{
    /**
     * Zu weitreichende Rechte aus den Zeilen von SHOW GRANTS (jede Zeile einzeln bewertet).
     * Erlaubt: USAGE auf *.* und beliebige Rechte (auch ALL PRIVILEGES) auf eine einzelne, benannte Datenbank.
     * Zu weitreichend: globale Rechte (*.*) wie ALL PRIVILEGES, SUPER, FILE, CREATE USER, RELOAD, SHUTDOWN, PROCESS,
     * Rechte auf alle Datenbanken (`%`.*) und jedes WITH GRANT OPTION.
     * @param list<string> $lines
     * @return list<string>
     */
    public static function adminGrants(array $lines): array
    {
        $bad = [];
        foreach ($lines as $line) {
            if (!preg_match('/^GRANT\s+(.+?)\s+ON\s+(\S+)\s+TO\b/is', $line, $m)) {
                $bad[] = $line; // unbekanntes Format: im Zweifel melden
                continue;
            }
            [, $privs, $scope] = $m;
            [$db] = explode('.', $scope, 2) + [''];
            $db = trim($db, '`\'"');
            $global = $db === '*' || $db === '%';
            $heavy = (bool) preg_match('/\b(ALL(\s+PRIVILEGES)?|SUPER|FILE|CREATE\s+USER|RELOAD|SHUTDOWN|PROCESS|GRANT\s+OPTION)\b/i', $privs);
            if (($global && $heavy) || preg_match('/\bWITH\s+GRANT\s+OPTION\b/i', $line)) {
                $bad[] = $line;
            }
        }
        return $bad;
    }

    /**
     * @param array<string,string> $cfg  Werte aus config/.env
     * @return list<array{id:string,label:string,state:string,detail:string}>
     */
    public function run(array $cfg, string $configDir, string $webroot, ?PDO $pdo, bool $windows = PHP_OS_FAMILY === 'Windows'): array
    {
        $r = [];
        $add = static function (string $id, string $label, string $state, string $detail = '') use (&$r): void {
            $r[] = ['id' => $id, 'label' => $label, 'state' => $state, 'detail' => $detail];
        };
        $add('secret', 'Anwendungsgeheimnis gesetzt (≥ 32 Zeichen)', strlen($cfg['APP_SECRET'] ?? '') >= 32 ? 'ok' : 'error');
        $url = $cfg['APP_URL'] ?? '';
        $add('https', 'Basis-URL über HTTPS', str_starts_with($url, 'https://') ? 'ok' : (preg_match('#^http://(127\.0\.0\.1|localhost)#', $url) ? 'warn' : 'error'), preg_match('#^http://(127\.0\.0\.1|localhost)#', $url) ? 'Nur für lokale Entwicklung' : '');
        $add('entra', 'Entra-Konfiguration vollständig', ($cfg['ENTRA_TENANT_ID'] ?? '') && ($cfg['ENTRA_CLIENT_ID'] ?? '') && is_file($cfg['ENTRA_CERT_PATH'] ?? '') && is_file($cfg['ENTRA_KEY_PATH'] ?? '') ? 'ok' : 'error');
        $add('age', 'Öffentlicher age-Empfängerschlüssel gesetzt', ($cfg['AGE_RECIPIENT'] ?? '') !== '' ? 'ok' : 'error');
        $key = $cfg['ENTRA_KEY_PATH'] ?? '';
        $add('key-outside', 'Privater Entra-Schlüssel außerhalb des Webroots', $key !== '' && !Paths::isInside($key, $webroot) ? 'ok' : 'error');
        $add('config-outside', 'Konfiguration außerhalb des Webroots', !Paths::isInside($configDir, $webroot) ? 'ok' : 'error');
        if ($windows) {
            $add('perms', 'Dateirechte für Schlüssel und .env', 'unchecked', 'Unter Windows ACLs manuell prüfen');
        } else {
            $loose = [];
            foreach ([$key, $configDir . '/.env'] as $f) {
                if ($f !== '' && is_file($f) && (fileperms($f) & 0077) !== 0) {
                    $loose[] = basename($f);
                }
            }
            $add('perms', 'Restriktive Dateirechte (0600)', $loose ? 'error' : 'ok', implode(', ', $loose));
        }
        $leak = [];
        foreach (array_merge(glob($configDir . '/*') ?: [], glob($configDir . '/*/*') ?: []) as $f) {
            if (!is_file($f) || filesize($f) >= 2_000_000) {
                continue;
            }
            // Gesperrte Dateien (unter Windows z. B. die gerade offene Sitzungsdatei) lassen sich nicht lesen: überspringen statt Notice/Header-Fehler
            $content = @file_get_contents($f);
            if ($content !== false && str_contains($content, 'AGE-SECRET-KEY-')) {
                $leak[] = basename($f);
            }
        }
        $add('no-age-private', 'Kein privater age-Schlüssel auf dem Server', $leak ? 'error' : 'ok', implode(', ', $leak));
        $add('display-errors', 'PHP zeigt keine Fehler an (display_errors)', in_array(strtolower((string) ini_get('display_errors')), ['', '0', 'off', 'false', 'stderr'], true) ? 'ok' : 'warn');
        $add('expose-php', 'PHP-Version nicht im Header (expose_php)', ini_get('expose_php') ? 'warn' : 'ok');
        if ($pdo) {
            $bad = self::adminGrants($pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN));
            $exception = ($cfg['DB_ADMIN_EXCEPTION'] ?? '') === '1'; // ausdrücklich genehmigte Ausnahme (ADR-SEC-001, Abschnitt Datenbankrechte)
            $add('db-grants', 'Datenbankbenutzer ohne Admin-Rechte', $bad ? ($exception ? 'warn' : 'error') : 'ok', $bad && $exception ? 'Genehmigte Ausnahme (DB_ADMIN_EXCEPTION=1): erweiterte Rechte sind kein Ersatz für Rechtetrennung. Kompensierend: ausschließlich parametrisierte PDO-Abfragen, zentrale Db-Schicht, Entra-Rollen, verschlüsselte Inhalte, externe Sicherungen, Audit.' : ($bad ? 'Zu weitreichend: ' . implode(' | ', array_map(static fn (string $g): string => preg_replace('/ IDENTIFIED BY .*$/i', '', $g) ?? $g, $bad)) : 'Minimale Rechte auf die Anwendungsdatenbank genügen'));
            $have = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            $missing = array_diff(['articles', 'audit_events', 'rate_limits', 'drafts', 'article_versions'], $have);
            $add('schema', 'Datenbankschema vollständig', $missing ? 'error' : 'ok', implode(', ', $missing));
        } else {
            $add('db-grants', 'Datenbankbenutzer ohne Admin-Rechte', 'error', 'Keine Datenbankverbindung');
        }
        return $r;
    }
}
