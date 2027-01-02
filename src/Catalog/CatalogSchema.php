<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Catalog-Definition (Schema v1, ADR-CATALOG-001/007): reine Daten, kein Code, keine Zugangsdaten.
 * Verarbeitung nur aus fester Bausteinliste; Veröffentlichung nie automatisch.
 */
final class CatalogSchema
{
    public const SOURCE_TYPES = ['rss', 'atom', 'json', 'csv', 'html', 'opml'];
    /** Quelltypen, die der Agent tatsächlich verarbeitet. html und opml sind (noch) keine Laufzeit-Quelltypen: OPML dient nur dem Import/Export von Feed-Sammlungen, HTML-Discovery ist nicht umgesetzt. */
    /** CSV-Trennzeichen (Quelltyp csv): Komma, Semikolon, Tabulator oder automatische Erkennung (mehrdeutig = Fehler). */
    /** Quellenspezifische Aktualität (einzige Wahrheit für Validierung und catalog_capabilities). */
    public const FRESHNESS_KINDS = ['news', 'historical', 'events', 'reglements', 'facts', 'documents'];
    public const FRESHNESS_BASES = ['published', 'updated', 'verified', 'season', 'validity', 'none'];
    public const FRESHNESS_SEVERITIES = ['critical', 'error', 'warning'];
    public const FRESHNESS_MAX_AGE = [1, 3650];
    public const FRESHNESS_VALIDITY = [1, 36500];
    public const CSV_DELIMITERS = [',', ';', 'tab', 'auto'];
    public const RUNTIME_SOURCE_TYPES = ['rss', 'atom', 'json', 'csv'];
    public const STEPS = ['fetch', 'parse', 'validate', 'map', 'filter', 'normalize', 'deduplicate', 'enrich', 'score', 'ai', 'output', 'classify'];
    public const FILTER_OPS = ['contains', 'not_contains', 'equals', 'word'];
    public const TRUST = ['official', 'community', 'unknown'];
    public const MAP_TARGETS = ['external_id', 'title', 'summary', 'canonical_url', 'published_at', 'updated_at', 'effective_at', 'vendor', 'products', 'classification'];
    /** Kennungsmuster der Lookup-Typen (spiegeln agent/src/catalog/lookup.mjs KEY_TYPES; Plattform-Vokabular, kein Catalog-Code). */
    public const KEY_PATTERNS = ['cve' => '/CVE-\d{4}-\d{4,7}/i', 'ghsa' => '/GHSA(?:-[2-9cfghjmpqrvwx]{4}){3}/i', 'adv' => '/\bADV\d{6}\b/i'];
    public const LOOKUP_KEYS = ['cve' => 'CVE-2024-3094', 'ghsa' => 'GHSA-jfh8-c2jp-5v3q', 'adv' => 'ADV260003']; // Kennungstypen (feste Muster am Agent) mit Beispiel
    public const DEFAULT_RETENTION = 90;
    private const FORBIDDEN_KEY = '/secret|passw|credential|api[-_]?key|^(.*[_-])?(token|authorization|bearer|scripts?|exec|command|eval|shell)([_-].*)?$/i';

    /**
     * @param array<string,mixed> $d
     * @return array<string,mixed> bereinigte Definition
     * @throws \InvalidArgumentException
     */
    public static function validate(array $d): array
    {
        $sv = $d['schemaVersion'] ?? 1;
        if ($sv === 2 || $sv === '2') { // additive Version (ADR-CATALOG-024); V1 läuft unverändert weiter
            return CatalogSchemaV2::validate($d);
        }
        if ($sv !== 1 && $sv !== '1') {
            throw new \InvalidArgumentException('Unbekannte schemaVersion (erlaubt: 1 oder 2).');
        }
        self::rejectForbidden($d);
        FactSchemas::only($d, self::TOP_KEYS, 'Catalog'); // nicht unterstützte Felder werden nie still verworfen
        $id = (string) ($d['id'] ?? '');
        if (preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $id) !== 1) {
            throw new \InvalidArgumentException('Catalog-ID: 3–60 Zeichen a–z, 0–9, Punkt, Bindestrich.');
        }
        if (in_array($id, ['export', 'import', 'bundle'], true)) {
            throw new \InvalidArgumentException('Catalog-ID reserviert.');
        }
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1f\x7f<>]/', $name)) {
            throw new \InvalidArgumentException('Name: 1–80 Zeichen ohne Steuerzeichen und spitze Klammern.');
        }
        $version = (string) ($d['version'] ?? '1.0.0');
        if (preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $version) !== 1) {
            throw new \InvalidArgumentException('Version: Format x.y.z.');
        }
        $category = (string) ($d['category'] ?? 'other');
        if (preg_match('/^[a-z0-9-]{1,30}$/', $category) !== 1) {
            throw new \InvalidArgumentException('Kategorie: a–z, 0–9, Bindestrich.');
        }
        $vis = (string) ($d['visibility'] ?? 'public');
        if (!in_array($vis, ['public', 'private'], true)) {
            throw new \InvalidArgumentException('Sichtbarkeit: public oder private.');
        }
        $ret = self::days($d['retention_days'] ?? self::DEFAULT_RETENTION, 'Aufbewahrung (Tage)');
        $hist = self::days($d['history_days'] ?? $ret, 'Historie (Tage)');
        $policy = (array) ($d['policy'] ?? []);
        if (($policy['reviewRequired'] ?? true) !== true || ($policy['autoPublish'] ?? false) !== false) {
            throw new \InvalidArgumentException('Richtlinie: Prüfung ist Pflicht, automatische Veröffentlichung ist ausgeschlossen.');
        }
        $sources = [];
        $seen = [];
        $rawSources = $d['sources'] ?? [];
        if (!is_array($rawSources) || count($rawSources) > 50) {
            throw new \InvalidArgumentException('Quellen: höchstens 50.');
        }
        foreach ($rawSources as $s) {
            $sources[] = self::source(is_array($s) ? $s : [], $ret, $seen);
        }
        $steps = [];
        foreach ((array) ($d['processing'] ?? []) as $p) {
            $t = is_array($p) ? (string) ($p['type'] ?? '') : (string) $p;
            if (!in_array($t, self::STEPS, true)) {
                throw new \InvalidArgumentException('Unbekannter Verarbeitungsschritt (nur feste Bausteine erlaubt).');
            }
            $steps[] = ['type' => $t];
        }
        if (count($steps) > 20) {
            throw new \InvalidArgumentException('Verarbeitung: höchstens 20 Schritte.');
        }
        return ['schemaVersion' => 1, 'id' => $id, 'name' => $name, 'version' => $version, 'category' => $category, 'visibility' => $vis,
            'description' => mb_substr(trim((string) ($d['description'] ?? '')), 0, 300), 'retention_days' => $ret, 'history_days' => $hist,
            'sources' => $sources, 'processing' => $steps, 'policy' => ['reviewRequired' => true, 'autoPublish' => false]]
            + (isset($d['linkPolicy']) ? ['linkPolicy' => self::linkPolicy((array) $d['linkPolicy'])] : [])
            + (isset($d['factSchemas']) ? ['factSchemas' => FactSchemas::validate($d['factSchemas'])] : []) // ADR-CATALOG-031
            + (isset($d['expectations']) ? ['expectations' => self::expectations($d['expectations'], FactSchemas::validate($d['factSchemas'] ?? []))] : []);
    }

    public const LINK_TYPES = ['html', 'json', 'text', 'markdown', 'pdf'];
    /** Content-Types je Link-Typ (Deep Links): Accept-Header und Annahme am Agent; application/pdf nur mit Typ pdf. Spiegel: agent/src/catalog/extract.mjs LINK_CONTENT_TYPES. */
    public const LINK_CONTENT_TYPES = ['html' => ['text/html', 'application/xhtml+xml'], 'json' => ['application/json'], 'text' => ['text/plain'], 'markdown' => ['text/markdown'], 'pdf' => ['application/pdf']];
    /** Erlaubte Schlüssel (einzige Quelle für Validator und Capability-Schemas). */
    public const TOP_KEYS = ['schemaVersion', 'id', 'name', 'version', 'category', 'visibility', 'description', 'retention_days', 'history_days', 'sources', 'processing', 'policy', 'linkPolicy', 'factSchemas', 'expectations', 'enrichment', 'compatibility'];
    public const LINK_POLICY_KEYS = ['enabled', 'hosts', 'paths', 'types', 'maxLinks', 'maxBytes', 'exactPaths', 'exclude', 'excludePatterns', 'prefer', 'classify', 'maxDepth', 'maxRequests', 'maxTotalBytes', 'maxRunSeconds'];
    public const PREFER_KEYS = ['match', 'weight'];
    public const CLASSIFY_KEYS = ['docType', 'class', 'season', 'from', 'multiClass', 'seasonPattern', 'shortYears', 'inherit', 'requirements', 'seasonFrom', 'urlRules', 'docTypePriority', 'seasonTextPattern', 'textContext'];
    public const CLASSIFY_SOURCES = ['url', 'title', 'heading', 'caption', 'text'];
    public const SEASON_SOURCES = ['url', 'title', 'heading', 'caption', 'parent', 'textPattern', 'text'];
    public const URL_RULE_KEYS = ['path', 'match', 'docType', 'class', 'season'];
    public const URL_RULE_MATCH = ['exact', 'prefix'];
    public const TEXT_CONTEXT_KEYS = ['window', 'historical', 'publication', 'validity'];
    public const CLASSIFY_FIELDS = ['docType', 'class', 'season'];
    public const SHORT_YEAR_KEYS = ['century', 'min', 'max'];
    public const REQUIREMENT_KEYS = ['require', 'notApplicable', 'seasonMode'];
    public const SEASON_MODES = ['required', 'not_applicable', 'cross_season', 'unknown_validity'];
    public const EXPECT_KEYS = ['facts', 'documents'];
    public const EXPECT_DOC_KEYS = ['min', 'byClass', 'byDocType', 'byContentType', 'bySeason'];

    /**
     * Erwartungen für Engineering-Quality-Gates (konfigurierbar statt fest): Mindest-/Höchstzahl je Faktentyp, Mindestabdeckung der Dokumente (gesamt, je Klasse, Dokumenttyp, Content-Type, Saison).
     * @param mixed $raw @param list<array<string,mixed>> $factSchemas @return array<string,mixed>
     */
    /** Rangfolge der Quellen: Liste aus Quellen oder Gruppen (verschachtelte Liste = gleicher Rang); jede Quelle höchstens einmal. @return list<string|list<string>> */
    private static function ladder(mixed $v, array $allowed, string $label): array
    {
        $out = [];
        $seen = [];
        if (!is_array($v) || $v === [] || !array_is_list($v) || count($v) > 8) {
            throw new \InvalidArgumentException('Link-Richtlinie: ' . $label . ' braucht 1–8 Einträge aus ' . implode('|', $allowed) . '.');
        }
        foreach ($v as $g) {
            $grp = is_array($g) ? array_values($g) : [$g];
            if ($grp === [] || count($grp) > 5) {
                throw new \InvalidArgumentException('Link-Richtlinie: ' . $label . ' Gruppe ungültig.');
            }
            foreach ($grp as $src) {
                if (!is_string($src) || !in_array($src, $allowed, true) || isset($seen[$src])) {
                    throw new \InvalidArgumentException('Link-Richtlinie: ' . $label . ' nur ' . implode('|', $allowed) . ', jede Quelle einmal.');
                }
                $seen[$src] = true;
            }
            $out[] = is_array($g) ? $grp : $grp[0];
        }
        return $out;
    }

    public static function expectations(mixed $raw, array $factSchemas): array
    {
        if (!is_array($raw) || array_is_list($raw) && $raw !== []) {
            throw new \InvalidArgumentException('Erwartungen: Objekt mit facts und/oder documents.');
        }
        FactSchemas::only($raw, self::EXPECT_KEYS, 'Erwartungen');
        $int = static function (mixed $v, string $what): int {
            $n = filter_var($v, FILTER_VALIDATE_INT);
            if ($n === false || $n < 0 || $n > 1_000_000) {
                throw new \InvalidArgumentException('Erwartungen: ' . $what . ' muss eine ganze Zahl 0–1000000 sein.');
            }
            return $n;
        };
        $out = [];
        $types = array_column($factSchemas, 'type');
        foreach ((array) ($raw['facts'] ?? []) as $t => $r) {
            if (!in_array((string) $t, $types, true) || !is_array($r)) {
                throw new \InvalidArgumentException('Erwartungen: Faktentyp unbekannt (erst factSchemas definieren): ' . mb_substr((string) $t, 0, 40));
            }
            FactSchemas::only($r, ['min', 'max'], 'Erwartungen facts.' . $t);
            $e = [];
            foreach (['min', 'max'] as $k) {
                if (isset($r[$k])) {
                    $e[$k] = $int($r[$k], 'facts.' . $t . '.' . $k);
                }
            }
            if ($e === [] || (isset($e['min'], $e['max']) && $e['min'] > $e['max'])) {
                throw new \InvalidArgumentException('Erwartungen facts.' . $t . ': min und/oder max, min ≤ max.');
            }
            $out['facts'][(string) $t] = $e;
        }
        if (isset($raw['documents'])) {
            $d = is_array($raw['documents']) ? $raw['documents'] : [];
            FactSchemas::only($d, self::EXPECT_DOC_KEYS, 'Erwartungen documents');
            $o = [];
            if (isset($d['min'])) {
                $o['min'] = $int($d['min'], 'documents.min');
            }
            foreach (['byClass' => '/^[A-Za-z0-9_-]{1,24}$/', 'byDocType' => '/^[a-z][a-z0-9_-]{0,23}$/', 'byContentType' => null, 'bySeason' => '/^(19|20)\d{2}$/'] as $k => $rx) {
                foreach ((array) ($d[$k] ?? []) as $name => $r) {
                    $ok = $rx === null ? in_array((string) $name, self::LINK_TYPES, true) : preg_match($rx, (string) $name) === 1;
                    if (!$ok || !is_array($r)) {
                        throw new \InvalidArgumentException('Erwartungen documents.' . $k . ': Schlüssel ungültig: ' . mb_substr((string) $name, 0, 30));
                    }
                    FactSchemas::only($r, ['min'], 'Erwartungen documents.' . $k . '.' . $name);
                    $o[$k][(string) $name] = ['min' => $int($r['min'] ?? null, 'documents.' . $k . '.' . $name . '.min')];
                }
            }
            if ($o === []) {
                throw new \InvalidArgumentException('Erwartungen documents: mindestens eine Angabe.');
            }
            $out['documents'] = $o;
        }
        if ($out === []) {
            throw new \InvalidArgumentException('Erwartungen: mindestens facts oder documents.');
        }
        return $out;
    }

    /**
     * Link-Richtlinie für den Deep Link Fetcher (ADR-CATALOG-015): nur ausdrücklich freigegebene Hosts/Pfade/Typen. Standard: aus.
     * @param array<string,mixed> $p @return array{enabled:bool,hosts:list<string>,paths:list<string>,types:list<string>,maxLinks:int,maxBytes:int}
     */
    public static function linkPolicy(array $p): array
    {
        FactSchemas::only($p, self::LINK_POLICY_KEYS, 'Link-Richtlinie');
        $hosts = [];
        foreach ((array) ($p['hosts'] ?? []) as $h) {
            $h = strtolower(trim((string) $h));
            if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $h) !== 1 || preg_match('/(^|\.)(localhost|local|internal|lan|home|corp|intranet)$/', $h)) {
                throw new \InvalidArgumentException('Link-Richtlinie: Host ungültig: ' . mb_substr($h, 0, 60));
            }
            $hosts[$h] = $h;
        }
        $paths = [];
        foreach ((array) ($p['paths'] ?? []) as $x) {
            $x = trim((string) $x);
            if (preg_match('#^/[A-Za-z0-9._~/-]{0,99}$#', $x) !== 1) {
                throw new \InvalidArgumentException('Link-Richtlinie: Pfad ungültig.');
            }
            $paths[$x] = $x;
        }
        // ADR-CATALOG-031 (M3): exakte Pfade, Ausschlüsse und Budgets – nur gesetzt, wenn angegeben (alte Richtlinien und ihre Hashes bleiben unverändert)
        $lists = [];
        foreach (['exactPaths', 'exclude'] as $k) {
            if (!isset($p[$k])) {
                continue;
            }
            $l = [];
            foreach ((array) $p[$k] as $x) {
                $x = trim((string) $x);
                if (preg_match('#^/[A-Za-z0-9._~/-]{0,99}$#', $x) !== 1) {
                    throw new \InvalidArgumentException('Link-Richtlinie: ' . $k . ' ungültig.');
                }
                $l[$x] = $x;
            }
            if (count($l) > 20) {
                throw new \InvalidArgumentException('Link-Richtlinie: höchstens 20 Einträge in ' . $k . '.');
            }
            $lists[$k] = array_values($l);
        }
        // Prioritäten und Klassifikation (Regressionskorrektur GMM): Textbausteine statt regulärer Ausdrücke (kein ReDoS); nur gesetzt, wenn angegeben
        $token = static function (mixed $x, string $what): string {
            $x = strtolower(trim((string) $x));
            if (preg_match('#^[a-z0-9._~/-]{1,60}$#', $x) !== 1) {
                throw new \InvalidArgumentException('Link-Richtlinie: ' . $what . ' ungültig (1–60 Zeichen a–z, 0–9, . _ ~ / -).');
            }
            return $x;
        };
        if (isset($p['excludePatterns'])) {
            $l = [];
            foreach ((array) $p['excludePatterns'] as $x) {
                $l[$token($x, 'excludePatterns')] = true;
            }
            if (count($l) > 20) {
                throw new \InvalidArgumentException('Link-Richtlinie: höchstens 20 Einträge in excludePatterns.');
            }
            $lists['excludePatterns'] = array_keys($l);
        }
        if (isset($p['prefer'])) {
            $l = [];
            foreach ((array) $p['prefer'] as $x) {
                FactSchemas::only(is_array($x) ? $x : [], self::PREFER_KEYS, 'Link-Richtlinie prefer');
                $w = is_array($x) ? filter_var($x['weight'] ?? 3, FILTER_VALIDATE_INT) : false;
                if (!is_array($x) || $w === false || $w < -10 || $w > 10) {
                    throw new \InvalidArgumentException('Link-Richtlinie: prefer braucht {match, weight −10…10}.');
                }
                $l[] = ['match' => $token($x['match'] ?? '', 'prefer.match'), 'weight' => $w];
            }
            if (count($l) > 20) {
                throw new \InvalidArgumentException('Link-Richtlinie: höchstens 20 Einträge in prefer.');
            }
            $lists['prefer'] = $l;
        }
        if (isset($p['classify'])) {
            $c = is_array($p['classify']) ? $p['classify'] : [];
            FactSchemas::only($c, self::CLASSIFY_KEYS, 'Link-Richtlinie classify');
            $o = [];
            foreach (['docType', 'class'] as $k) {
                foreach ((array) ($c[$k] ?? []) as $m => $v) {
                    if (preg_match('/^[A-Za-z0-9_-]{1,24}$/', (string) $v) !== 1 || count($o[$k] ?? []) >= 20) {
                        throw new \InvalidArgumentException('Link-Richtlinie: classify.' . $k . ' ungültig.');
                    }
                    $o[$k][$token($m, 'classify.' . $k)] = (string) $v;
                }
            }
            if (!empty($c['season'])) {
                $o['season'] = true;
            }
            if (isset($c['from'])) {
                $o['from'] = self::ladder($c['from'], self::CLASSIFY_SOURCES, 'classify.from');
            }
            if (isset($c['seasonFrom'])) {
                if (empty($c['season'])) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.seasonFrom nur mit season=true.');
                }
                $o['seasonFrom'] = self::ladder($c['seasonFrom'], self::SEASON_SOURCES, 'classify.seasonFrom');
            }
            if (isset($c['docTypePriority'])) {
                $pr = is_array($c['docTypePriority']) ? array_values($c['docTypePriority']) : [];
                $known = array_values((array) ($o['docType'] ?? []));
                if ($pr === [] || count($pr) > 20 || count(array_unique($pr)) !== count($pr) || array_diff($pr, $known) !== []) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.docTypePriority braucht eindeutige Dokumenttypen aus classify.docType (höchstens 20, höchste Priorität zuerst).');
                }
                $o['docTypePriority'] = $pr;
            }
            if (isset($c['urlRules'])) {
                $ur = is_array($c['urlRules']) && array_is_list($c['urlRules']) ? $c['urlRules'] : [];
                if ($ur === [] || count($ur) > 30) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.urlRules braucht 1–30 Regeln.');
                }
                $o['urlRules'] = [];
                foreach ($ur as $r) {
                    $r = is_array($r) ? $r : [];
                    FactSchemas::only($r, self::URL_RULE_KEYS, 'Link-Richtlinie classify.urlRules');
                    $rp = $r['path'] ?? null;
                    $mt = (string) ($r['match'] ?? 'exact');
                    if (!is_string($rp) || preg_match('#^/[A-Za-z0-9._~/%-]{0,99}$#', $rp) !== 1 || !in_array($mt, self::URL_RULE_MATCH, true)) {
                        throw new \InvalidArgumentException('Link-Richtlinie: classify.urlRules braucht path (beginnt mit /) und match exact|prefix.');
                    }
                    $rule = ['path' => $rp, 'match' => $mt];
                    foreach (['docType', 'class'] as $k) {
                        if (isset($r[$k])) {
                            if (!is_string($r[$k]) || preg_match('/^[A-Za-z0-9_-]{1,24}$/', $r[$k]) !== 1) {
                                throw new \InvalidArgumentException('Link-Richtlinie: classify.urlRules.' . $k . ' ungültig.');
                            }
                            $rule[$k] = $r[$k];
                        }
                    }
                    if (isset($r['season'])) {
                        if (!is_int($r['season']) || $r['season'] < 1900 || $r['season'] > 2100) {
                            throw new \InvalidArgumentException('Link-Richtlinie: classify.urlRules.season 1900–2100.');
                        }
                        $rule['season'] = $r['season'];
                    }
                    if (count($rule) === 2) {
                        throw new \InvalidArgumentException('Link-Richtlinie: classify.urlRules.' . mb_substr($rp, 0, 40) . ' setzt nichts (docType, class oder season).');
                    }
                    $o['urlRules'][] = $rule;
                }
            }
            if (isset($c['seasonTextPattern'])) {
                $sp = $c['seasonTextPattern'];
                if (empty($c['season']) || !is_string($sp) || $sp === '' || mb_strlen($sp) > 80 || @preg_match('/' . str_replace('/', '\\/', $sp) . '/i', '') === false || !str_contains($sp, '(')) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.seasonTextPattern braucht season=true und einen gültigen Ausdruck mit Gruppe für das Jahr (≤ 80 Zeichen).');
                }
                $o['seasonTextPattern'] = $sp;
            }
            if (isset($c['textContext'])) {
                $tc = is_array($c['textContext']) ? $c['textContext'] : [];
                FactSchemas::only($tc, self::TEXT_CONTEXT_KEYS, 'Link-Richtlinie classify.textContext');
                $o['textContext'] = [];
                if (isset($tc['window'])) {
                    if (!is_int($tc['window']) || $tc['window'] < 10 || $tc['window'] > 80) {
                        throw new \InvalidArgumentException('Link-Richtlinie: classify.textContext.window 10–80.');
                    }
                    $o['textContext']['window'] = $tc['window'];
                }
                foreach (['historical', 'publication', 'validity'] as $k) {
                    if (isset($tc[$k])) {
                        $kw = is_array($tc[$k]) ? array_values($tc[$k]) : [];
                        foreach ($kw as $w) {
                            if (!is_string($w) || mb_strlen($w) < 3 || mb_strlen($w) > 30) {
                                throw new \InvalidArgumentException('Link-Richtlinie: classify.textContext.' . $k . ' braucht Schlüsselwörter (3–30 Zeichen).');
                            }
                        }
                        if ($kw === [] || count($kw) > 12) {
                            throw new \InvalidArgumentException('Link-Richtlinie: classify.textContext.' . $k . ' braucht 1–12 Schlüsselwörter.');
                        }
                        $o['textContext'][$k] = array_map(static fn($w) => mb_strtolower($w), $kw);
                    }
                }
                if ($o['textContext'] === [] || empty($c['season'])) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.textContext braucht season=true und mindestens eine Angabe.');
                }
            }
            if (isset($c['multiClass'])) {
                if (!is_string($c['multiClass']) || preg_match('/^[A-Za-z0-9_-]{1,24}$/', $c['multiClass']) !== 1) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.multiClass ungültig.');
                }
                $o['multiClass'] = $c['multiClass'];
            }
            if (isset($c['shortYears'])) {
                $sy = is_array($c['shortYears']) ? $c['shortYears'] : [];
                FactSchemas::only($sy, self::SHORT_YEAR_KEYS, 'Link-Richtlinie classify.shortYears');
                $cen = $sy['century'] ?? null;
                $lo = $sy['min'] ?? null;
                $hi = $sy['max'] ?? null;
                if (!in_array($cen, [1900, 2000], true) || !is_int($lo) || !is_int($hi) || $lo < 0 || $hi > 99 || $lo > $hi || $hi - $lo > 20) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.shortYears braucht century 1900|2000 und min ≤ max (0–99, Spanne höchstens 20 Jahre).');
                }
                if (empty($c['season'])) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.shortYears gilt nur mit season=true.');
                }
                $o['shortYears'] = ['century' => $cen, 'min' => $lo, 'max' => $hi];
            }
            if (isset($c['inherit'])) {
                $in = is_array($c['inherit']) ? array_values(array_unique($c['inherit'])) : [];
                if ($in === [] || array_diff($in, self::CLASSIFY_FIELDS) !== []) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.inherit nur ' . implode('|', self::CLASSIFY_FIELDS) . '.');
                }
                $o['inherit'] = $in;
            }
            if (isset($c['requirements'])) {
                $rq = is_array($c['requirements']) ? $c['requirements'] : [];
                $types = array_values((array) ($o['docType'] ?? []));
                if ($rq === [] || count($rq) > 20) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.requirements braucht 1–20 Dokumenttypen.');
                }
                $o['requirements'] = [];
                foreach ($rq as $dt => $r) {
                    $r = is_array($r) ? $r : [];
                    FactSchemas::only($r, self::REQUIREMENT_KEYS, 'Link-Richtlinie classify.requirements.' . (string) $dt);
                    if (!in_array((string) $dt, $types, true)) {
                        throw new \InvalidArgumentException('Link-Richtlinie: classify.requirements.' . mb_substr((string) $dt, 0, 24) . ' verweist auf keinen Dokumenttyp aus classify.docType.');
                    }
                    $na = [];
                    foreach ((array) ($r['notApplicable'] ?? []) as $f => $why) {
                        if (!in_array($f, self::CLASSIFY_FIELDS, true) || !is_string($why) || mb_strlen(trim($why)) < 8 || mb_strlen($why) > 160) {
                            throw new \InvalidArgumentException('Link-Richtlinie: notApplicable braucht je Feld (docType|class|season) eine Begründung (8–160 Zeichen).');
                        }
                        $na[$f] = trim($why);
                    }
                    $wanted = array_values(array_filter(self::CLASSIFY_FIELDS, static fn($f) => $f === 'season' ? !empty($c['season']) : !empty($c[$f])));
                    $req = isset($r['require']) ? array_values(array_unique((array) $r['require'])) : array_values(array_diff($wanted, array_keys($na)));
                    $mode = (string) ($r['seasonMode'] ?? (isset($na['season']) ? 'not_applicable' : 'required'));
                    if ($mode !== 'required' && !isset($r['require'])) {
                        $req = array_values(array_diff($req, ['season']));
                    }
                    if (array_diff($req, self::CLASSIFY_FIELDS) !== [] || array_intersect($req, array_keys($na)) !== [] || !in_array($mode, self::SEASON_MODES, true)
                        || ($mode !== 'required' && in_array('season', $req, true)) || ($mode !== 'required' && !isset($na['season']) && $mode === 'not_applicable')) {
                        throw new \InvalidArgumentException('Link-Richtlinie: classify.requirements.' . mb_substr((string) $dt, 0, 24) . ' widersprüchlich (require/notApplicable/seasonMode).');
                    }
                    if ($mode !== 'required' && $mode !== 'not_applicable' && !isset($na['season'])) {
                        $na['season'] = $mode === 'cross_season' ? 'Gilt saisonübergreifend bis zur Änderung' : 'Gültigkeit je Saison nicht belegt (unbekannt)';
                    }
                    $o['requirements'][(string) $dt] = ['require' => $req, 'notApplicable' => $na, 'seasonMode' => $mode];
                }
            }
            if (isset($c['seasonPattern'])) {
                $sp = $c['seasonPattern'];
                if (!is_string($sp) || $sp === '' || mb_strlen($sp) > 80 || @preg_match('/' . str_replace('/', '\\/', $sp) . '/i', '') === false || !str_contains($sp, '(')) {
                    throw new \InvalidArgumentException('Link-Richtlinie: classify.seasonPattern braucht einen gültigen Ausdruck mit Gruppe für das Jahr (≤ 80 Zeichen).');
                }
                $o['seasonPattern'] = $sp;
            }
            $lists['classify'] = $o;
        }
        $budgets = [];
        foreach (['maxDepth' => [1, 2], 'maxRequests' => [1, 100], 'maxTotalBytes' => [100_000, 20_000_000], 'maxRunSeconds' => [5, 300]] as $k => [$lo, $hi]) {
            if (!isset($p[$k])) {
                continue;
            }
            $v = filter_var($p[$k], FILTER_VALIDATE_INT);
            if ($v === false || $v < $lo || $v > $hi) {
                throw new \InvalidArgumentException('Link-Richtlinie: ' . $k . ' muss zwischen ' . $lo . ' und ' . $hi . ' liegen.');
            }
            $budgets[$k] = $v;
        }
        $types = array_values(array_unique(array_map('strval', (array) ($p['types'] ?? ['html', 'json', 'text']))));
        if (!$types || array_diff($types, self::LINK_TYPES)) {
            throw new \InvalidArgumentException('Link-Richtlinie: Dokumenttypen nur html, json, text, markdown, pdf.');
        }
        $links = (int) ($p['maxLinks'] ?? 2);
        $bytes = (int) ($p['maxBytes'] ?? 1_000_000);
        if (count($hosts) > 20 || count($paths) > 10 || $links < 1 || $links > 5 || $bytes < 50_000 || $bytes > 2_000_000) {
            throw new \InvalidArgumentException('Link-Richtlinie: höchstens 20 Hosts, 10 Pfade, 1–5 Links je Eintrag, 50 KB–2 MB je Abruf.');
        }
        return ['enabled' => ($p['enabled'] ?? false) === true && $hosts !== [], 'hosts' => array_values($hosts), 'paths' => array_values($paths), 'types' => $types, 'maxLinks' => $links, 'maxBytes' => $bytes] + $lists + $budgets;
    }

    /** @param array<string,mixed> $s @param array<string,bool> $seen @return array<string,mixed> */
    private static function source(array $s, int $catalogDays, array &$seen): array
    {
        $id = (string) ($s['id'] ?? '');
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $id) !== 1 || isset($seen[$id])) {
            throw new \InvalidArgumentException('Quellen-ID ungültig oder doppelt: ' . mb_substr($id, 0, 40));
        }
        $seen[$id] = true;
        $type = (string) ($s['type'] ?? '');
        if (!in_array($type, self::SOURCE_TYPES, true)) {
            throw new \InvalidArgumentException('Quellentyp ungültig: ' . $id);
        }
        if (!in_array($type, self::RUNTIME_SOURCE_TYPES, true)) {
            throw new \InvalidArgumentException('Quellentyp ' . $type . ' ist noch nicht verfügbar (Quelle ' . $id . '); verfügbar: ' . implode(', ', self::RUNTIME_SOURCE_TYPES));
        }
        $url = (string) ($s['url'] ?? '');
        $lookup = isset($s['lookup']) ? self::lookup((array) $s['lookup'], $type, $url, $id) : null;
        if ($lookup === null && preg_match('/[{}]/', $url) === 1) {
            throw new \InvalidArgumentException('Quellen-URL: Platzhalter {key} nur in Lookup-Quellen: ' . $id);
        }
        $checkUrl = $lookup !== null ? str_replace('{key}', self::LOOKUP_KEYS[$lookup['keyType']], $url) : $url;
        $u = parse_url($checkUrl);
        $host = strtolower((string) ($u['host'] ?? ''));
        if (
            strlen($checkUrl) > 400 || $u === false || ($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['pass']) || isset($u['fragment'])
            || (isset($u['port']) && $u['port'] !== 443) || !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host)
            || preg_match('/(^|\.)(localhost|local|internal|lan|home|corp|intranet)$/', $host)
        ) {
            throw new \InvalidArgumentException('Quellen-URL: nur https, Port 443, öffentlicher Hostname: ' . $id);
        }
        $trust = (string) ($s['trust'] ?? 'unknown');
        if (!in_array($trust, self::TRUST, true)) {
            throw new \InvalidArgumentException('Vertrauensstufe ungültig: ' . $id);
        }
        $days = isset($s['retention_days']) ? self::days($s['retention_days'], 'Aufbewahrung der Quelle') : null;
        if ($days !== null && $days > $catalogDays) {
            throw new \InvalidArgumentException('Aufbewahrung der Quelle darf die des Catalogs nicht überschreiten: ' . $id);
        }
        $r = self::rules((array) ($s['rules'] ?? []), $id);
        if (isset($r['delimiter']) && $type !== 'csv') {
            throw new \InvalidArgumentException('CSV-Trennzeichen nur bei Quellentyp csv: ' . $id);
        }
        $out = ['id' => $id, 'name' => mb_substr(trim((string) ($s['name'] ?? $id)), 0, 80), 'type' => $type, 'url' => $url, 'trust' => $trust,
            'enabled' => ($s['enabled'] ?? false) === true, 'rules' => $r];
        if ($days !== null) {
            $out['retention_days'] = $days;
        }
        if (isset($s['freshness']) && is_array($s['freshness'])) { // quellenspezifische Aktualitätsgrenze (news, historical, events, reglements)
            $kind = (string) ($s['freshness']['kind'] ?? 'news');
            if (!in_array($kind, self::FRESHNESS_KINDS, true)) {
                throw new \InvalidArgumentException('Aktualitätsart ungültig: ' . $id);
            }
            $f = ['kind' => $kind];
            if (isset($s['freshness']['maxAgeDays'])) {
                $m = (int) $s['freshness']['maxAgeDays'];
                if ($m < self::FRESHNESS_MAX_AGE[0] || $m > self::FRESHNESS_MAX_AGE[1]) {
                    throw new \InvalidArgumentException('Aktualitätsgrenze 1–3650 Tage: ' . $id);
                }
                $f['maxAgeDays'] = $m;
            }
            $basis = (string) ($s['freshness']['basis'] ?? '');
            if ($basis !== '') { // Bezugsdatum der Aktualität; verified = letzte erfolgreiche Quellenprüfung (keine inhaltliche Aktualisierung)
                if (!in_array($basis, self::FRESHNESS_BASES, true)) {
                    throw new \InvalidArgumentException('Aktualitätsbezug ungültig: ' . $id);
                }
                $f['basis'] = $basis;
            }
            $sev = (string) ($s['freshness']['severity'] ?? '');
            if ($sev !== '') {
                if (!in_array($sev, self::FRESHNESS_SEVERITIES, true)) {
                    throw new \InvalidArgumentException('Schweregrad der Aktualität ungültig: ' . $id);
                }
                $f['severity'] = $sev;
            }
            if (isset($s['freshness']['season']) && is_array($s['freshness']['season'])) {
                $from = (string) ($s['freshness']['season']['from'] ?? '');
                if (preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $from) !== 1) {
                    throw new \InvalidArgumentException('Saisonbeginn im Format MM-TT: ' . $id);
                }
                $f['season'] = ['from' => $from];
            }
            if (isset($s['freshness']['validityDays'])) {
                $vd = (int) $s['freshness']['validityDays'];
                if ($vd < self::FRESHNESS_VALIDITY[0] || $vd > self::FRESHNESS_VALIDITY[1]) {
                    throw new \InvalidArgumentException('Gültigkeit 1–36500 Tage: ' . $id);
                }
                $f['validityDays'] = $vd;
            }
            if (($f['basis'] ?? '') === 'season' && !isset($f['season'])) {
                throw new \InvalidArgumentException('Saisonbezug braucht season.from (MM-TT): ' . $id);
            }
            $out['freshness'] = $f;
        }
        if ($lookup !== null) {
            $out['lookup'] = $lookup;
        }
        if (isset($s['maxRecords'])) { // F-02: Obergrenze je Quelle und Lauf (Standard am Agent 200, höchstens 500)
            if (!is_int($s['maxRecords']) || $s['maxRecords'] < 1 || $s['maxRecords'] > 500) {
                throw new \InvalidArgumentException('Datensätze je Lauf (maxRecords): ganze Zahl von 1 bis 500: ' . $id);
            }
            $out['maxRecords'] = $s['maxRecords'];
        }
        $attr = trim((string) ($s['attribution'] ?? '')); // Quellenhinweis (Nutzungsbedingungen des Anbieters), wird von Recherchen deterministisch angehängt
        if ($attr !== '') {
            if (mb_strlen($attr) > 300 || preg_match('/[<>\x00-\x1f]/u', $attr) === 1) {
                throw new \InvalidArgumentException('Quellenhinweis: höchstens 300 Zeichen, nur Text: ' . $id);
            }
            $out['attribution'] = $attr;
        }
        if (isset($s['auth'])) { // nur der NAME der Umgebungsvariable am Agent (nie ein Schlüssel); ADR-CATALOG-022
            $au = (array) $s['auth'];
            $sec = (string) ($au['envVar'] ?? '');
            $hd = (string) ($au['header'] ?? 'apiKey');
            if (preg_match('/^[A-Z][A-Z0-9_]{1,30}_API_KEY$/', $sec) !== 1 || !in_array($hd, ['apiKey', 'X-API-Key'], true)) {
                throw new \InvalidArgumentException('API-Schlüssel: Variablenname wie NVD_API_KEY (Endung _API_KEY, Großbuchstaben) und Header apiKey oder X-API-Key: ' . $id);
            }
            $out['auth'] = ['envVar' => $sec, 'header' => $hd];
        }
        if (isset($s['display'])) {
            $out['display'] = self::display((array) $s['display'], $id);
        }
        $terms = trim((string) ($s['terms_url'] ?? ''));
        if ($terms !== '') {
            if (preg_match('#^https://[a-z0-9.-]{3,100}(/[^\s<>"]{0,150})?$#i', $terms) !== 1) {
                throw new \InvalidArgumentException('Nutzungsbedingungen-Adresse: nur https: ' . $id);
            }
            $out['terms_url'] = $terms;
        }
        return $out;
    }

    /**
     * Lookup-Quelle (ADR-CATALOG-016): Anreicherung per Kennung. Nur ein fester Kennungstyp, genau ein Platzhalter {key} im Pfad oder in der Abfrage, Limits.
     * @param array<string,mixed> $l @return array<string,mixed>
     */
    public static function lookup(array $l, string $type, string $url, string $id): array
    {
        $kt = (string) ($l['keyType'] ?? '');
        if ($type !== 'json' || !isset(self::LOOKUP_KEYS[$kt])) {
            throw new \InvalidArgumentException('Lookup-Quelle: Typ json und Kennungstyp ' . implode('/', array_keys(self::LOOKUP_KEYS)) . ' erforderlich: ' . $id);
        }
        $host = (string) (parse_url(str_replace('{key}', 'x', $url), PHP_URL_HOST) ?? '');
        if (substr_count($url, '{key}') !== 1 || preg_match('#^https://[^/?\#]*[{}]#', $url) === 1 || str_contains($host, '{') || preg_match('/[{}]/', str_replace('{key}', '', $url)) === 1) {
            throw new \InvalidArgumentException('Lookup-Quelle: die Adresse braucht genau einen Platzhalter {key} (nicht im Hostnamen): ' . $id);
        }
        $int = static function (mixed $v, int $def, int $min, int $max, string $label) use ($id): int {
            $n = $v === null ? $def : (is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : -1);
            if ($n < $min || $n > $max) {
                throw new \InvalidArgumentException("Lookup-Quelle: {$label} {$min}–{$max}: " . $id);
            }
            return $n;
        };
        $sample = (string) ($l['sample'] ?? '');
        if ($sample !== '' && preg_match(['cve' => '/^CVE-\d{4}-\d{4,7}$/', 'ghsa' => '/^GHSA(-[2-9cfghjmpqrvwx]{4}){3}$/', 'adv' => '/^ADV\d{6}$/'][$kt], $sample) !== 1) {
            throw new \InvalidArgumentException('Lookup-Quelle: Beispielkennung passt nicht zum Kennungstyp: ' . $id);
        }
        return ($sample !== '' ? ['sample' => $sample] : []) + ['keyType' => $kt, 'batch' => $int($l['batch'] ?? null, 1, 1, 50, 'Kennungen je Abruf'), 'maxPerRun' => $int($l['maxPerRun'] ?? null, 20, 1, 500, 'Abrufe je Lauf'),
            'minIntervalMs' => $int($l['minIntervalMs'] ?? null, 1000, 0, 60000, 'Pause in Millisekunden'), 'cacheDays' => $int($l['cacheDays'] ?? null, 7, 1, 30, 'Zwischenspeicher in Tagen'),
            'priority' => $int($l['priority'] ?? null, 50, 1, 100, 'Priorität (1 = zuerst)')] + (($l['stopIfFound'] ?? false) === true ? ['stopIfFound' => true] : []);
    }

    /**
     * Regeln einer Quelle (Feldzuordnung, Filter, Pfad zur Eintragsliste): nur Feldpfade und feste Operatoren, kein Ausdruck, kein Code.
     * @param array<string,mixed> $rules @return array{map:array<string,string>,filter:list<array<string,string>>,items?:string}
     * @throws \InvalidArgumentException
     */
    /**
     * Darstellungsregeln einer Quelle im Recherche-Kontext (reine Daten): Kennzeichen am Titel und Vorlage für die Zusammenfassung.
     * Platzhalter: {summary}, {summary:percent}, {classification}, {classification:percent}, {attr:<name>}; percent = Zahl 0–1 als Prozent.
     * @param array<string,mixed> $d @return array<string,mixed> @throws \InvalidArgumentException
     */
    public static function display(array $d, string $id): array
    {
        $out = [];
        $badge = trim((string) ($d['badge'] ?? ''));
        if ($badge !== '') {
            if (mb_strlen($badge) > 60 || preg_match('/[<>\[\]\x00-\x1f]/u', $badge) === 1) {
                throw new \InvalidArgumentException('Kennzeichen (display.badge): höchstens 60 Zeichen, nur Text: ' . $id);
            }
            $out['badge'] = $badge;
        }
        $tpl = trim((string) ($d['summary'] ?? ''));
        if ($tpl !== '') {
            if (mb_strlen($tpl) > 240 || preg_match('/[<>\x00-\x1f]/u', $tpl) === 1) {
                throw new \InvalidArgumentException('Zusammenfassungsvorlage (display.summary): höchstens 240 Zeichen, nur Text: ' . $id);
            }
            preg_match_all('/\{([^{}]*)\}/', $tpl, $m);
            foreach ($m[1] as $ph) {
                if (preg_match('/^(summary|classification)(:percent)?$|^attr:[a-z][a-z0-9_]{0,19}$/', $ph) !== 1) {
                    throw new \InvalidArgumentException('Unbekannter Platzhalter {' . $ph . '} in display.summary: ' . $id);
                }
            }
            $out['summary'] = $tpl;
        }
        if (($d['hideClassification'] ?? false) === true) {
            $out['hideClassification'] = true;
        }
        if ($out === []) {
            throw new \InvalidArgumentException('display ist leer: ' . $id);
        }
        return $out;
    }

    /** Feldpfad oder bis zu vier Ersatzpfade mit „|“ (erster nichtleerer Wert gilt, z. B. CVSS 3.1 | 4.0 | 3.0 | 2.0). */
    public static function pathOk(string $path): bool
    {
        $alts = explode('|', $path);
        if (count($alts) > 4) {
            return false;
        }
        foreach ($alts as $a) {
            if (preg_match('/^[A-Za-z0-9_:.\[\]-]{1,100}$/', $a) !== 1) {
                return false;
            }
        }
        return true;
    }

    public static function rules(array $rules, string $id = ''): array
    {
        $items = (string) ($rules['items'] ?? '');
        if ($items !== '' && preg_match('/^[A-Za-z0-9_:.\[\]-]{1,100}$/', $items) !== 1) {
            throw new \InvalidArgumentException('Pfad zur Eintragsliste ungültig: ' . $id);
        }
        $delimiter = (string) ($rules['delimiter'] ?? '');
        if ($delimiter !== '' && !in_array($delimiter, self::CSV_DELIMITERS, true)) {
            throw new \InvalidArgumentException('CSV-Trennzeichen ungültig (erlaubt: ' . implode(', ', self::CSV_DELIMITERS) . '): ' . $id);
        }
        $map = [];
        foreach ((array) ($rules['map'] ?? []) as $target => $path) {
            if ((!in_array($target, self::MAP_TARGETS, true) && $target !== 'references' && preg_match('/^attr:[a-z][a-z0-9_]{0,19}$/', (string) $target) !== 1) || !is_string($path) || !self::pathOk($path)) {
                throw new \InvalidArgumentException('Feldzuordnung ungültig (nur Feldpfade): ' . $id);
            }
            $map[$target] = $path;
        }
        $filters = [];
        foreach ((array) ($rules['filter'] ?? []) as $f) {
            $f = (array) $f;
            if (!in_array($f['op'] ?? '', self::FILTER_OPS, true) || !in_array($f['field'] ?? '', ['title', 'summary', 'products', 'classification'], true) || !is_string($f['value'] ?? null) || mb_strlen($f['value']) > 100 || $f['value'] === '') {
                throw new \InvalidArgumentException('Filterregel ungültig: ' . $id);
            }
            $filters[] = ['field' => $f['field'], 'op' => $f['op'], 'value' => $f['value']];
        }
        if (count($filters) > 20 || count($map) > 24) {
            throw new \InvalidArgumentException('Zu viele Regeln: ' . $id);
        }
        return ['map' => $map, 'filter' => $filters] + ($items !== '' ? ['items' => $items] : []) + ($delimiter !== '' ? ['delimiter' => $delimiter] : []) + (($rules['detectLinks'] ?? false) === true ? ['detectLinks' => true] : []);
    }

    private static function days(mixed $v, string $label): int
    {
        if (!is_int($v) && !(is_string($v) && ctype_digit($v))) {
            throw new \InvalidArgumentException($label . ': ganze Zahl 1–730.');
        }
        $n = (int) $v;
        if ($n < 1 || $n > 730) {
            throw new \InvalidArgumentException($label . ': 1–730 Tage.');
        }
        return $n;
    }

    /** Zugangsdaten, Code und Ausführung haben in Catalogs nichts verloren (auch nicht in Unterstrukturen). */
    public static function rejectForbidden(mixed $v, int $depth = 0): void
    {
        if ($depth > 8) {
            throw new \InvalidArgumentException('Struktur zu tief.');
        }
        if (!is_array($v)) {
            return;
        }
        foreach ($v as $k => $x) {
            if (is_string($k) && preg_match(self::FORBIDDEN_KEY, $k) === 1) {
                throw new \InvalidArgumentException('Nicht erlaubtes Feld in Catalog: ' . mb_substr($k, 0, 30));
            }
            self::rejectForbidden($x, $depth + 1);
        }
    }
}
