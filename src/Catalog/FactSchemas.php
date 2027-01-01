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
            $n = (string) ($f['name'] ?? '');
            $t = (string) ($f['type'] ?? 'string');
            if (preg_match(self::NAME, $n) !== 1 || isset($seen[$n]) || !in_array($t, self::TYPES, true)) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': Feld ungültig oder doppelt: ' . mb_substr($n, 0, 40));
            }
            $seen[$n] = true;
            $fd = ['name' => $n, 'type' => $t, 'required' => ($f['required'] ?? false) === true];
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
        foreach ((array) ($e['select'] ?? []) as $k => $v) {
            if (in_array($k, ['id', 'class', 'heading'], true) && is_string($v) && $v !== '' && mb_strlen($v) <= 100) {
                $sel[$k] = $v;
            } elseif ($k === 'index' && is_int($v) && $v >= 0 && $v < 100) {
                $sel[$k] = $v;
            } elseif ($k === 'headerHas' && is_array($v) && count($v) <= 10 && array_reduce($v, static fn($c, $x) => $c && is_string($x) && mb_strlen($x) <= 60, true)) {
                $sel[$k] = array_values($v);
            } else {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': select.' . (string) $k . ' ungültig.');
            }
        }
        $out['select'] = $sel;
        $cols = [];
        foreach ((array) ($e['columns'] ?? []) as $c) {
            $c = is_array($c) ? $c : [];
            $n = (string) ($c['name'] ?? '');
            if (!in_array($n, $names, true)) {
                throw new \InvalidArgumentException('Faktenschema ' . $type . ': Spalte verweist auf unbekanntes Feld ' . mb_substr($n, 0, 40) . '.');
            }
            $from = array_slice(array_values(array_filter(array_map('strval', (array) ($c['from'] ?? [])), static fn($x) => $x !== '' && mb_strlen($x) <= 80)), 0, 10);
            $cols[] = ['name' => $n, 'from' => $from] + (($c['loose'] ?? false) === true ? ['loose' => true] : []);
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
