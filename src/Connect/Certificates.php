<?php
declare(strict_types=1);

namespace BlogSite\Connect;

/** Profilprüfung für Verbindungszertifikate (ADR-CONNECT-002/006): EC P-256, Gültigkeit höchstens 400 Tage. Nur öffentliche Daten. */
final class Certificates
{
    public const MAX_DAYS = 400;

    /** @return array{pem:string,fingerprint:string,notAfter:int,publicPem:string}|null null = ungültig (kein Grund nach außen) */
    public static function inspect(string $pem, ?int $now = null): ?array
    {
        $now ??= time();
        if (strlen($pem) > 8000 || str_contains($pem, 'PRIVATE KEY') || !str_contains($pem, 'BEGIN CERTIFICATE')) {
            return null;
        }
        $info = @openssl_x509_parse($pem);
        $res = @openssl_x509_read($pem);
        if ($info === false || $res === false || !@openssl_x509_export($res, $clean)) {
            return null;
        }
        $pub = openssl_pkey_get_public($res);
        $d = $pub !== false ? openssl_pkey_get_details($pub) : false;
        if (!is_array($d) || ($d['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($d['ec']['curve_name'] ?? '') !== 'prime256v1') {
            return null;
        }
        $from = (int) ($info['validFrom_time_t'] ?? 0);
        $to = (int) ($info['validTo_time_t'] ?? 0);
        if ($from > $now + 300 || $to <= $now || ($to - $from) > (self::MAX_DAYS + 1) * 86400) {
            return null;
        }
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $clean), true);
        if ($der === false) {
            return null;
        }
        return ['pem' => $clean, 'fingerprint' => hash('sha256', $der), 'notAfter' => $to, 'publicPem' => $d['key']];
    }
}
