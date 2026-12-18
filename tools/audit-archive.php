<?php
declare(strict_types=1);
// Audit-Archive prüfen und aufbewahren. Aufruf:
//   audit-archive.php verify <Datei>
//   audit-archive.php list <Verzeichnis> [--days=N]
//   audit-archive.php purge <Verzeichnis> [--days=N] [--apply]
// Frist: --days oder AUDIT_ARCHIVE_RETENTION_DAYS (mindestens 365, gerechnet ab dem neuesten Ereignis im Archiv). Ohne Frist wird nie gelöscht.
// purge ist standardmäßig ein Trockenlauf und löscht nur vollständig geprüfte Archive. Beschädigte Archive bleiben liegen.
require __DIR__ . '/../vendor/autoload.php';
use BlogSite\Security\{AuditArchive, AuditLog};

BlogSite\Env::load(__DIR__ . '/../config');
$cmd = $argv[1] ?? '';
$target = $argv[2] ?? '';
$opt = [];
foreach (array_slice($argv, 3) as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) { $opt[$m[1]] = $m[2] ?? true; } else { fwrite(STDERR, "Unbekanntes Argument\n"); exit(2); }
}
if (!in_array($cmd, ['verify', 'list', 'purge'], true) || $target === '') { fwrite(STDERR, "Aufruf: verify <Datei> | list <Verzeichnis> | purge <Verzeichnis> [--apply]\n"); exit(2); }
if ($cmd === 'verify') {
    $r = AuditArchive::verify($target);
    echo $r['ok'] ? "OK: {$r['rows']} Zeilen, {$r['oldest']} bis {$r['newest']}\n" : "FEHLER: {$r['error']}\n";
    exit($r['ok'] ? 0 : 1);
}
if (!is_dir($target)) { fwrite(STDERR, "Verzeichnis nicht gefunden\n"); exit(2); }
$days = AuditArchive::days(isset($opt['days']) ? (string) $opt['days'] : BlogSite\Env::get('AUDIT_ARCHIVE_RETENTION_DAYS'));
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$bad = 0;
foreach (AuditArchive::scan($target, $now, $days) as $a) {
    $s = $a['status'];
    echo ($s['ok'] ? ($a['expired'] ? 'ABGELAUFEN ' : 'ok         ') : 'DEFEKT     ') . $a['file'] . ($s['ok'] ? " ({$s['rows']} Zeilen, bis {$s['newest']})" : ' – ' . $s['error']) . "\n";
    $bad += $s['ok'] ? 0 : 1;
}
if ($cmd === 'purge') {
    if ($days === null) { echo "Keine gültige Frist (mindestens " . AuditArchive::MIN_DAYS . " Tage). Nichts gelöscht.\n"; exit($bad ? 1 : 0); }
    if (empty($opt['apply'])) { echo "Trockenlauf. Zum Löschen: --apply\n"; exit($bad ? 1 : 0); }
    $gone = AuditArchive::purge($target, $now, $days);
    echo 'Gelöscht: ' . count($gone) . " Archiv(e).\n";
    if ($gone) { (new AuditLog(BlogSite\Db::pdo()))->log('audit.archive_purge', 'success', null, null, 'deleted=' . count($gone) . " days={$days}"); }
}
exit($bad ? 1 : 0);
