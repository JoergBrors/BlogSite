<?php
declare(strict_types=1);
// Wendet migrations/*.sql der Reihe nach an (Dev-Werkzeug; Produktion nur mit ausdrücklicher Freigabe).
require __DIR__ . '/../vendor/autoload.php';
BlogSite\Env::load(__DIR__ . '/../config');
$pdo = BlogSite\Db::pdo();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(190) PRIMARY KEY, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$done = $pdo->query('SELECT name FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$files = glob(__DIR__ . '/../migrations/*.sql');
sort($files);
foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $done, true)) { echo "skip  $name\n"; continue; }
    $pdo->exec((string) file_get_contents($file));
    $pdo->prepare('INSERT INTO schema_migrations (name) VALUES (?)')->execute([$name]);
    echo "apply $name\n";
}
