<?php
declare(strict_types=1);

namespace BlogSite\Security;

use BlogSite\Setup\Paths;

/**
 * Zustand der Geheimnisse, ohne je einen Geheimniswert auszugeben (nur Metadaten: vorhanden, Ablauf, passt zusammen, Dateirechte).
 * Status: ok | warn (≤ warnDays) | critical (≤ criticalDays oder abgelaufen) | missing | error.
 */
final class SecretInventory
{
    public const WARN_DAYS = 60;
    public const CRITICAL_DAYS = 14;

    /** @param \Closure(string):?string $env */
    public function __construct(private readonly \Closure $env, private readonly string $webroot, private readonly \Closure $now)
    {
    }

    /** @return list<array{name:string, status:string, detail:string, days:?int, ref?:int}> */
    public function check(): array
    {
        $out = [];
        foreach (['ENTRA' => 'Entra-Anmeldezertifikat', 'MAIL' => 'Mail-Versandzertifikat', 'AZURE' => 'Azure-Queue-Zertifikat'] as $p => $label) {
            $cert = ($this->env)("{$p}_CERT_PATH");
            $key = ($this->env)("{$p}_KEY_PATH");
            if (!$cert && !$key) {
                $out[] = ['name' => $label, 'status' => $p === 'MAIL' ? 'ok' : 'missing', 'detail' => $p === 'MAIL' ? 'nicht konfiguriert (Versand ohne Zertifikat)' : 'nicht konfiguriert', 'days' => null];
                continue;
            }
            $out[] = $this->certificate($label, (string) $cert, (string) $key);
        }
        $s = ($this->env)('APP_SECRET');
        $out[] = ['name' => 'APP_SECRET', 'status' => $s && strlen($s) >= 32 ? 'ok' : 'error', 'detail' => $s && strlen($s) >= 32 ? 'gesetzt (' . strlen($s) . ' Zeichen)' : 'fehlt oder kürzer als 32 Zeichen', 'days' => null];
        $d = ($this->env)('DB_PASS');
        $out[] = ['name' => 'Datenbankpasswort', 'status' => $d !== null && strlen($d) >= 16 ? 'ok' : 'warn', 'detail' => $d !== null && strlen($d) >= 16 ? 'gesetzt (≥ 16 Zeichen)' : 'fehlt oder kürzer als 16 Zeichen', 'days' => null];
        return $out;
    }

    /** @return array{name:string, status:string, detail:string, days:?int} */
    private function certificate(string $label, string $certPath, string $keyPath): array
    {
        $res = static fn(string $st, string $d, ?int $days = null): array => ['name' => $label, 'status' => $st, 'detail' => $d, 'days' => $days];
        if (!is_file($certPath) || !is_file($keyPath)) {
            return $res('missing', 'Zertifikat oder Schlüssel nicht gefunden');
        }
        foreach ([$certPath, $keyPath] as $f) {
            if (Paths::isInside($f, $this->webroot)) {
                return $res('error', 'liegt im Webroot (nicht zulässig)');
            }
        }
        $cert = (string) file_get_contents($certPath);
        $key = (string) file_get_contents($keyPath);
        $info = openssl_x509_parse($cert);
        if (!$info) {
            return $res('error', 'Zertifikat nicht lesbar');
        }
        if (!openssl_x509_check_private_key($cert, $key)) {
            return $res('error', 'Schlüssel passt nicht zum Zertifikat');
        }
        $warn = '';
        if (DIRECTORY_SEPARATOR === '/' && (fileperms($keyPath) & 0o077) !== 0) {
            $warn = '; Schlüsseldatei ist für andere lesbar (0600 erwartet)';
        }
        $days = (int) floor(((int) $info['validTo_time_t'] - ($this->now)()->getTimestamp()) / 86400);
        $st = $days < 0 || $days <= self::CRITICAL_DAYS ? 'critical' : ($days <= self::WARN_DAYS ? 'warn' : 'ok');
        if ($warn !== '' && $st === 'ok') {
            $st = 'warn';
        }
        $r = $res($st, ($days < 0 ? 'abgelaufen seit ' . (-$days) . ' Tagen' : "läuft in {$days} Tagen ab") . ', Fingerabdruck SHA-1 ' . strtoupper(substr(sha1((string) base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $cert) ?? '')), 0, 12)) . '…' . $warn, $days);
        $r['ref'] = (int) hexdec(substr(sha1((string) base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $cert) ?? '')), 0, 12)); // stabil je Zertifikat; neues Zertifikat = neue Meldungen
        return $r;
    }
}
