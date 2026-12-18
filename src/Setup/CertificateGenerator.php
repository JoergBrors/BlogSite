<?php
declare(strict_types=1);

namespace BlogSite\Setup;

/** Selbstsigniertes Entra-Client-Zertifikat (RSA 3072, SHA-256, 12 Monate; vorgeschlagene Standards). Nicht als TLS-Zertifikat. */
final class CertificateGenerator
{
    /**
     * @return array{certPem:string,keyPem:string,der:string,thumbprintSha1:string,thumbprintSha256:string,serial:string,validTo:int}
     */
    public function generate(string $commonName, int $days = 365, int $bits = 3072, ?string $opensslConf = null): array
    {
        $cfg = ['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256'];
        if ($opensslConf !== null && is_file($opensslConf)) {
            $cfg['config'] = $opensslConf;
        }
        $key = openssl_pkey_new($cfg);
        $csr = $key ? openssl_csr_new(['commonName' => $commonName], $key, $cfg) : false;
        $x509 = $csr ? openssl_csr_sign($csr, null, $key, $days, $cfg, random_int(1, PHP_INT_MAX >> 1)) : false;
        if (!$key || !$x509 || !openssl_x509_export($x509, $certPem) || !openssl_pkey_export($key, $keyPem, null, $cfg)) {
            throw new \RuntimeException('Zertifikat konnte nicht erzeugt werden (OpenSSL-Konfiguration prüfen).');
        }
        $der = (string) base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $certPem), true);
        $info = openssl_x509_parse($certPem);
        return [
            'certPem' => $certPem,
            'keyPem' => $keyPem,
            'der' => $der,
            'thumbprintSha1' => strtoupper(sha1($der)),
            'thumbprintSha256' => strtoupper(hash('sha256', $der)),
            'serial' => (string) ($info['serialNumberHex'] ?? ''),
            'validTo' => (int) ($info['validTo_time_t'] ?? 0),
        ];
    }

    /**
     * Schreibt den privaten Schlüssel mit 0600 außerhalb des Webroots; öffentliche Teile separat.
     * Der private Schlüssel wird nie zum Download angeboten.
     */
    public function store(array $cert, string $dir, string $webroot, string $basename = 'blogsite-entra'): void
    {
        if (Paths::isInside($dir, $webroot)) {
            throw new \RuntimeException('Zertifikatsverzeichnis darf nicht im Webroot liegen.');
        }
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        ConfigGuard::ensure(dirname($dir));
        file_put_contents("$dir/$basename.key", $cert['keyPem'], LOCK_EX);
        @chmod("$dir/$basename.key", 0600);
        file_put_contents("$dir/$basename.crt", $cert['certPem'], LOCK_EX);
        file_put_contents("$dir/$basename.cer", $cert['der'], LOCK_EX);
    }
}
