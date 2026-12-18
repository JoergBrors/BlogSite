<?php
declare(strict_types=1);
// Portables Datenbank-Backup (JSON-Lines, binärsicher, mit Prüfsumme). Aufruf: php tools/backup.php <Zieldatei>
// Enthält öffentliche Artikel, age-Chiffrate, Jobzustände und Audit – keine privaten Klartexte, keine Schlüssel, keine Sitzungen, keine .env.
// Die Konfiguration (config/.env, Zertifikate) wird getrennt und verschlüsselt gesichert. Die age-Schlüsseldatei der Autoren bleibt offline.
require __DIR__ . '/../vendor/autoload.php';

use BlogSite\{Db, Env};

Env::load(__DIR__ . '/../config');
$out = $argv[1] ?? '';
if ($out === '' || file_exists($out)) {
    fwrite(STDERR, "Zieldatei angeben; sie darf nicht existieren.\n");
    exit(2);
}
const SKIP = ['rate_limits'];      // flüchtig
$pdo = Db::pdo();
$fh = fopen($out, 'xb');
$ctx = hash_init('sha256');
$write = static function (array $rec) use ($fh, $ctx): void {
    $line = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    hash_update($ctx, $line);
    fwrite($fh, $line);
};
$tables = array_values(array_diff($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), SKIP));
// Reihenfolge: Eltern vor Kindern (Fremdschlüssel)
$deps = [];
foreach ($tables as $t) {
    $st = $pdo->prepare('SELECT DISTINCT REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL');
    $st->execute([$t]);
    $deps[$t] = array_values(array_intersect($st->fetchAll(PDO::FETCH_COLUMN), $tables));
}
$order = [];
$visit = function (string $t) use (&$visit, &$order, $deps): void {
    if (isset($order[$t])) {
        return;
    }
    $order[$t] = true;
    foreach ($deps[$t] as $d) {
        $visit($d);
    }
    unset($order[$t]);
    $order[$t] = true;
};
foreach ($tables as $t) {
    $visit($t);
}
$counts = [];
$write(['t' => 'header', 'format' => 'blogsite-backup-1', 'at' => gmdate('c')]);
foreach (array_keys($order) as $t) {
    $create = $pdo->query("SHOW CREATE TABLE `{$t}`")->fetch(PDO::FETCH_NUM)[1];
    $write(['t' => 'create', 'table' => $t, 'sql' => $create]);
    $st = $pdo->query("SELECT * FROM `{$t}`", PDO::FETCH_NUM);
    $cols = null;
    $batch = [];
    $n = 0;
    $flush = static function () use (&$batch, $write, $t, &$cols): void {
        if ($batch) {
            $write(['t' => 'rows', 'table' => $t, 'cols' => $cols, 'rows' => $batch]);
            $batch = [];
        }
    };
    if ($cols === null) {
        $cols = [];
        for ($i = 0; $i < $st->columnCount(); $i++) {
            $cols[] = $st->getColumnMeta($i)['name'];
        }
    }
    $size = 0;
    foreach ($st as $row) {
        $enc = array_map(static fn($v) => $v === null ? null : bin2hex((string) $v), $row);
        $size += array_sum(array_map(static fn($v) => $v === null ? 1 : strlen($v), $enc));
        $batch[] = $enc;
        $n++;
        if ($size > 2_000_000 || count($batch) >= 200) {
            $flush();
            $size = 0;
        }
    }
    $flush();
    $counts[$t] = $n;
}
$digest = hash_final($ctx);
fwrite($fh, json_encode(['t' => 'end', 'sha256' => $digest, 'tables' => $counts]) . "\n");
fclose($fh);
echo json_encode(['file' => $out, 'tables' => $counts, 'sha256' => $digest]) . "\n";
