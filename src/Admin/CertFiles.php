<?php
declare(strict_types=1);

namespace BlogSite\Admin;

/** Zugriff auf ÖFFENTLICHE Zertifikate für den Download. Der private Schlüssel wird nie gelesen oder ausgegeben. */
final class CertFiles
{
    /** Relative Pfade gelten ab dem Projektordner (Webspace-Hauptordner). */
    public static function absolute(string $path, string $root): string
    {
        return preg_match('#^([A-Za-z]:)?[\\\\/]#', $path) === 1 ? $path : rtrim($root, '/\\') . '/' . $path;
    }

    /** @return array{der:string,sha1:string,validTo:int,subject:string}|null null = fehlt, ist kein Zertifikat oder enthält Schlüsselmaterial */
    public static function publicInfo(string $path): ?array
    {
        if ($path === '' || !is_file($path) || filesize($path) > 20000) {
            return null;
        }
        $raw = (string) file_get_contents($path);
        if (str_contains($raw, 'PRIVATE KEY')) {
            return null; // Datei mit Schlüssel wird nie ausgeliefert
        }
        $pem = str_contains($raw, 'BEGIN CERTIFICATE') ? $raw : "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($raw), 64, "\n") . "-----END CERTIFICATE-----\n";
        $info = @openssl_x509_parse($pem);
        if ($info === false || !@openssl_x509_export($pem, $out)) {
            return null;
        }
        $der = (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $out), true);
        return ['der' => $der, 'sha1' => strtoupper(sha1($der)), 'validTo' => (int) ($info['validTo_time_t'] ?? 0), 'subject' => (string) ($info['name'] ?? '')];
    }
}
