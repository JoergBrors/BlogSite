<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Catalog-Schema v2 (ADR-CATALOG-024): V1-Definition plus Block `enrichment` (Anreicherungsregeln) – reine Daten, kein Code, keine Zugangsdaten.
 * V1 bleibt unverändert; dieses Schema ergänzt nur. Prüft Grenzen, Hosts, Abhängigkeiten (keine Zyklen) und Quellenbezüge.
 */
final class CatalogSchemaV2
{
    public const RULE_TYPES = ['article_url', 'reference_url', 'json_api', 'legacy_lookup'];
    public const IDENT_TYPES = ['cve', 'ghsa', 'adv', 'cwe', 'mitre_attack'];
    /** Stop-if-found-Strategien der Lookup-Regel: alle Quellen fragen (Standard, komplementäre Quellen wie NVD und EPSS), je Kennung nach dem ersten Beleg stoppen, oder dem Merkmal stopIfFound der Quellen folgen. */
    /** Pagination einer json_api-Regel (F-21): Modus, Parameter und harte Obergrenzen. */
    public const PAGINATION_MODES = ['page', 'offset', 'cursor'];
    public const PAGINATION_MAX_PAGES = 10;
    public const PAGINATION_MAX_RESULTS = 200;
    public const LOOKUP_STRATEGIES = ['all', 'first_found', 'source_flags'];
    public const INPUT_FIELDS = ['canonical_url', 'external_id', 'title', 'summary', 'references', 'identifiers.cve', 'identifiers.ghsa', 'identifiers.adv', 'identifiers.cwe', 'identifiers.mitre_attack'];
    public const WHEN_OPS = ['not_empty', 'empty', 'equals', 'contains'];
    public const CONTENT_TYPES = ['text/html', 'application/xhtml+xml', 'application/json', 'text/plain'];
    public const EXTRACT_FLAGS = ['title', 'description', 'articleBody', 'author', 'publishedAt', 'updatedAt', 'references'];
    public const MAX_RULES = 30;
    private const HOST = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/';
    private const LOCAL = '/(^|\.)(localhost|local|internal|lan|home|corp|intranet)$/';

    /**
     * @param array<string,mixed> $d @return array<string,mixed>
     * @throws \InvalidArgumentException
     */
    public static function validate(array $d): array
    {
        CatalogSchema::rejectForbidden($d); // auch im Block enrichment: keine Zugangsdaten, kein Code
        $base = array_diff_key($d, ['enrichment' => 1, 'compatibility' => 1]);
        $base['schemaVersion'] = 1;
        $v = CatalogSchema::validate($base); // gleiche Prüfung wie V1 (Quellen, Lookup, Verarbeitung, Richtlinie, verbotene Felder)
        $v['schemaVersion'] = 2;
        $v['compatibility'] = ['legacyLookup' => true];
        $v['enrichment'] = self::enrichment((array) ($d['enrichment'] ?? []), $v);
        return $v;
    }

    /**
     * @param array<string,mixed> $e @param array<string,mixed> $def bereits geprüfte Basis @return array<string,mixed>
     */
    public static function enrichment(array $e, array $def): array
    {
        $ex = (array) ($e['execution'] ?? []);
        if (($ex['mode'] ?? 'deterministic') !== 'deterministic') {
            throw new \InvalidArgumentException('Anreicherung: nur der Modus deterministic ist erlaubt.');
        }
        $ca = (array) ($e['cache'] ?? []);
        $scope = (string) ($ca['scope'] ?? 'public-global');
        if (!in_array($scope, ['public-global', 'catalog'], true)) {
            throw new \InvalidArgumentException('Cache: scope public-global oder catalog.');
        }
        $out = [
            'enabled' => ($e['enabled'] ?? false) === true,
            'execution' => ['mode' => 'deterministic', 'maxRequestsPerRun' => self::int($ex['maxRequestsPerRun'] ?? null, 60, 1, 200, 'maxRequestsPerRun'), 'maxDepth' => self::int($ex['maxDepth'] ?? null, 2, 1, 3, 'maxDepth'),
                'maxConcurrency' => self::int($ex['maxConcurrency'] ?? null, 2, 1, 4, 'maxConcurrency'), 'maxRunSeconds' => self::int($ex['maxRunSeconds'] ?? null, 120, 10, 600, 'maxRunSeconds')],
            'cache' => ['enabled' => ($ca['enabled'] ?? true) !== false, 'scope' => ($def['visibility'] ?? 'public') === 'private' ? 'catalog' : $scope, // private Catalogs nie global
                'negativeCacheHours' => self::int($ca['negativeCacheHours'] ?? null, 6, 0, 72, 'negativeCacheHours'), 'respectHttpCacheHeaders' => ($ca['respectHttpCacheHeaders'] ?? true) !== false],
            'rules' => [],
        ];
        $raw = $e['rules'] ?? [];
        if (!is_array($raw) || count($raw) > self::MAX_RULES) {
            throw new \InvalidArgumentException('Anreicherungsregeln: höchstens ' . self::MAX_RULES . '.');
        }
        $sourceIds = array_column((array) ($def['sources'] ?? []), 'id');
        $seen = [];
        foreach ($raw as $r) {
            $rule = self::rule(is_array($r) ? $r : [], $sourceIds, $def);
            if (isset($seen[$rule['id']])) {
                throw new \InvalidArgumentException('Regel-ID doppelt: ' . $rule['id']);
            }
            $seen[$rule['id']] = true;
            $out['rules'][] = $rule;
        }
        foreach ($out['rules'] as $r) {
            foreach ($r['dependsOn'] as $dep) {
                if (!isset($seen[$dep])) {
                    throw new \InvalidArgumentException('Regel ' . $r['id'] . ': Abhängigkeit unbekannt: ' . $dep);
                }
            }
        }
        self::assertAcyclic($out['rules']);
        return $out;
    }

    /** @param array<string,mixed> $r @param list<string> $sourceIds @param array<string,mixed> $def @return array<string,mixed> */
    private static function rule(array $r, array $sourceIds, array $def): array
    {
        $id = (string) ($r['id'] ?? '');
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $id) !== 1) {
            throw new \InvalidArgumentException('Regel-ID: 2–40 Zeichen a–z, 0–9, Bindestrich.');
        }
        $type = (string) ($r['type'] ?? '');
        if (!in_array($type, self::RULE_TYPES, true)) {
            throw new \InvalidArgumentException('Regel ' . $id . ': Typ unbekannt (' . implode(', ', self::RULE_TYPES) . ').');
        }
        $name = trim((string) ($r['name'] ?? $id));
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1f\x7f<>]/', $name) === 1) {
            throw new \InvalidArgumentException('Regel ' . $id . ': Name 1–80 Zeichen ohne Steuerzeichen und spitze Klammern.');
        }
        $src = array_values(array_unique(array_map('strval', (array) ($r['sourceIds'] ?? []))));
        foreach ($src as $s) {
            if (!in_array($s, $sourceIds, true)) {
                throw new \InvalidArgumentException('Regel ' . $id . ': unbekannte Quelle ' . mb_substr($s, 0, 40));
            }
        }
        $deps = array_values(array_unique(array_map('strval', (array) ($r['dependsOn'] ?? []))));
        if (count($deps) > 10 || in_array($id, $deps, true)) {
            throw new \InvalidArgumentException('Regel ' . $id . ': höchstens 10 Abhängigkeiten, keine auf sich selbst.');
        }
        $inField = (string) (((array) ($r['input'] ?? []))['field'] ?? ($type === 'legacy_lookup' ? 'identifiers.cve' : 'canonical_url'));
        if (!in_array($inField, self::INPUT_FIELDS, true)) {
            throw new \InvalidArgumentException('Regel ' . $id . ': Eingabefeld nicht erlaubt.');
        }
        $out = ['id' => $id, 'name' => $name, 'type' => $type, 'enabled' => ($r['enabled'] ?? false) === true, 'sourceIds' => $src, 'dependsOn' => $deps, 'input' => ['field' => $inField]];
        if (isset($r['profile'])) { // Verweis auf ein globales Profil (ADR-CATALOG-025); die Regel selbst bleibt aufgelöst und anpassbar
            $pr = (array) $r['profile'];
            if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', (string) ($pr['id'] ?? '')) !== 1 || (int) ($pr['version'] ?? 0) < 1 || (int) $pr['version'] > 100000) {
                throw new \InvalidArgumentException('Regel ' . $id . ': profile braucht id und version.');
            }
            $out['profile'] = ['id' => (string) $pr['id'], 'version' => (int) $pr['version']];
        }
        if (isset($r['when'])) {
            $w = (array) $r['when'];
            $op = (string) ($w['operator'] ?? '');
            if (!in_array((string) ($w['field'] ?? ''), self::INPUT_FIELDS, true) || !in_array($op, self::WHEN_OPS, true)) {
                throw new \InvalidArgumentException('Regel ' . $id . ': Bedingung ungültig (Feld/Operator).');
            }
            $val = (string) ($w['value'] ?? '');
            if (in_array($op, ['equals', 'contains'], true) && ($val === '' || mb_strlen($val) > 100 || preg_match('/[\x00-\x1f]/', $val) === 1)) {
                throw new \InvalidArgumentException('Regel ' . $id . ': Bedingungswert 1–100 Zeichen.');
            }
            $out['when'] = ['field' => $w['field'], 'operator' => $op] + (in_array($op, ['equals', 'contains'], true) ? ['value' => $val] : []);
        }
        $lim = (array) ($r['limits'] ?? []);
        $out['limits'] = ['maxPerRun' => self::int($lim['maxPerRun'] ?? null, 30, 1, 100, 'maxPerRun'), 'cacheDays' => self::int($lim['cacheDays'] ?? null, 7, 1, 30, 'cacheDays'), 'minIntervalMs' => self::int($lim['minIntervalMs'] ?? null, 2000, 0, 60000, 'minIntervalMs')];
        $out['output'] = self::output((array) ($r['output'] ?? []), $id, $type);
        if ($type === 'legacy_lookup') {
            if (!str_starts_with($inField, 'identifiers.') || !in_array(substr($inField, 12), ['cve', 'ghsa', 'adv'], true)) {
                throw new \InvalidArgumentException('Regel ' . $id . ': legacy_lookup braucht identifiers.cve, identifiers.ghsa oder identifiers.adv als Eingabe.');
            }
            $ls = [];
            foreach ((array) ($r['lookupSources'] ?? []) as $x) {
                $x = (array) $x;
                $cid = (string) ($x['catalogId'] ?? '');
                $sid = (string) ($x['sourceId'] ?? '');
                if (preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $cid) !== 1 || preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $sid) !== 1) {
                    throw new \InvalidArgumentException('Regel ' . $id . ': lookupSources braucht catalogId und sourceId.');
                }
                if ($cid === ($def['id'] ?? '')) { // eigener Catalog: Quelle muss existieren und eine Lookup-Quelle sein
                    $own = array_values(array_filter((array) ($def['sources'] ?? []), static fn($s) => $s['id'] === $sid));
                    if (!$own || empty($own[0]['lookup'])) {
                        throw new \InvalidArgumentException('Regel ' . $id . ': ' . $sid . ' ist keine Lookup-Quelle dieses Catalogs.');
                    }
                }
                $ls[$cid . '/' . $sid] = ['catalogId' => $cid, 'sourceId' => $sid];
            }
            if (!$ls || count($ls) > 8) {
                throw new \InvalidArgumentException('Regel ' . $id . ': 1–8 Lookup-Quellen.');
            }
            $out['lookupSources'] = array_values($ls);
            $strategy = (string) ($r['lookupStrategy'] ?? 'all');
            if (!in_array($strategy, self::LOOKUP_STRATEGIES, true)) {
                throw new \InvalidArgumentException('Regel ' . $id . ': lookupStrategy ungültig (erlaubt: ' . implode(', ', self::LOOKUP_STRATEGIES) . ').');
            }
            if ($strategy !== 'all') {
                $out['lookupStrategy'] = $strategy;
            }
            return $out;
        }
        $out['http'] = self::http((array) ($r['http'] ?? []), $id);
        if ($type === 'json_api') {
            $url = (string) ($r['url'] ?? '');
            $host = (string) (parse_url(str_replace('{key}', 'x', $url), PHP_URL_HOST) ?? '');
            if (substr_count($url, '{key}') !== 1 || strlen($url) > 400 || !str_starts_with($url, 'https://') || $host === '' || str_contains($host, '{') || !in_array(strtolower($host), $out['http']['allowedHosts'], true)
                || preg_match('/[{}]/', str_replace('{key}', '', $url)) === 1 || preg_match('/[\s<>"]/', $url) === 1) {
                throw new \InvalidArgumentException('Regel ' . $id . ': json_api braucht eine https-Adresse mit genau einem {key} (nicht im Host), deren Host in allowedHosts steht.');
            }
            $out['url'] = $url;
            $out['rules'] = CatalogSchema::rules((array) ($r['rules'] ?? []), $id);
            if (isset($r['pagination']) && (array) $r['pagination'] !== []) {
                $out['pagination'] = self::pagination((array) $r['pagination'], $id);
            }
            return $out;
        }
        $ext = (array) ($r['extract'] ?? []);
        $fl = [];
        foreach (self::EXTRACT_FLAGS as $f) {
            $fl[$f] = ($ext[$f] ?? ($f === 'articleBody' ? false : true)) === true;
        }
        $idents = array_values(array_unique(array_map('strval', (array) ($ext['identifiers'] ?? ['cve', 'ghsa']))));
        if (array_diff($idents, self::IDENT_TYPES) !== []) {
            throw new \InvalidArgumentException('Regel ' . $id . ': Kennungen nur ' . implode(', ', self::IDENT_TYPES) . '.');
        }
        $out['extract'] = $fl + ['identifiers' => $idents];
        return $out;
    }

    /** @param array<string,mixed> $p @return array<string,mixed> */
    private static function pagination(array $p, string $id): array
    {
        $mode = (string) ($p['mode'] ?? '');
        if (!in_array($mode, self::PAGINATION_MODES, true)) {
            throw new \InvalidArgumentException('Regel ' . $id . ': pagination.mode ' . implode('|', self::PAGINATION_MODES) . '.');
        }
        $name = static function (mixed $v, string $what) use ($id): string {
            $v = (string) $v;
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,30}$/', $v) !== 1) {
                throw new \InvalidArgumentException('Regel ' . $id . ': pagination.' . $what . ' ist kein gültiger Parametername.');
            }
            return $v;
        };
        $out = ['mode' => $mode, 'param' => $name($p['param'] ?? ['page' => 'page', 'offset' => 'offset', 'cursor' => 'cursor'][$mode], 'param'),
            'maxPages' => self::int($p['maxPages'] ?? null, 3, 1, self::PAGINATION_MAX_PAGES, 'pagination.maxPages'),
            'maxResults' => self::int($p['maxResults'] ?? null, 50, 1, self::PAGINATION_MAX_RESULTS, 'pagination.maxResults'),
            'maxTotalBytes' => self::int($p['maxTotalBytes'] ?? null, 1_000_000, 10_000, 2_000_000, 'pagination.maxTotalBytes')];
        if ($mode !== 'cursor') {
            $out['start'] = self::int($p['start'] ?? null, $mode === 'page' ? 1 : 0, 0, 1000, 'pagination.start');
        }
        if ($mode === 'offset' || isset($p['size'])) {
            $out['size'] = self::int($p['size'] ?? null, 20, 1, 100, 'pagination.size');
        }
        if (isset($p['sizeParam']) && (string) $p['sizeParam'] !== '') {
            $out['sizeParam'] = $name($p['sizeParam'], 'sizeParam');
        }
        if ($mode === 'cursor') {
            $cp = (string) ($p['cursorPath'] ?? '');
            if ($cp === '' || !CatalogSchema::pathOk($cp)) {
                throw new \InvalidArgumentException('Regel ' . $id . ': pagination.cursorPath (Feldpfad der nächsten Seite) fehlt oder ist ungültig.');
            }
            $out['cursorPath'] = $cp;
        }
        return $out;
    }

    /** @param array<string,mixed> $o @return array<string,mixed> */
    private static function output(array $o, string $id, string $type): array
    {
        $def = ['article_url' => 'enrichment.article', 'reference_url' => 'enrichment.reference', 'json_api' => 'enrichment.api', 'legacy_lookup' => 'enrichment.vulnerabilities'][$type];
        $t = (string) ($o['target'] ?? $def);
        if (preg_match('/^enrichment\.[a-z][a-z_]{1,19}$/', $t) !== 1) {
            throw new \InvalidArgumentException('Regel ' . $id . ': Ausgabeziel enrichment.<name> (a–z, _).');
        }
        if (($o['persistRawBody'] ?? false) === true) {
            throw new \InvalidArgumentException('Regel ' . $id . ': der Roh-Body wird nie gespeichert (persistRawBody muss false sein).');
        }
        return ['target' => $t, 'includeProvenance' => ($o['includeProvenance'] ?? true) !== false, 'persistRawBody' => false];
    }

    /** @param array<string,mixed> $h @return array<string,mixed> */
    private static function http(array $h, string $id): array
    {
        if (strtoupper((string) ($h['method'] ?? 'GET')) !== 'GET') {
            throw new \InvalidArgumentException('Regel ' . $id . ': nur GET.');
        }
        $hosts = [];
        foreach ((array) ($h['allowedHosts'] ?? []) as $x) {
            $x = strtolower(trim((string) $x));
            if (preg_match(self::HOST, $x) !== 1 || preg_match(self::LOCAL, $x) === 1) {
                throw new \InvalidArgumentException('Regel ' . $id . ': Host ungültig: ' . mb_substr($x, 0, 60));
            }
            $hosts[$x] = $x;
        }
        if (!$hosts || count($hosts) > 10) {
            throw new \InvalidArgumentException('Regel ' . $id . ': 1–10 erlaubte Hosts (allowedHosts) sind Pflicht.');
        }
        $types = array_values(array_unique(array_map('strval', (array) ($h['allowedContentTypes'] ?? ['text/html']))));
        if (!$types || array_diff($types, self::CONTENT_TYPES) !== []) {
            throw new \InvalidArgumentException('Regel ' . $id . ': Inhaltstypen nur ' . implode(', ', self::CONTENT_TYPES) . '.');
        }
        return ['method' => 'GET', 'allowedHosts' => array_values($hosts), 'allowedContentTypes' => $types, 'maxBytes' => self::int($h['maxBytes'] ?? null, 500000, 10000, 1000000, 'maxBytes'),
            'timeoutSeconds' => self::int($h['timeoutSeconds'] ?? null, 20, 1, 30, 'timeoutSeconds'), 'maxRedirects' => self::int($h['maxRedirects'] ?? null, 2, 0, 3, 'maxRedirects')];
    }

    /** @param list<array<string,mixed>> $rules @throws \InvalidArgumentException bei Zyklen */
    public static function assertAcyclic(array $rules): void
    {
        $deps = [];
        foreach ($rules as $r) {
            $deps[$r['id']] = $r['dependsOn'];
        }
        $state = [];
        $visit = static function (string $n, array $path) use (&$visit, &$state, $deps): void {
            if (($state[$n] ?? 0) === 2) {
                return;
            }
            if (($state[$n] ?? 0) === 1) {
                throw new \InvalidArgumentException('Zyklische Abhängigkeit: ' . implode(' → ', [...$path, $n]));
            }
            $state[$n] = 1;
            foreach ($deps[$n] ?? [] as $d) {
                $visit($d, [...$path, $n]);
            }
            $state[$n] = 2;
        };
        foreach (array_keys($deps) as $n) {
            $visit($n, []);
        }
    }

    /**
     * Hinweise zu Verweisen auf andere Catalogs (beim Speichern, kein Abbruch): fehlender oder deaktivierter Catalog/Quelle.
     * @param array<string,mixed> $def @param callable(string):?array{enabled:bool,definition:array<string,mixed>} $lookup @return list<string>
     */
    public static function referenceWarnings(array $def, callable $lookup): array
    {
        $w = [];
        foreach ((array) ($def['enrichment']['rules'] ?? []) as $r) {
            foreach ($r['lookupSources'] ?? [] as $ls) {
                $c = $ls['catalogId'] === ($def['id'] ?? '') ? ['enabled' => true, 'definition' => $def] : $lookup($ls['catalogId']);
                $s = $c ? array_values(array_filter((array) ($c['definition']['sources'] ?? []), static fn($x) => $x['id'] === $ls['sourceId'])) : [];
                $where = $r['id'] . ': ' . $ls['catalogId'] . '/' . $ls['sourceId'];
                if (!$c) {
                    $w[] = $where . ' – Catalog nicht vorhanden';
                } elseif (!$s || empty($s[0]['lookup'])) {
                    $w[] = $where . ' – keine Lookup-Quelle';
                } elseif (!$c['enabled'] || empty($s[0]['enabled'])) {
                    $w[] = $where . ' – Catalog oder Quelle ist deaktiviert (Regel liefert so lange nichts)';
                }
            }
        }
        return $w;
    }

    /**
     * V1-Export einer V2-Definition: nur verlustfrei, sonst Liste der nicht abbildbaren Funktionen.
     * @param array<string,mixed> $def @return array{ok:bool,lost:list<string>,definition:?array<string,mixed>}
     */
    public static function toV1(array $def): array
    {
        $lost = [];
        if (!empty($def['enrichment']['rules'])) {
            $lost[] = count($def['enrichment']['rules']) . ' Anreicherungsregel(n) (enrichment.rules)';
        }
        if ($lost) {
            return ['ok' => false, 'lost' => $lost, 'definition' => null];
        }
        unset($def['enrichment'], $def['compatibility']);
        $def['schemaVersion'] = 1;
        return ['ok' => true, 'lost' => [], 'definition' => $def];
    }

    private static function int(mixed $v, int $def, int $min, int $max, string $label): int
    {
        $n = $v === null ? $def : (is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : -1);
        if ($n < $min || $n > $max) {
            throw new \InvalidArgumentException("Anreicherung: {$label} {$min}–{$max}.");
        }
        return $n;
    }
}
