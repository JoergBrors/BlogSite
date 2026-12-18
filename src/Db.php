<?php
declare(strict_types=1);

namespace BlogSite;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        $opts = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        $ca = (string) Env::get('DB_SSL_CA', '');
        if ($ca !== '') {
            $opts[PDO::MYSQL_ATTR_SSL_CA] = $ca;
        }
        return self::$pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', Env::get('DB_HOST', '127.0.0.1'), (int) Env::get('DB_PORT', '3306'), Env::get('DB_NAME', '')),
            Env::get('DB_USER', ''),
            Env::get('DB_PASS', ''),
            $opts
        );
    }

    /**
     * Verbindungstest mit vorgeschlagenen Zugangsdaten (Admin-Einstellungen). Wirft nur eine allgemeine Meldung, nie Zugangsdaten.
     * @param array<string,string> $c Schlüssel DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, DB_SSL_CA
     * @throws \RuntimeException
     */
    public static function test(array $c): void
    {
        $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_EMULATE_PREPARES => false];
        if (($c['DB_SSL_CA'] ?? '') !== '') {
            $opts[PDO::MYSQL_ATTR_SSL_CA] = $c['DB_SSL_CA'];
        }
        try {
            $p = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['DB_HOST'] ?? '', (int) ($c['DB_PORT'] ?? 3306), $c['DB_NAME'] ?? ''), $c['DB_USER'] ?? '', $c['DB_PASS'] ?? '', $opts);
            $p->query('SELECT 1 FROM schema_migrations LIMIT 1');
        } catch (\Throwable $e) {
            throw new \RuntimeException('Verbindung mit den neuen Datenbank-Zugangsdaten fehlgeschlagen (Code ' . ($e instanceof \PDOException ? (string) ($e->errorInfo[1] ?? $e->getCode()) : 'x') . ').');
        }
    }

    public static function set(PDO $pdo): void
    {
        self::$pdo = $pdo;
    }
}
