<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Link-Richtlinie (ADR-CATALOG-015): eine Prüfregel für Server-Annahme (op document) und isolierten Engineering-Replay; am Agent spiegelt
 * agent/src/catalog/deeplink.mjs (policyCheck) dieselbe Regel: nur https ohne Zugangsdaten, Host exakt, Pfad als Präfix (leere Liste = alle Pfade).
 */
final class LinkPolicy
{
    /** Spiegel von MEDIA_EXTENSIONS in agent/src/catalog/deeplink.mjs (Paritätstest): nie abgerufen, Ausschluss vor dem HTTP-Abruf. */
    public const MEDIA_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'bmp', 'tif', 'tiff', 'avif', 'heic', 'mp3', 'wav', 'ogg', 'mp4', 'webm', 'mov', 'avi', 'mkv', 'zip', 'gz', 'tar', '7z', 'rar', 'exe', 'msi', 'dmg', 'css', 'js', 'map', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];

    /** @param mixed $lp @return string|null Fehlercode (host_not_allowed, path_not_allowed, invalid) oder null, wenn erlaubt */
    public static function check(mixed $lp, string $url): ?string
    {
        $u = parse_url($url);
        if (!is_array($u) || ($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['pass']) || !isset($u['host'])) {
            return 'invalid';
        }
        if (!is_array($lp) || empty($lp['enabled']) || !in_array(strtolower((string) $u['host']), (array) ($lp['hosts'] ?? []), true)) {
            return 'host_not_allowed';
        }
        $path = (string) ($u['path'] ?? '/');
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext !== '' && in_array($ext, self::MEDIA_EXTENSIONS, true)) {
            return 'media_excluded';
        }
        if ($ext === 'pdf' && !in_array('pdf', (array) ($lp['types'] ?? []), true)) {
            return 'type_not_allowed';
        }
        foreach ((array) ($lp['exclude'] ?? []) as $x) { // Ausschlüsse gewinnen immer (ADR-CATALOG-031)
            if (str_starts_with($path, (string) $x)) {
                return 'excluded';
            }
        }
        $lower = strtolower($path);
        foreach ((array) ($lp['excludePatterns'] ?? []) as $x) { // Textbausteine im Pfad (z. B. andere Rennklassen)
            if ($x !== '' && str_contains($lower, (string) $x)) {
                return 'excluded_pattern';
            }
        }
        $prefixes = (array) ($lp['paths'] ?? []);
        $exact = (array) ($lp['exactPaths'] ?? []);
        if ($prefixes === [] && $exact === []) {
            return null;
        }
        foreach ($exact as $e) {
            if (rtrim($path, '/') === rtrim((string) $e, '/')) {
                return null;
            }
        }
        foreach ($prefixes as $p) {
            if (str_starts_with($path, (string) $p)) {
                return null;
            }
        }
        return 'path_not_allowed';
    }
}
