<?php
declare(strict_types=1);
// Audit-Aufbewahrung. Aufruf: audit-prune.php [--apply --archive=<neue Datei>] [--days=N]
// Ohne --apply nur Trockenlauf. Frist: --days oder AUDIT_RETENTION_DAYS (mindestens 90). Ohne Frist wird nichts gelöscht.
// Gelöscht wird nur, was zuvor in die Archivdatei (JSON-Lines, SHA-256) geschrieben wurde. Das Archiv enthält keine Inhalte, gehört aber
// auf ein geschütztes, externes Ziel (nicht ins Webverzeichnis). Der Vorgang wird selbst im Audit protokolliert.
require __DIR__ . '/../vendor/autoload.php';
use BlogSite\Security\{AuditLog, AuditRetention};

BlogSite\Env::load(__DIR__ . '/../config');
$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) { $opt[$m[1]] = $m[2] ?? true; } else { fwrite(STDERR, "Unbekanntes Argument\n"); exit(2); }
}
$days = AuditRetention::days(isset($opt['days']) ? (string) $opt['days'] : BlogSite\Env::get('AUDIT_RETENTION_DAYS'));
if ($days === null) { echo "Keine gültige Frist (mindestens " . AuditRetention::MIN_DAYS . " Tage, --days oder AUDIT_RETENTION_DAYS). Nichts gelöscht.\n"; exit(0); }
$pdo = BlogSite\Db::pdo();
$ret = new AuditRetention($pdo);
$cutoff = $ret->cutoff(new DateTimeImmutable('now', new DateTimeZone('UTC')), $days);
$e = $ret->expired($cutoff);
echo "Frist {$days} Tage, Stichtag {$cutoff} UTC: {$e['count']} Ereignis(se) betroffen" . ($e['oldest'] ? ", ältestes {$e['oldest']}" : '') . ".\n";
if (empty($opt['apply'])) { echo "Trockenlauf. Zum Löschen: --apply --archive=<neue Datei>\n"; exit(0); }
if ($e['count'] === 0) { echo "Nichts zu tun.\n"; exit(0); }
if (empty($opt['archive']) || !is_string($opt['archive'])) { fwrite(STDERR, "--apply braucht --archive=<neue Datei> (Sicherung vor dem Löschen).\n"); exit(2); }
$real = realpath(dirname($opt['archive']));
if ($real === false || str_starts_with($real, realpath(__DIR__ . '/../public') ?: "\0")) { fwrite(STDERR, "Archivziel muss existieren und darf nicht im Webverzeichnis liegen.\n"); exit(2); }
$a = $ret->archive((int) $e['max_id'], $cutoff, $opt['archive']);
if ($a['rows'] !== $e['count']) { fwrite(STDERR, "Archiv unvollständig, nichts gelöscht.\n"); exit(1); }
file_put_contents($opt['archive'] . '.sha256', $a['sha256'] . '  ' . basename($opt['archive']) . "\n");
$n = $ret->prune((int) $e['max_id'], $cutoff);
(new AuditLog($pdo))->log('audit.prune', 'success', null, null, "deleted={$n} days={$days}");
echo "Archiviert: {$a['rows']} Zeilen (SHA-256 {$a['sha256']}). Gelöscht: {$n}.\n";
