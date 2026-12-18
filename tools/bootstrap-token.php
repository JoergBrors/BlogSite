<?php
declare(strict_types=1);
// Erzeugt den einmaligen Bootstrap-Token. Der Klartext wird nur hier ausgegeben, in der Datei steht nur der Hash.
//   php tools/bootstrap-token.php                       -> schreibt config/bootstrap.json (Server mit Shell-Zugang)
//   php tools/bootstrap-token.php --out=<Datei> [--minutes=60]
//       -> schreibt die Datei an einen frei gewählten Ort (z. B. lokal erzeugen und per SFTP als config/bootstrap.json hochladen,
//          wenn der Hoster keinen Shell-Zugang bietet). Gültig 5 bis 240 Minuten ab JETZT (Uhr beider Rechner sollte stimmen).
require __DIR__ . '/../vendor/autoload.php';
$out = __DIR__ . '/../config/bootstrap.json'; $minutes = 60;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--out=')) { $out = substr($a, 6); }
    elseif (str_starts_with($a, '--minutes=')) { $minutes = max(5, min(240, (int) substr($a, 10))); }
    else { fwrite(STDERR, "Unbekannte Option: $a\n"); exit(2); }
}
if (is_file($out) && $out !== __DIR__ . '/../config/bootstrap.json') { fwrite(STDERR, "Zieldatei existiert bereits, wird nicht überschrieben: $out\n"); exit(1); }
$token = (new BlogSite\Setup\BootstrapToken($out))->issue($minutes * 60);
echo "Bootstrap-Token (einmalig, $minutes Minuten gültig):\n$token\n";
if ($out !== __DIR__ . '/../config/bootstrap.json') { echo "\nDatei: $out\nPer SFTP als config/bootstrap.json in den Webspace laden; danach lokal löschen.\n"; }
