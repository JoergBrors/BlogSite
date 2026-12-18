<?php
declare(strict_types=1);

namespace BlogSite\Setup;

use PDO;

/** Wiederholbare Migrationen: bereits angewendete Dateien werden übersprungen. */
final class Migrator
{
    /** @return list<string> neu angewendete Dateien */
    public static function run(PDO $pdo, string $dir): array
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(190) PRIMARY KEY, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
        $done = $pdo->query('SELECT name FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        $files = glob($dir . '/*.sql') ?: [];
        sort($files);
        $applied = [];
        foreach ($files as $f) {
            $name = basename($f);
            if (in_array($name, $done, true)) {
                continue;
            }
            $pdo->exec((string) file_get_contents($f)); // DDL committet implizit; Dateien sind idempotent (IF NOT EXISTS)
            $pdo->prepare('INSERT INTO schema_migrations (name) VALUES (?)')->execute([$name]);
            $applied[] = $name;
        }
        return $applied;
    }
}
