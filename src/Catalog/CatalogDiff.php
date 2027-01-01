<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Semantischer Vergleich zweier Catalog-Definitionen (ACE-02): Feldpfade, Vorher/Nachher, Bereich und Sicherheitsbezug.
 * Eine Quelle der Wahrheit für MCP (draft_diff) und Freigabe-Cockpit. Reine Funktion; gibt nie Geheimnisse aus (Definitionen enthalten keine, Werte
 * unter verdächtigen Schlüsseln werden trotzdem maskiert).
 */
final class CatalogDiff
{
    private const SECRET_KEY = '/(secret|token|password|passwd|apikey|api_key|authorization|credential|private[_-]?key)/i';

    /**
     * @param array<string,mixed> $a bisher @param array<string,mixed> $b neu
     * @return array{entries:list<array{path:string,area:string,kind:string,before:string,after:string,security:bool,label:string}>,summary:array{total:int,security:int,byArea:array<string,int>},lines:list<string>}
     */
    public static function compare(array $a, array $b): array
    {
        $fa = [];
        $fb = [];
        self::flatten($a, '', $fa);
        self::flatten($b, '', $fb);
        $entries = [];
        foreach (array_unique(array_merge(array_keys($fa), array_keys($fb))) as $path) {
            $has = array_key_exists($path, $fa);
            $now = array_key_exists($path, $fb);
            if ($has && $now && $fa[$path] === $fb[$path]) {
                continue;
            }
            $kind = !$has ? 'added' : (!$now ? 'removed' : 'changed');
            $area = self::area($path);
            $entries[] = ['path' => $path, 'area' => $area, 'kind' => $kind, 'before' => $has ? self::show($path, $fa[$path]) : '–', 'after' => $now ? self::show($path, $fb[$path]) : '–',
                'security' => self::security($path, $kind, $has ? $fa[$path] : null, $now ? $fb[$path] : null), 'label' => self::label($path)];
        }
        usort($entries, static fn($x, $y) => [array_search($x['area'], self::AREAS, true), $x['path']] <=> [array_search($y['area'], self::AREAS, true), $y['path']]);
        $by = [];
        $sec = 0;
        $lines = [];
        foreach ($entries as $e) {
            $by[$e['area']] = ($by[$e['area']] ?? 0) + 1;
            $sec += $e['security'] ? 1 : 0;
            $lines[] = '[' . $e['area'] . '] ' . $e['label'] . ': ' . $e['before'] . ' → ' . $e['after'] . ($e['security'] ? ' (sicherheitsrelevant)' : '');
        }
        return ['entries' => $entries, 'summary' => ['total' => count($entries), 'security' => $sec, 'byArea' => $by], 'lines' => $lines ?: ['Keine inhaltlichen Änderungen.']];
    }

    public const AREAS = ['Allgemein', 'Quellenstatus', 'Quellen', 'Mapping und Filter', 'Verarbeitung', 'Anreicherungsstatus', 'Lookup-Regeln', 'Profile und Regelversionen', 'Cache und Budgets', 'Deep-Link-Richtlinie', 'Aufbewahrung'];

    /** @param array<string,mixed> $v @param array<string,mixed> $out */
    private static function flatten(mixed $v, string $path, array &$out): void
    {
        if (is_array($v) && $v !== [] && !array_is_list($v)) {
            foreach ($v as $k => $x) {
                self::flatten($x, $path === '' ? (string) $k : $path . '.' . $k, $out);
            }
            return;
        }
        if (is_array($v) && $v !== [] && array_is_list($v) && self::allHaveId($v)) {
            foreach ($v as $item) {
                self::flatten($item, $path . '[' . $item['id'] . ']', $out);
            }
            return;
        }
        if (is_array($v) && array_is_list($v) && $v !== [] && array_filter($v, 'is_scalar') === $v && preg_match('/(^|\.)(hosts|allowedHosts|paths|types|allowedContentTypes|identifiers)$/', $path) === 1) {
            $v = array_values(array_unique(array_map('strval', $v))); // Mengen: die Reihenfolge ist keine inhaltliche Änderung
            sort($v);
        }
        $out[$path] = $v;
    }

    /** @param list<mixed> $l */
    private static function allHaveId(array $l): bool
    {
        foreach ($l as $i) {
            if (!is_array($i) || !isset($i['id']) || !is_string($i['id']) || $i['id'] === '') {
                return false;
            }
        }
        return count(array_unique(array_column($l, 'id'))) === count($l);
    }

    private static function area(string $p): string
    {
        return match (true) {
            str_starts_with($p, 'linkPolicy') => 'Deep-Link-Richtlinie',
            str_starts_with($p, 'retention_days'), str_starts_with($p, 'history_days') => 'Aufbewahrung',
            str_starts_with($p, 'processing') => 'Verarbeitung',
            str_starts_with($p, 'sources[') && str_ends_with($p, '.enabled') => 'Quellenstatus',
            str_starts_with($p, 'sources[') && preg_match('/\.(mapping|fields|rules|filter|filters|select|csv|json|format)/', $p) === 1 => 'Mapping und Filter',
            str_starts_with($p, 'sources[') => 'Quellen',
            $p === 'enrichment.enabled', preg_match('/^enrichment\.rules\[[^\]]+\]\.enabled$/', $p) === 1 => 'Anreicherungsstatus',
            str_starts_with($p, 'enrichment.cache'), str_starts_with($p, 'enrichment.execution'), preg_match('/^enrichment\.rules\[[^\]]+\]\.(cache|budget|maxPer|maxReq|limit|timeout|maxBytes|rate|pause|negative)/i', $p) === 1 => 'Cache und Budgets',
            preg_match('/^enrichment\.(profile|profiles|version|ruleVersion)/', $p) === 1, preg_match('/^enrichment\.rules\[[^\]]+\]\.(profile|version|master)/i', $p) === 1, str_starts_with($p, 'compatibility'), $p === 'schemaVersion' => 'Profile und Regelversionen',
            str_starts_with($p, 'enrichment.rules[') => 'Lookup-Regeln',
            str_starts_with($p, 'enrichment') => 'Lookup-Regeln',
            default => 'Allgemein',
        };
    }

    private static function security(string $p, string $kind, mixed $before, mixed $after): bool
    {
        if (preg_match('/(^|\.)(visibility|trust|hosts|allowedHosts|allowLive|types|paths|exactPaths|exclude|maxLinks|maxBytes|maxDepth|maxRequests|maxTotalBytes|maxRunSeconds)$/', $p) === 1 || str_starts_with($p, 'linkPolicy')) {
            return true;
        }
        if (preg_match('/\.url$/', $p) === 1 && $kind !== 'removed') { // neue oder geänderte Adresse: anderer Host möglich
            return parse_url((string) $before, PHP_URL_HOST) !== parse_url((string) $after, PHP_URL_HOST);
        }
        if (preg_match('/(^|\.)enabled$/', $p) === 1 && $after === true) { // Einschalten ist sicherheitsrelevant (Aktivierung macht Abrufe möglich)
            return true;
        }
        return false;
    }

    private static function label(string $p): string
    {
        $names = ['name' => 'Name', 'category' => 'Kategorie', 'visibility' => 'Sichtbarkeit', 'retention_days' => 'Aufbewahrung (Tage)', 'history_days' => 'Historie (Tage)', 'schemaVersion' => 'Schema-Version',
            'url' => 'Adresse', 'type' => 'Typ', 'trust' => 'Vertrauen', 'enabled' => 'aktiv', 'hosts' => 'erlaubte Hosts', 'paths' => 'erlaubte Pfade', 'maxLinks' => 'höchstens Links', 'maxBytes' => 'höchstens Bytes',
            'cacheDays' => 'Cache (Tage)', 'maxRequestsPerRun' => 'Abrufe je Lauf', 'maxConcurrency' => 'Parallelität', 'maxRunSeconds' => 'Laufzeit (Sekunden)', 'negativeCacheHours' => 'Negativ-Cache (Stunden)', 'maxDepth' => 'Tiefe'];
        $parts = [];
        foreach (explode('.', $p) as $seg) {
            if (preg_match('/^(\w+)\[(.+)\]$/', $seg, $m) === 1) {
                $parts[] = ['sources' => 'Quelle', 'rules' => 'Regel'][$m[1]] ?? $m[1];
                $parts[] = '„' . $m[2] . '“';
            } else {
                $parts[] = ['sources' => 'Quellen', 'enrichment' => 'Anreicherung', 'rules' => 'Regeln', 'cache' => 'Cache', 'execution' => 'Ausführung', 'linkPolicy' => 'Link-Richtlinie', 'processing' => 'Verarbeitung', 'compatibility' => 'Kompatibilität'][$seg] ?? ($names[$seg] ?? $seg);
            }
        }
        return implode(' ', $parts);
    }

    private static function show(string $path, mixed $v): string
    {
        if (preg_match(self::SECRET_KEY, $path) === 1) {
            return '[verborgen]';
        }
        $s = match (true) {
            $v === null => '–',
            $v === true => 'an',
            $v === false => 'aus',
            is_array($v) && $v === [] => '(leer)',
            is_array($v) && array_is_list($v) && array_filter($v, 'is_scalar') === $v => implode(', ', array_map('strval', $v)),
            is_array($v) => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => (string) $v,
        };
        return mb_strlen($s) > 200 ? mb_substr($s, 0, 200) . '…' : $s;
    }
}
