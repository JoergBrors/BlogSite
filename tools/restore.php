<?php
declare(strict_types=1);
// Stellt ein Backup (tools/backup.php) in eine LEERE Datenbank wieder her. Aufruf: php tools/restore.php <Datei> [--prefix=rt_]
// Sicherheitsregeln: Prüfsumme wird vor dem ersten Schreibzugriff geprüft; bestehende Tabellen werden nie überschrieben;
// nach der Wiederherstellung sind alle Agenten DEAKTIVIERT – erst nach Abgleich der externen Läufe wieder aktivieren (ADR-INFRA-005).
// --prefix dient nur Übungen/Tests (Wiederherstellung neben den Livetabellen); für einen echten Restore entfällt er.
require __DIR__ . '/../vendor/autoload.php';

use BlogSite\{Db, Env};

Env::load(__DIR__ . '/../config');
$file = $argv[1] ?? '';
$prefix = '';
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--prefix=([a-z0-9_]{1,20})$/', $a, $m)) {
        $prefix = $m[1];
    }
}
if (!is_file($file)) {
    fwrite(STDERR, "Datei nicht gefunden.\n");
    exit(2);
}
// 1) Integrität prüfen, bevor etwas geschrieben wird
$lines = file($file, FILE_IGNORE_NEW_LINES);
$end = json_decode((string) array_pop($lines), true);
if (!is_array($end) || ($end['t'] ?? '') !== 'end') {
    fwrite(STDERR, "Backup unvollständig (Endmarke fehlt).\n");
    exit(3);
}
$ctx = hash_init('sha256');
foreach ($lines as $l) {
    hash_update($ctx, $l . "\n");
}
if (!hash_equals($end['sha256'], hash_final($ctx))) {
    fwrite(STDERR, "Prüfsumme stimmt nicht – Backup beschädigt oder verändert.\n");
    exit(3);
}
$pdo = Db::pdo();
$names = [];
foreach ($lines as $l) {
    $r = json_decode($l, true);
    if (($r['t'] ?? '') === 'create') {
        $names[] = $r['table'];
    }
}
// 2) Ziel muss leer sein
foreach ($names as $t) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $st->execute([$prefix . $t]);
    if ((int) $st->fetchColumn() > 0) {
        fwrite(STDERR, "Zieltabelle {$prefix}{$t} existiert bereits – Abbruch ohne Änderung.\n");
        exit(4);
    }
}
$rename = static function (string $sql) use ($prefix, $names): string {
    if ($prefix === '') {
        return $sql;
    }
    foreach ($names as $t) {
        $sql = str_replace("`{$t}`", "`{$prefix}{$t}`", $sql);
    }
    return (string) preg_replace('/CONSTRAINT `([^`]+)`/', 'CONSTRAINT `' . $prefix . '$1`', $sql);
};
// 3) Wiederherstellen
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$counts = [];
try {
    foreach ($lines as $l) {
        $r = json_decode($l, true);
        if ($r['t'] === 'create') {
            $pdo->exec($rename($r['sql']));
        } elseif ($r['t'] === 'rows') {
            $cols = implode(',', array_map(static fn($c) => "`{$c}`", $r['cols']));
            $ph = implode(',', array_fill(0, count($r['cols']), '?'));
            $ins = $pdo->prepare("INSERT INTO `{$prefix}{$r['table']}` ({$cols}) VALUES ({$ph})");
            foreach ($r['rows'] as $row) {
                $ins->execute(array_map(static fn($h) => $h === null ? null : (string) hex2bin($h), $row));
                $counts[$r['table']] = ($counts[$r['table']] ?? 0) + 1;
            }
        }
    }
} finally {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
}
foreach ($end['tables'] as $t => $n) {
    if (($counts[$t] ?? 0) !== $n) {
        fwrite(STDERR, "Zeilenzahl von {$t} weicht ab ({$counts[$t]} statt {$n}).\n");
        exit(5);
    }
}
// 4) Externe Läufe erst abgleichen, dann Agenten wieder aktivieren
if (isset($counts['agents']) || in_array('agents', $names, true)) {
    $pdo->exec("UPDATE `{$prefix}agents` SET enabled = 0");
}
echo json_encode(['restored' => $counts, 'agents_disabled' => true]) . "\n";
