<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Faktenschemas als Catalog-Daten (ADR-CATALOG-031, M7): welche strukturierten Fakten aus welchen Tabellen gelesen werden. Reine Daten – kein Code, keine
 * Zugangsdaten, kein Skript; der Agent interpretiert sie mit den festen Adaptern html.table/pdf.table. Jede Angabe wird streng begrenzt.
 */
final class FactSchemas
{
    public const DATA_CLASSES = ['news', 'history', 'event', 'regulation', 'document', 'fact'];
    public const KINDS = ['html.table', 'pdf.table'];
    public const TYPES = ['string', 'integer', 'decimal', 'boolean', 'date', 'datetime', 'duration', 'url', 'enum'];
    private const NAME = '/^[a-z][a-z0-9_]{0,39}$/';
    /** Erlaubte Schlüssel je Ebene – einzige Quelle für Validator UND Capability-Schemas (nicht Unterstütztes wird abgelehnt, nie still ignoriert). */
    public const SCHEMA_KEYS = ['type', 'schemaVersion', 'dataClass', 'naturalKey', 'fields', 'validity', 'effectiveField', 'extract', 'freshness'];
    public const FIELD_KEYS = ['name', 'type', 'required', 'values', 'normalize'];
    public const VALIDITY_KEYS = ['fromField', 'untilField'];
    public const EXTRACT_KEYS = ['kind', 'urlMatch', 'sourceIds', 'select', 'columns', 'constants', 'locale', 'skipRowIf', 'headerStart', 'page'];
    public const SELECT_KEYS = ['id', 'class', 'heading', 'index', 'headerHas', 'headerHasAny', 'headingAny', 'minColumns'];
    public const COLUMN_KEYS = ['name', 'from', 'loose', 'position', 'join', 'separator', 'transform'];
    public const TRANSFORM_OPS = ['trim', 'collapse_space', 'lower', 'upper', 'replace', 'strip_prefix', 'strip_suffix', 'extract'];
    /** Parameter je Transformationsart (Objektform); einfache Arten sind Zeichenketten. */
    public const TRANSFORM_PARAMS = ['replace' => ['find', 'with'], 'strip_prefix' => ['value'], 'strip_suffix' => ['value'], 'extract' => ['pattern', 'group']];
    public const FRESHNESS_KEYS = ['maxAgeDays', 'severity'];
    public const FRESHNESS_SEVERITIES = ['warning', 'error', 'critical'];
    /** Feldnormalisierung für Zeichenfelder (Agent und Server wenden dieselben Schritte an; idempotent). */
    public const NORMALIZE_OPS = ['trim', 'collapse_space', 'lower', 'upper'];
    /** Adapter je Extraktionsart (Agent-Registry `agent/src/adapters/registry.mjs`). */
    public const ADAPTER_OF = ['html.table' => 'html.table', 'pdf.table' => 'pdf.table'];

    /** @param array<mixed> $a @param list<string> $allowed */
    public static function only(array $a, array $allowed, string $where): void
    {
        foreach (array_keys($a) as $k) {
            if (!in_array($k, $allowed, true)) {
                throw new \InvalidArgumentException($where . ': Feld „' . mb_substr((string) $k, 0, 40) . '“ wird nicht unterstützt (erlaubt: ' . implode(', ', $allowed) . ').');
            }
        }
    }

    /** Normalisierung eines Textwerts; gleiche Schritte wie agent/src/catalog/adapters/html-table.mjs. @param list<string> $ops */
    /** @return list<string|array<string,mixed>> */
    public static function transform(mixed $raw, string $where): array
    {
        if (!is_array($raw) || $raw === [] || count($raw) > 6) {
            throw new \InvalidArgumentException('Faktenschema ' . $where . ': transform braucht 1–6 Schritte.');
        }
        $out = [];
        foreach ($raw as $t) {
            $op = is_array($t) ? (string) ($t['op'] ?? '') : (is_string($t) ? $t : '');
            if (!in_array($op, self::TRANSFORM_OPS, true)) {
                throw new \InvalidArgumentException('Faktenschema ' . $where . ': transform-Schritt ' . mb_substr($op, 0, 30) . ' nicht unterstützt.');
            }
            if (!isset(self::TRANSFORM_PARAMS[$op])) {
                $out[] = $op;
                continue;
            }
            $t = is_array($t) ? $t : [];
            self::only($t, array_merge(['op'], self::TRANSFORM_PARAMS[$op]), 'Faktenschema ' . $where . ' transform ' . $op);
            $o = ['op' => $op];
            foreach (self::TRANSFORM_PARAMS[$op] as $p) {
                if (!isset($t[$p])) {
                    if ($p === 'group' || $p === 'with') {
                        continue;
                    }
                    throw new \InvalidArgumentException('Faktenschema ' . $where . ': transform ' . $op . ' braucht ' . $p . '.');
                }
                $v = $t[$p];
                $ok = $p === 'group' ? (is_int($v) && $v >= 0 && $v <= 9) : (is_string($v) && mb_strlen($v) <= ($p === 'pattern' ? 80 : 40) && ($v !== '' || $p === 'with'));
                if ($ok && $p === 'pattern' && @preg_match('/' . str_replace('/', '\\/', $v) . '/u', '') === false) {
                    $ok = false;
                }
                if (!$ok) {
                    throw new \InvalidArgumentException('Faktenschema ' . $where . ': transform ' . $op . '.' . $p . ' ungültig.');
                }
                $o[$p] = $v;
            }
            $out[] = $o;
        }
        return $out;
    }

    public static function normalizeText(string $v, array $ops): string
    {
        foreach ($ops as $op) {
            $v = match ($op) {
                'trim' => trim($v),
                'collapse_space' => trim((string) preg_replace('/[\s\x{00a0}]+/u', ' ', $v)),
                'lower' => mb_strtolower($v),
                'upper' => mb_strtoupper($v),
                default => $v,
            };
        }
        return $v;
    }

    /**
     * @param mixed $raw @return list<array<string,mixed>>
     * @throws \InvalidArgumentException
     */
    public static function validate(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > 10) {
            throw new \InvalidArgumentException('Faktenschemas: Liste mit höchstens 10 Einträgen.');
        }
        $out = [];
        $seen = [];
        foreach ($raw as $s) {
            $s = is_array($s) ? $s : [];
            self::only($s, self::SCHEMA_KEYS, 'Faktenschema ' . mb_substr((string) ($s['type'] ?? '?'), 0, 40));
            $type = (string) ($s['type'] ?? '');
            if (preg_match(self::NAME, $type) !== 1 || isset($seen[$type])) {
                throw new \InvalidArgumentException('Faktenschema: Typ ungültig oder doppelt: ' . mb_substr($type, 0, 40));
            }
            $seen[$type] = true;
            $ver = filter_var($s['schemaVersion'] ?? 1, FILTER_VALIDATE_INT);
            if ($ver === false || $ver < 1 || $ver > 99) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': schemaVersion 1–99.');
            }
            $class = (string) ($s['dataClass'] ?? 'fact');
            if (!in_array($class, self::DATA_CLASSES, true)) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': dataClass ungültig.');
            }
            $fields = self::fields($type, $s['fields'] ?? null);
            $names = array_column($fields, 'name');
            $key = array_values(array_unique(array_map('strval', (array) ($s['naturalKey'] ?? []))));
            if ($key === [] || count($key) > 6 || array_diff($key, $names)) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': naturalKey braucht 1–6 vorhandene Felder.');
            }
            $req = array_column(array_filter($fields, static fn($f) => $f['required']), 'name');
            if (array_diff($key, $req)) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': Schlüsselfelder müssen Pflichtfelder sein.');
            }
            $item = ['type' => $type, 'schemaVersion' => $ver, 'dataClass' => $class, 'naturalKey' => $key, 'fields' => $fields];
            $byName = array_column($fields, 'type', 'name');
            if (isset($s['validity'])) {
                self::only((array) $s['validity'], self::VALIDITY_KEYS, 'Faktenschema ' . $type . ' validity');
                $v = [];
                foreach (['fromField', 'untilField'] as $k) {
                    if (isset($s['validity'][$k])) {
                        if (!isset($byName[$s['validity'][$k]]) || $byName[$s['validity'][$k]] !== 'date') {
                            throw new \InvalidArgumentException('Faktenschema ' . $type . ': validity.' . $k . ' muss ein Datumsfeld sein.');
                        }
                        $v[$k] = (string) $s['validity'][$k];
                    }
                }
                $item['validity'] = $v;
            }
            if (isset($s['effectiveField'])) {
                if (!in_array($byName[$s['effectiveField']] ?? '', ['date', 'datetime'], true)) {
                    throw new \InvalidArgumentException('Faktenschema ' . $type . ': effectiveField muss Datum/Zeit sein.');
                }
                $item['effectiveField'] = (string) $s['effectiveField'];
            }
            if (isset($s['freshness'])) {
                $fr = is_array($s['freshness']) ? $s['freshness'] : [];
                self::only($fr, self::FRESHNESS_KEYS, 'Faktenschema ' . $type . ' freshness');
                $age = filter_var($fr['maxAgeDays'] ?? null, FILTER_VALIDATE_INT);
                $sev = (string) ($fr['severity'] ?? 'warning');
                if ($age === false || $age < 1 || $age > 3650 || !in_array($sev, self::FRESHNESS_SEVERITIES, true)) {
                    throw new \InvalidArgumentException('Faktenschema ' . $type . ': freshness braucht maxAgeDays 1–3650 und severity warning|error|critical.');
                }
                $item['freshness'] = ['maxAgeDays' => $age, 'severity' => $sev];
            }
            if (isset($s['extract'])) {
                $item['extract'] = self::extract($type, (array) $s['extract'], $fields);
            }
            $out[] = $item;
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private static function fields(string $type, mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > 40) {
            throw new \InvalidArgumentException('Faktenschema ' . $type . ': 1–40 Felder.');
        }
        $out = [];
        $seen = [];
        foreach ($raw as $f) {
            $f = is_array($f) ? $f : [];
            self::only($f, self::FIELD_KEYS, 'Faktenschema ' . $type . ' Feld ' . mb_substr((string) ($f['name'] ?? '?'), 0, 40));
            $n = (string) ($f['name'] ?? '');
            $t = (string) ($f['type'] ?? 'string');
            if (preg_match(self::NAME, $n) !== 1 || isset($seen[$n]) || !in_array($t, self::TYPES, true)) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': Feld ungültig oder doppelt: ' . mb_substr($n, 0, 40));
            }
            $seen[$n] = true;
            $fd = ['name' => $n, 'type' => $t, 'required' => ($f['required'] ?? false) === true];
            if (isset($f['values']) && $t !== 'enum') {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': values nur bei Typ enum (Feld ' . $n . ').');
            }
            if (isset($f['normalize'])) {
                $ops = array_values(array_unique(array_map('strval', (array) $f['normalize'])));
                if ($t !== 'string' || $ops === [] || array_diff($ops, self::NORMALIZE_OPS)) {
                    throw new \InvalidArgumentException('Faktenschema ' . $type . ': normalize nur bei Typ string mit ' . implode(', ', self::NORMALIZE_OPS) . ' (Feld ' . $n . ').');
                }
                $fd['normalize'] = $ops;
            }
            if ($t === 'enum') {
                $vals = array_values(array_unique(array_map('strval', (array) ($f['values'] ?? []))));
                if ($vals === [] || count($vals) > 50 || max(array_map('mb_strlen', $vals)) > 60) {
                    throw new \InvalidArgumentException('Faktenschema ' . $type . ': enum ' . $n . ' braucht 1–50 kurze Werte.');
                }
                $fd['values'] = $vals;
            }
            $out[] = $fd;
        }
        return $out;
    }

    /** @param array<string,mixed> $e @param list<array<string,mixed>> $fields @return array<string,mixed> */
    private static function extract(string $type, array $e, array $fields): array
    {
        self::only($e, self::EXTRACT_KEYS, 'Faktenschema ' . $type . ' extract');
        $kind = (string) ($e['kind'] ?? '');
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Faktenschema ' . $type . ': extract.kind nur ' . implode(', ', self::KINDS) . '.');
        }
        $names = array_column($fields, 'name');
        $out = ['kind' => $kind];
        if (isset($e['urlMatch'])) {
            $rx = (string) $e['urlMatch'];
            if ($rx === '' || strlen($rx) > 200 || preg_match('/[\x00-\x1f]/', $rx) === 1 || @preg_match('~' . str_replace('~', '\~', $rx) . '~', '') === false) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': urlMatch ist kein gültiger Ausdruck (höchstens 200 Zeichen).');
            }
            $out['urlMatch'] = $rx;
        }
        if (isset($e['sourceIds'])) {
            $ids = array_values(array_unique(array_map('strval', (array) $e['sourceIds'])));
            foreach ($ids as $id) {
                if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $id) !== 1) {
                    throw new \InvalidArgumentException('Faktenschema ' . $type . ': sourceIds ungültig.');
                }
            }
            $out['sourceIds'] = array_slice($ids, 0, 20);
        }
        $sel = [];
        if ($kind === 'pdf.table' && !empty($e['select'])) {
            throw new \InvalidArgumentException('Faktenschema ' . $type . ': select gilt nur für html.table (PDF: page, headerStart, skipRowIf).');
        }
        if ($kind === 'html.table' && isset($e['page'])) {
            throw new \InvalidArgumentException('Faktenschema ' . $type . ': page gilt nur für pdf.table.');
        }
        foreach ((array) ($e['select'] ?? []) as $k => $v) {
            if (in_array($k, ['id', 'class', 'heading'], true) && is_string($v) && $v !== '' && mb_strlen($v) <= 100) {
                $sel[$k] = $v;
            } elseif ($k === 'index' && is_int($v) && $v >= 0 && $v < 100) {
                $sel[$k] = $v;
            } elseif ($k === 'minColumns' && is_int($v) && $v >= 1 && $v <= 60) {
                $sel[$k] = $v;
            } elseif (in_array($k, ['headerHas', 'headerHasAny', 'headingAny'], true) && is_array($v) && $v !== [] && count($v) <= 10 && array_reduce($v, static fn($c, $x) => $c && is_string($x) && $x !== '' && mb_strlen($x) <= 60, true)) {
                $sel[$k] = array_values($v);
            } else {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': select.' . (string) $k . ' ungültig.');
            }
        }
        $out['select'] = $sel;
        $cols = [];
        foreach ((array) ($e['columns'] ?? []) as $c) {
            $c = is_array($c) ? $c : [];
            self::only($c, self::COLUMN_KEYS, 'Faktenschema ' . $type . ' Spalte');
            $n = (string) ($c['name'] ?? '');
            if (!in_array($n, $names, true)) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': Spalte verweist auf unbekanntes Feld ' . mb_substr($n, 0, 40) . '.');
            }
            $from = array_slice(array_values(array_filter(array_map('strval', (array) ($c['from'] ?? [])), static fn($x) => $x !== '' && mb_strlen($x) <= 80)), 0, 10);
            $col = ['name' => $n, 'from' => $from] + (($c['loose'] ?? false) === true ? ['loose' => true] : []);
            if (isset($c['position'])) {
                if (!is_int($c['position']) || $c['position'] < 1 || $c['position'] > 60 || isset($c['join'])) {
                    throw new \InvalidArgumentException('Faktenschema ' . $type . ': Spalte ' . $n . ': position 1–60 (nicht zusammen mit join).');
                }
                $col['position'] = $c['position'];
            }
            if (isset($c['join'])) {
                $j = is_array($c['join']) ? array_values($c['join']) : [];
                $ft = '';
                foreach ($fields as $fd) {
                    if (($fd['name'] ?? '') === $n) {
                        $ft = (string) ($fd['type'] ?? '');
                    }
                }
                if (count($j) < 2 || count($j) > 6 || $ft !== 'string' || array_reduce($j, static fn($ok, $r) => $ok && ((is_int($r) && $r >= 1 && $r <= 60) || (is_string($r) && $r !== '' && mb_strlen($r) <= 80)), true) !== true) {
                    throw new \InvalidArgumentException('Faktenschema ' . $type . ': Spalte ' . $n . ': join braucht 2–6 Spaltenpositionen (1–60) oder Kopfnamen und ein string-Feld.');
                }
                $col['join'] = $j;
            }
            if (isset($c['separator'])) {
                if (!isset($c['join']) || !is_string($c['separator']) || mb_strlen($c['separator']) > 5) {
                    throw new \InvalidArgumentException('Faktenschema ' . $type . ': Spalte ' . $n . ': separator (≤ 5 Zeichen) nur mit join.');
                }
                $col['separator'] = $c['separator'];
            }
            if (isset($c['transform'])) {
                $col['transform'] = self::transform($c['transform'], $type . ' Spalte ' . $n);
            }
            $cols[] = $col;
        }
        if ($cols === [] || count($cols) > 40) {
            throw new \InvalidArgumentException('Faktenschema ' . $type . ': extract.columns braucht 1–40 Spalten.');
        }
        $out['columns'] = $cols;
        $consts = [];
        foreach ((array) ($e['constants'] ?? []) as $k => $v) {
            if (!in_array($k, $names, true) || !(is_string($v) || is_int($v) || is_float($v) || is_bool($v)) || (is_string($v) && mb_strlen($v) > 200)) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': constants.' . (string) $k . ' ungültig.');
            }
            $consts[$k] = $v;
        }
        if ($consts) {
            $out['constants'] = $consts;
        }
        if (isset($e['locale'])) {
            if (!in_array($e['locale'], ['auto', 'de', 'en'], true)) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': locale auto, de oder en.');
            }
            $out['locale'] = (string) $e['locale'];
        }
        foreach (['skipRowIf' => 200, 'headerStart' => 80] as $k => $max) {
            if (isset($e[$k])) {
                $v = (string) $e[$k];
                if ($v === '' || mb_strlen($v) > $max || ($k === 'skipRowIf' && @preg_match('~' . str_replace('~', '\~', $v) . '~i', '') === false)) {
                    throw new \InvalidArgumentException('Faktenschema ' . $type . ': ' . $k . ' ungültig.');
                }
                $out[$k] = $v;
            }
        }
        if (isset($e['page'])) {
            $p = filter_var($e['page'], FILTER_VALIDATE_INT);
            if ($p === false || $p < 1 || $p > 100) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': page 1–100.');
            }
            $out['page'] = $p;
        }
        return $out;
    }
}
