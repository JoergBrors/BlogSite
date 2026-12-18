<?php
declare(strict_types=1);
// Erzeugt ein NEUES Zertifikat neben dem aktiven (überschreibt nie etwas). Aufruf: rotate-cert.php <entra|mail> [--days=365]
// Danach: .cer in Entra zusätzlich hochladen, Pfade in config/.env.local umstellen, testen, altes Zertifikat in Entra entfernen.
// Ablauf und Rückfall: docs/SECRET-ROTATION.md. Der private Schlüssel wird nie ausgegeben.
require __DIR__ . '/../vendor/autoload.php';
use BlogSite\Setup\{CertificateGenerator, Paths};

BlogSite\Env::load(__DIR__ . '/../config');
$which = $argv[1] ?? '';
if (!in_array($which, ['entra', 'mail'], true)) { fwrite(STDERR, "Aufruf: rotate-cert.php <entra|mail> [--days=365]\n"); exit(2); }
$days = 365;
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--days=(\d{2,4})$/', $a, $m) && (int) $m[1] >= 30 && (int) $m[1] <= 730) { $days = (int) $m[1]; } else { fwrite(STDERR, "Unbekanntes Argument\n"); exit(2); }
}
$cur = BlogSite\Env::get(strtoupper($which) . '_CERT_PATH');
$dir = $cur && is_file($cur) ? dirname($cur) : (string) BlogSite\Env::get('CERT_DIR', dirname(__DIR__) . '/config/certs');
$base = 'blogsite-' . $which . '-' . gmdate('Ymd');
foreach (['key', 'crt', 'cer'] as $ext) {
    if (file_exists("$dir/$base.$ext")) { fwrite(STDERR, "Es existiert bereits ein Zertifikat mit dem Namen $base – nichts überschrieben.\n"); exit(1); }
}
$cfg = getenv('OPENSSL_CONF') ?: null;
$g = new CertificateGenerator();
$c = $g->generate('BlogSite ' . ucfirst($which) . ' ' . gmdate('Y-m-d'), $days, 3072, $cfg ?: null);
$g->store($c, $dir, dirname(__DIR__) . '/public', $base);
echo "Neues Zertifikat: $dir/$base.(crt|cer|key)\nSHA-1-Fingerabdruck: {$c['thumbprintSha1']}\nGültig bis: " . gmdate('Y-m-d', $c['validTo']) . "\n";
echo "Nächste Schritte: $dir/$base.cer in Entra hochladen (neben dem alten), Pfade in config/.env.local umstellen, testen, altes entfernen.\n";
