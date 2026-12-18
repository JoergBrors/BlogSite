<?php
declare(strict_types=1);

namespace BlogSite;

/** Liest Konfiguration aus config/.env.local bzw. config/.env (außerhalb des Webroots). */
final class Env
{
    /** @var array<string,string> */
    private static array $values = [];

    public static function load(string $configDir): void
    {
        foreach (['.env', '.env.local'] as $file) {
            $path = $configDir . DIRECTORY_SEPARATOR . $file;
            if (!is_file($path)) {
                continue;
            }
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if ($line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                self::$values[trim($k)] = trim($v);
            }
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return getenv($key) !== false ? (string) getenv($key) : (self::$values[$key] ?? $default);
    }
}
