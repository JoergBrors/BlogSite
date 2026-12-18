<?php
declare(strict_types=1);
// Erzeugt ein Zertifikat für die Mail-App (Entra, Zertifikat statt Secret). Aufruf: make-mail-cert.php --out=<Ordner> [--days=365] [--name=blogsite-mail]
// Ausgabe: <name>.key (PRIVAT, nur auf den Server in config/certs, nie hochladen nach Entra/Git), <name>.crt (PEM, zum Einspielen auf den Server)
// und <name>.cer (ÖFFENTLICH, in Entra hochladen). Der Ordner darf nicht im Repository liegen.
require __DIR__ . '/../vendor/autoload.php';
use BlogSite\Setup\CertificateGenerator;

$out = null; $days = 365; $name = 'blogsite-mail';
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--out=(.+)$/', $a, $m)) { $out = $m[1]; }
    elseif (preg_match('/^--days=(\d{2,4})$/', $a, $m) && (int) $m[1] >= 30 && (int) $m[1] <= 730) { $days = (int) $m[1]; }
    elseif (preg_match('/^--name=([a-z0-9-]{3,40})$/', $a, $m)) { $name = $m[1]; }
    else { fwrite(STDERR, "Unbekanntes Argument\n"); exit(2); }
}
if ($out === null) { fwrite(STDERR, "Aufruf: make-mail-cert.php --out=<Ordner> [--days=365] [--name=blogsite-mail]\n"); exit(2); }
foreach (['key', 'crt', 'cer'] as $e) {
    if (file_exists("$out/$name.$e")) { fwrite(STDERR, "$out/$name.$e existiert bereits – nichts überschrieben.\n"); exit(1); }
}
$repo = realpath(dirname(__DIR__));
@mkdir($out, 0700, true);
if (str_starts_with((string) realpath($out), (string) $repo . DIRECTORY_SEPARATOR) && !str_contains(str_replace('\\', '/', (string) realpath($out)), '/out/')) {
    fwrite(STDERR, "Zielordner liegt im Repository (nur out/ ist ignoriert) – bitte einen Ordner außerhalb wählen.\n"); exit(1);
}
$g = new CertificateGenerator();
$c = $g->generate('BlogSite Mail ' . gmdate('Y-m-d'), $days, 3072, getenv('OPENSSL_CONF') ?: null);
$g->store($c, $out, '/nonexistent-webroot', $name);
echo "Zertifikat erzeugt in $out\n  $name.cer  = ÖFFENTLICH → in Entra hochladen\n  $name.crt + $name.key = auf den Server nach config/certs/ (der Schlüssel bleibt geheim)\n";
echo "SHA-1-Fingerabdruck: {$c['thumbprintSha1']}\nGültig bis: " . gmdate('Y-m-d', $c['validTo']) . " (UTC)\n";
