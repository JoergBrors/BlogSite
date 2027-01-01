<?php
declare(strict_types=1);

namespace BlogSite\Setup;

use PDO;

/** Wiederholbare Migrationen: bereits angewendete Dateien werden übersprungen. */
final class Migrator
{
    /** Automatisch beim Seitenaufruf: nur wenn etwas aussteht, serialisiert per DB-Sperre (mehrere Anfragen gleichzeitig). @return list<string> */
    public static function runIfPending(PDO $pdo, string $dir): array
    {
        $files = glob($dir . '/*.sql') ?: [];
        try {
            $done = $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
        } catch (\PDOException) {
            $done = -1; // Tabelle fehlt
        }
        if ((int) $done >= count($files)) {
            return [];
        }
        if (!(int) $pdo->query("SELECT GET_LOCK('blogsite_migrate', 20)")->fetchColumn()) {
            return [];
        }
        try {
            return self::run($pdo, $dir);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('blogsite_migrate')");
        }
    }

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
            $pdo->exec((string) file_get_contents($f)); // DDL committet implizit. Garantiert ist nur die Vorwärts-Reihenfolge über schema_migrations; ältere Dateien (014/028/029/051/052) sind NICHT idempotent, ab 063 gilt IF NOT EXISTS (F-16)
            $pdo->prepare('INSERT INTO schema_migrations (name) VALUES (?)')->execute([$name]);
            $applied[] = $name;
        }
        return $applied;
    }
}
