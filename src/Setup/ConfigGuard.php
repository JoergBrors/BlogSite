<?php
declare(strict_types=1);

namespace BlogSite\Setup;

/** Legt Zugriffssperren (.htaccess) in config/ und config/certs/ an bzw. stellt sie wieder her. Nur zusätzlicher Schutz – config/ liegt außerhalb von public/. */
final class ConfigGuard
{
    public const CONTENT = "# Nichts in diesem Ordner darf über das Web ausgeliefert werden (Konfiguration, Zertifikate, Schlüssel). Zusätzlicher Schutz:\n# config/ liegt normalerweise außerhalb der Dokumentenwurzel.\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\nOptions -Indexes\n";

    /** @return array{config:bool,certs:bool} Ist die Sperre jetzt vorhanden? (legt fehlende Dateien an; certs/ nur, wenn der Ordner existiert) */
    public static function ensure(string $configDir): array
    {
        $r = ['config' => false, 'certs' => false];
        foreach (['config' => $configDir, 'certs' => $configDir . '/certs'] as $k => $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $f = $dir . '/.htaccess';
            if (!is_file($f) || !str_contains((string) file_get_contents($f), 'Require all denied')) {
                @file_put_contents($f, self::CONTENT, LOCK_EX);
            }
            $r[$k] = is_file($f) && str_contains((string) file_get_contents($f), 'Require all denied');
        }
        return $r;
    }
}
