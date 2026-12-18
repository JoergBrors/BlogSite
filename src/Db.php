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

    public static function set(PDO $pdo): void
    {
        self::$pdo = $pdo;
    }
}
