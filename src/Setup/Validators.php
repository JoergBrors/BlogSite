<?php
declare(strict_types=1);

namespace BlogSite\Setup;

/** Eingabevalidierung des Setup-Assistenten. Rückgabe: [Wert, Fehlertext]; bei Fehler ist der Wert null. */
final class Validators
{
    /** @return array{0:?string,1:?string} */
    public static function guid(string $v): array
    {
        $v = strtolower(trim($v));
        return preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/', $v) ? [$v, null] : [null, 'Bitte eine gültige GUID eintragen (z. B. 00000000-0000-0000-0000-000000000000).'];
    }

    /** @return array{0:?string,1:?string} nur HTTPS; http nur für Loopback in der Entwicklung */
    public static function baseUrl(string $v, bool $allowLoopbackHttp = false): array
    {
        $p = parse_url(trim($v));
        $host = strtolower((string) ($p['host'] ?? ''));
        $loop = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        if (!$p || $host === '' || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']) || (($p['path'] ?? '/') !== '/' && ($p['path'] ?? '') !== '')) {
            return [null, 'Bitte nur Schema und Host angeben, z. B. https://blog.example.de'];
        }
        if ($scheme !== 'https' && !($scheme === 'http' && $loop && $allowLoopbackHttp)) {
            return [null, 'Die Basis-URL muss mit https:// beginnen.'];
        }
        if (!$loop && !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $host)) {
            return [null, 'Ungültiger Hostname.'];
        }
        return [$scheme . '://' . $host . (isset($p['port']) ? ':' . (int) $p['port'] : ''), null];
    }

    /** @return array{0:?string,1:?string} */
    public static function timezone(string $v): array
    {
        return in_array($v, \DateTimeZone::listIdentifiers(), true) ? [$v, null] : [null, 'Unbekannte Zeitzone (z. B. Europe/Berlin).'];
    }

    /** @return array{0:?string,1:?string} */
    public static function title(string $v): array
    {
        $v = trim($v);
        return $v !== '' && mb_strlen($v) <= 80 && !preg_match('/[\x00-\x1F\x7F]/u', $v) ? [$v, null] : [null, 'Titel: 1 bis 80 Zeichen, keine Steuerzeichen.'];
    }

    /** @return array{0:?int,1:?string} */
    public static function intRange(string $v, int $min, int $max, string $label): array
    {
        return preg_match('/^\d{1,6}$/', trim($v)) && (int) $v >= $min && (int) $v <= $max ? [(int) $v, null] : [null, "$label: ganze Zahl von $min bis $max."];
    }

    /** @return array{0:?string,1:?string} Öffentlicher age-Empfängerschlüssel; private Schlüssel werden ausdrücklich abgewiesen */
    public static function ageRecipient(string $v): array
    {
        $v = trim($v);
        if (stripos($v, 'AGE-SECRET-KEY-') !== false) {
            return [null, 'Das ist ein PRIVATER Schlüssel. Er darf niemals auf den Server. Bitte nur den öffentlichen Schlüssel (age1…) eintragen.'];
        }
        return preg_match('/^age1[02-9ac-hj-np-z]{58}$/', $v) ? [$v, null] : [null, 'Ungültiger öffentlicher age-Schlüssel (Format age1… mit 62 Zeichen).'];
    }

    public static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && !preg_match('/^(169\.254\.|fe80:|fc|fd|::1|::ffff:(127|10|192\.168|169\.254)\.)/i', $ip);
    }

    /**
     * Öffentliche HTTPS-URL ohne interne Ziele (SSRF-Schutz, SEC-05). $resolver liefert die IPs eines Hostnamens.
     * @param ?callable(string):list<string> $resolver
     * @return array{0:?string,1:?string}
     */
    public static function publicHttpsUrl(string $v, ?callable $resolver = null): array
    {
        $p = parse_url(trim($v));
        $host = strtolower((string) ($p['host'] ?? ''));
        if (!$p || ($p['scheme'] ?? '') !== 'https' || $host === '' || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) {
            return [null, 'Nur https-URLs ohne Zugangsdaten in der URL.'];
        }
        if (isset($p['port']) && (int) $p['port'] !== 443) {
            return [null, 'Nur der Standardport 443 ist erlaubt.'];
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (($resolver ?? static fn(string $h) => gethostbynamel($h) ?: [])($host));
        if (in_array($host, ['localhost'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || !$ips) {
            return [null, 'Host nicht öffentlich auflösbar.'];
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return [null, 'Interne oder reservierte Adressen sind nicht erlaubt.'];
            }
        }
        return ['https://' . $host . ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : ''), null];
    }

    /** @return array{0:?string,1:?string} */
    public static function choice(string $v, array $allowed, string $label): array
    {
        return in_array($v, $allowed, true) ? [$v, null] : [null, "$label: ungültige Auswahl."];
    }

    /** @return array{0:?string,1:?string} z. B. gpt-5-mini, gemini-3-pro, Azure-Deploymentname */
    public static function model(string $v): array
    {
        return preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,79}$#', trim($v)) ? [trim($v), null] : [null, 'Modell: 1 bis 80 Zeichen (Buchstaben, Ziffern, . _ : / -).'];
    }

    /** Name eines Secrets in der EXTERNEN Laufzeit (z. B. GitHub-Actions-Secret); der Wert selbst wird nie gespeichert. */
    public static function secretRef(string $v): array
    {
        return preg_match('/^[A-Z][A-Z0-9_]{2,63}$/', trim($v)) ? [trim($v), null] : [null, 'Secret-Name in Großbuchstaben, z. B. OPENAI_API_KEY (nicht der Schlüssel selbst).'];
    }

    /** @return array{0:?list<string>,1:?string} Hostnamen aus Zeilen mit Domains oder https-URLs */
    public static function sourceHosts(string $v): array
    {
        $out = [];
        foreach (preg_split('/[\r\n,;]+/', $v) ?: [] as $line) {
            $line = strtolower(trim($line));
            if ($line === '') {
                continue;
            }
            $host = str_contains($line, '://') ? (string) parse_url($line, PHP_URL_HOST) : $line;
            if (str_contains($line, '://') && parse_url($line, PHP_URL_SCHEME) !== 'https') {
                return [null, 'Quellen nur als https-URL oder Domain.'];
            }
            if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $host)) {
                return [null, "Ungültige Quelle: $line"];
            }
            $out[$host] = true;
        }
        return $out ? [array_keys($out), null] : [null, 'Mindestens eine freigegebene Quelle angeben.'];
    }

    /** @return array{0:?list<string>,1:?string} */
    public static function toolNames(string $v): array
    {
        $names = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', $v) ?: []))));
        foreach ($names as $n) {
            if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/i', $n)) {
                return [null, "Ungültiger Werkzeugname: $n"];
            }
        }
        return $names ? [$names, null] : [null, 'Mindestens ein freigegebenes Werkzeug angeben (keine pauschale Freigabe).'];
    }

    /** @return array{0:?string,1:?string} */
    public static function time(string $v): array
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($v)) ? [trim($v), null] : [null, 'Uhrzeit im Format HH:MM.'];
    }

    /** @return array{0:?string,1:?string} Datenbankname/-benutzer */
    public static function identifier(string $v, string $label, int $max = 64): array
    {
        $v = trim($v);
        return preg_match('/^[A-Za-z0-9_.$@-]{1,' . $max . '}$/', $v) ? [$v, null] : [null, "$label: 1 bis $max Zeichen (Buchstaben, Ziffern, _ . $ @ -)."];
    }

    /** @return array{0:?string,1:?string} */
    public static function dbHost(string $v): array
    {
        $v = trim($v);
        $ok = filter_var($v, FILTER_VALIDATE_IP) || preg_match('/^(?=.{1,253}$)[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/', $v);
        return $ok ? [$v, null] : [null, 'Ungültiger Datenbank-Host.'];
    }
}
