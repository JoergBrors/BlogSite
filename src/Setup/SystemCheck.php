<?php
declare(strict_types=1);

namespace BlogSite\Setup;

/** Systemprüfung (Setup-ADR, Abschnitt 3). Zustände: ok, warn, error, unchecked. Fehler blockieren den Abschluss. */
final class SystemCheck
{
    /** @return list<array{id:string,label:string,state:string,detail:string}> */
    public function run(string $configDir, string $webroot, bool $https, ?\PDO $pdo = null, bool $network = false): array
    {
        $r = [];
        $add = static function (string $id, string $label, string $state, string $detail = '') use (&$r): void {
            $r[] = ['id' => $id, 'label' => $label, 'state' => $state, 'detail' => $detail];
        };
        $add('php', 'PHP-Version (≥ 8.2)', version_compare(PHP_VERSION, '8.2.0', '>=') ? 'ok' : 'error', PHP_VERSION);
        foreach (['pdo_mysql' => 'error', 'openssl' => 'error', 'mbstring' => 'error', 'curl' => 'error', 'intl' => 'warn', 'sodium' => 'warn'] as $ext => $sev) {
            $add("ext-$ext", "Erweiterung $ext", extension_loaded($ext) ? 'ok' : $sev);
        }
        $add('https', 'HTTPS', $https ? 'ok' : 'error', $https ? '' : 'Setup nur über HTTPS (außer lokal)');
        $outside = !Paths::isInside($configDir, $webroot);
        $add('config-outside-webroot', 'Konfiguration außerhalb des Webroots', $outside ? 'ok' : 'error');
        $add('config-writable', 'Konfigurationsverzeichnis beschreibbar', is_dir($configDir) && is_writable($configDir) ? 'ok' : 'error');
        if ($pdo) {
            try {
                $v = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
                $add('db', 'Datenbankzugriff', 'ok', $v);
                $add('db-version', 'MariaDB (≥ 10.5)', preg_match('/MariaDB/i', $v) && version_compare(explode('-', $v)[0], '10.5', '>=') ? 'ok' : 'warn', $v);
            } catch (\Throwable) {
                $add('db', 'Datenbankzugriff', 'error', 'Verbindung fehlgeschlagen');
            }
        } else {
            $add('db', 'Datenbankzugriff', 'unchecked', 'Noch nicht konfiguriert');
        }
        $add('limits', 'Upload- und Speicherlimits', 'ok', 'upload_max_filesize=' . ini_get('upload_max_filesize') . ', post_max_size=' . ini_get('post_max_size') . ', memory_limit=' . ini_get('memory_limit'));
        if ($network && extension_loaded('curl')) {
            $ch = curl_init('https://login.microsoftonline.com/common/v2.0/.well-known/openid-configuration');
            curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
            curl_exec($ch);
            $add('egress-entra', 'Ausgehendes HTTPS zu Entra', curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 ? 'ok' : 'error');
        } else {
            $add('egress-entra', 'Ausgehendes HTTPS zu Entra', 'unchecked');
        }
        foreach (['cron' => 'Cron-Verfügbarkeit (Tarif)', 'ssh' => 'SSH/SFTP-Zugang', 'tariff' => 'STRATO-Tarifmerkmale (PHP-/MariaDB-Version, Limits)'] as $id => $label) {
            $add($id, $label, 'unchecked', 'Manuell prüfen; ohne Cron laufen Agenten extern');
        }
        return $r;
    }

    /** @param list<array{state:string}> $results */
    public static function blocks(array $results): bool
    {
        foreach ($results as $x) {
            if ($x['state'] === 'error') {
                return true;
            }
        }
        return false;
    }
}
