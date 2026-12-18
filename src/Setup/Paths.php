<?php
declare(strict_types=1);

namespace BlogSite\Setup;

final class Paths
{
    /** Löst einen Pfad auch dann kanonisch auf, wenn er (noch) nicht existiert: tiefster existierender Vorfahre + Rest. */
    public static function resolve(string $path): string
    {
        $p = self::normalize(str_replace('\\', '/', $path));
        $rest = [];
        while ($p !== '' && ($real = realpath($p)) === false) {
            $parent = dirname($p);
            if ($parent === $p) {
                break;
            }
            array_unshift($rest, basename($p));
            $p = $parent;
        }
        $base = isset($real) && $real !== false ? str_replace('\\', '/', $real) : $p;
        return rtrim($base . ($rest ? '/' . implode('/', $rest) : ''), '/');
    }

    /** Lexikalische Normalisierung: '.' entfernen, '..' löst das Vorgängersegment auf (kein Verlassen der Wurzel). */
    private static function normalize(string $p): string
    {
        $prefix = '';
        if (preg_match('#^([A-Za-z]:)?/#', $p, $m)) {
            $prefix = $m[0];
            $p = substr($p, strlen($prefix));
        }
        $out = [];
        foreach (explode('/', $p) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $seg;
        }
        return $prefix . implode('/', $out);
    }

    public static function isInside(string $path, string $root): bool
    {
        $a = strtolower(self::resolve($path)) . '/';
        $b = strtolower(self::resolve($root)) . '/';
        return str_starts_with($a, $b);
    }
}
