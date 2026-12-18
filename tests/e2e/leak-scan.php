<?php
// Lecktest (SEC-T04/05/14/USG-008): sucht einen synthetischen Klartext-Marker in allen DB-Tabellen (Dump-Äquivalent) und in Dateien des Webspace-Teils.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$marker = $argv[1] ?? '';
if (strlen($marker) < 8) { fwrite(STDERR, "Marker zu kurz\n"); exit(2); }
$root = dirname(__DIR__, 2);
$hits = [];
$pdo = BlogSite\Db::pdo();
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $st = $pdo->query("SELECT * FROM `{$t}`");
    while ($row = $st->fetch(PDO::FETCH_NUM)) {
        foreach ($row as $cell) {
            if (is_string($cell) && (str_contains($cell, $marker) || str_contains($cell, base64_encode($marker)))) { $hits[] = "db:{$t}"; break 2; }
        }
    }
}
foreach (['public', 'config', 'templates', 'src', 'migrations'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && $f->getSize() < 20_000_000 && str_contains((string) file_get_contents($f->getPathname()), $marker)) { $hits[] = 'file:' . substr($f->getPathname(), strlen($root) + 1); }
    }
}
foreach ([ini_get('error_log'), sys_get_temp_dir()] as $loc) {
    if ($loc && is_file($loc) && str_contains((string) file_get_contents($loc), $marker)) { $hits[] = 'log:' . basename($loc); }
}
echo json_encode(['hits' => array_values(array_unique($hits))]);
