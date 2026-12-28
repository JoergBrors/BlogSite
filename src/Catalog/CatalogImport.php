<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Import/Export portabler Catalogs (ADR-CATALOG-006): JSON (einzeln/Bundle), OPML, CSV. Ein Import aktiviert nie etwas:
 * Quellen kommen deaktiviert an, Zugangsdaten/Code werden vom Schema abgelehnt. Modi: new, duplicate, update, merge.
 */
final class CatalogImport
{
    public const MODES = ['new' => 'Neu installieren', 'duplicate' => 'Als Kopie anlegen', 'update' => 'Bestehenden aktualisieren', 'merge' => 'Neue Quellen in bestehenden übernehmen'];
    public const FORMATS = ['json' => 'JSON (.catalog.json oder Bundle)', 'opml' => 'OPML (Feed-Sammlung)', 'csv' => 'CSV (url,name,typ,vertrauen)'];

    /**
     * @param array<string,string> $meta id, name (Pflicht bei OPML/CSV)
     * @return list<array<string,mixed>> Rohdefinitionen (noch nicht geprüft)
     * @throws \InvalidArgumentException
     */
    public static function parse(string $raw, string $format, array $meta = []): array
    {
        if (strlen($raw) > 300000) {
            throw new \InvalidArgumentException('Datei zu groß (höchstens 300 KB).');
        }
        if ($format === 'json') {
            $j = json_decode($raw, true);
            if (!is_array($j)) {
                throw new \InvalidArgumentException('Kein gültiges JSON.');
            }
            $list = isset($j['catalogs']) && is_array($j['catalogs']) && array_is_list($j['catalogs']) ? $j['catalogs'] : [$j];
            if (count($list) > 30) {
                throw new \InvalidArgumentException('Bundle: höchstens 30 Catalogs.');
            }
            return array_values(array_filter($list, 'is_array'));
        }
        $id = trim((string) ($meta['id'] ?? ''));
        $name = trim((string) ($meta['name'] ?? ''));
        if ($id === '' || $name === '') {
            throw new \InvalidArgumentException('Für OPML/CSV bitte Catalog-ID und Name angeben.');
        }
        $sources = $format === 'opml' ? self::opmlSources($raw) : ($format === 'csv' ? self::csvSources($raw) : throw new \InvalidArgumentException('Format unbekannt.'));
        if ($sources === []) {
            throw new \InvalidArgumentException('Keine gültigen https-Quellen gefunden.');
        }
        return [['id' => $id, 'name' => $name, 'category' => 'other', 'visibility' => 'public', 'sources' => $sources, 'processing' => [['type' => 'normalize'], ['type' => 'deduplicate']]]];
    }

    /** @return list<array<string,mixed>> */
    private static function opmlSources(string $raw): array
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $raw) === 1) {
            throw new \InvalidArgumentException('OPML mit DOCTYPE/ENTITY wird aus Sicherheitsgründen abgelehnt.');
        }
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($raw, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if ($x === false) {
            throw new \InvalidArgumentException('OPML ist kein gültiges XML.');
        }
        $out = [];
        foreach ($x->xpath('//outline[@xmlUrl]') ?: [] as $o) {
            $out[] = self::source((string) $o['xmlUrl'], (string) ($o['title'] ?: $o['text']), 'rss', 'unknown', count($out));
            if (count($out) >= 50) {
                break;
            }
        }
        return array_values(array_filter($out));
    }

    /** @return list<array<string,mixed>> */
    private static function csvSources(string $raw): array
    {
        $out = [];
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $c = str_getcsv(trim($line), ',', '"', '');
            if (!isset($c[0]) || preg_match('#^https://#', trim($c[0])) !== 1) {
                continue; // Kopfzeile oder ungültig
            }
            $out[] = self::source(trim($c[0]), trim((string) ($c[1] ?? '')), in_array(trim((string) ($c[2] ?? '')), CatalogSchema::SOURCE_TYPES, true) ? trim($c[2]) : 'rss', in_array(trim((string) ($c[3] ?? '')), CatalogSchema::TRUST, true) ? trim($c[3]) : 'unknown', count($out));
            if (count($out) >= 50) {
                break;
            }
        }
        return array_values(array_filter($out));
    }

    /** @return array<string,mixed>|null */
    private static function source(string $url, string $name, string $type, string $trust, int $n): ?array
    {
        if (preg_match('#^https://[^\s<>"]{4,390}$#', $url) !== 1) {
            return null;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        $id = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($host)), '-');
        $id = substr($id, 0, 30) . '-' . ($n + 1);
        return ['id' => ltrim($id, '-0123456789') === '' ? 'src-' . ($n + 1) : $id, 'name' => mb_substr($name !== '' ? $name : $host, 0, 80), 'type' => $type, 'url' => $url, 'trust' => $trust, 'enabled' => false];
    }

    /**
     * Ergebnis eines Imports planen (ohne zu speichern).
     * @param array<string,mixed> $raw Rohdefinition
     * @param ?array<string,mixed> $existing vorhandene Definition (gleiche ID) oder null
     * @param array<string,mixed> $opt newId (für duplicate)
     * @return array{definition:array<string,mixed>,mode:string,diff:list<string>,warnings:list<string>}
     * @throws \InvalidArgumentException
     */
    public static function plan(array $raw, string $mode, ?array $existing, array $opt = []): array
    {
        if (!isset(self::MODES[$mode])) {
            throw new \InvalidArgumentException('Importmodus unbekannt.');
        }
        $in = CatalogSchema::validate($raw);
        foreach ($in['sources'] as &$s) {
            $s['enabled'] = false; // Import aktiviert nie
        }
        unset($s);
        $warn = [];
        if (($in['schemaVersion'] ?? 1) === 2) { // Import aktiviert nie: auch Anreicherungsregeln kommen deaktiviert an
            foreach ($in['enrichment']['rules'] as &$er) {
                $er['enabled'] = false;
            }
            unset($er);
            $warn[] = 'Schema V2: Anreicherungsregeln kommen deaktiviert an und werden erst nach Prüfung im Reiter „Anreicherung“ aktiviert.';
        }
        if ($in['visibility'] === 'private') {
            $warn[] = 'Privater Catalog: Ergebnisse werden nur lokal am Agent verarbeitet, nie auf dem Server gespeichert.';
        }
        if ($mode === 'duplicate') {
            $nid = trim((string) ($opt['newId'] ?? '')) ?: $in['id'] . '-kopie';
            $old = $in['id'];
            $in['id'] = $nid;
            foreach ($in['enrichment']['rules'] ?? [] as $i => $er) { // Verweise auf den eigenen Catalog folgen der neuen ID
                foreach ($er['lookupSources'] ?? [] as $j => $ls) {
                    if ($ls['catalogId'] === $old) {
                        $in['enrichment']['rules'][$i]['lookupSources'][$j]['catalogId'] = $nid;
                    }
                }
            }
            $in['name'] = mb_substr($in['name'] . ' (Kopie)', 0, 80);
            $in = CatalogSchema::validate($in);
            $existing = ($opt['existingForNewId'] ?? null);
        }
        if ($mode === 'new' || $mode === 'duplicate') {
            if ($existing !== null) {
                throw new \InvalidArgumentException('Catalog "' . $in['id'] . '" existiert bereits – Modus „Aktualisieren“, „Zusammenführen“ oder „Kopie“ wählen.');
            }
            return ['definition' => $in, 'mode' => $mode, 'diff' => ['Neuer Catalog mit ' . count($in['sources']) . ' Quellen (alle deaktiviert).'], 'warnings' => $warn];
        }
        if ($existing === null) {
            throw new \InvalidArgumentException('Catalog "' . $in['id'] . '" existiert nicht – Modus „Neu installieren“ wählen.');
        }
        $byId = [];
        foreach ($existing['sources'] ?? [] as $s) {
            $byId[$s['id']] = $s;
        }
        $urls = array_column($existing['sources'] ?? [], 'id', 'url');
        if ($mode === 'merge') {
            $def = $existing;
            $added = [];
            foreach ($in['sources'] as $s) {
                if (isset($urls[$s['url']])) {
                    continue;
                }
                $base = $s['id'];
                for ($i = 2; isset($byId[$s['id']]); $i++) {
                    $s['id'] = substr($base, 0, 36) . '-' . $i;
                }
                $byId[$s['id']] = $s;
                $def['sources'][] = $s;
                $added[] = $s['name'];
            }
            return ['definition' => CatalogSchema::validate($def), 'mode' => $mode, 'diff' => $added ? ['Neue Quellen (deaktiviert): ' . implode(', ', $added)] : ['Keine neuen Quellen.'], 'warnings' => $warn];
        }
        // update: Quellen mit gleicher ID behalten ihren Aktiv-Status, neue starten deaktiviert
        foreach ($in['sources'] as &$s) {
            if (isset($byId[$s['id']])) {
                $s['enabled'] = (bool) ($byId[$s['id']]['enabled'] ?? false);
            }
        }
        unset($s);
        return ['definition' => $in, 'mode' => $mode, 'diff' => self::diff($existing, $in), 'warnings' => $warn];
    }

    /** @param array<string,mixed> $a bisher @param array<string,mixed> $b neu @return list<string> */
    public static function diff(array $a, array $b): array
    {
        $out = [];
        foreach (['name' => 'Name', 'category' => 'Kategorie', 'visibility' => 'Sichtbarkeit', 'retention_days' => 'Aufbewahrung (Tage)', 'history_days' => 'Historie (Tage)'] as $k => $l) {
            if (($a[$k] ?? null) !== ($b[$k] ?? null)) {
                $out[] = $l . ': ' . (string) ($a[$k] ?? '–') . ' → ' . (string) ($b[$k] ?? '–');
            }
        }
        $sa = array_column($a['sources'] ?? [], null, 'id');
        $sb = array_column($b['sources'] ?? [], null, 'id');
        foreach (array_diff_key($sb, $sa) as $s) {
            $out[] = 'Quelle neu: ' . $s['name'] . ' (' . $s['url'] . ')';
        }
        foreach (array_diff_key($sa, $sb) as $s) {
            $out[] = 'Quelle entfällt: ' . $s['name'];
        }
        foreach (array_intersect_key($sb, $sa) as $id => $s) {
            foreach (['url' => 'Adresse', 'type' => 'Typ', 'trust' => 'Vertrauen'] as $k => $l) {
                if (($sa[$id][$k] ?? null) !== ($s[$k] ?? null)) {
                    $out[] = 'Quelle ' . $s['name'] . ' – ' . $l . ': ' . (string) ($sa[$id][$k] ?? '–') . ' → ' . (string) ($s[$k] ?? '–');
                }
            }
            if (json_encode($sa[$id]['rules'] ?? []) !== json_encode($s['rules'] ?? [])) {
                $out[] = 'Quelle ' . $s['name'] . ' – Regeln geändert';
            }
        }
        if (json_encode($a['processing'] ?? []) !== json_encode($b['processing'] ?? [])) {
            $out[] = 'Verarbeitungsschritte geändert';
        }
        if (($a['schemaVersion'] ?? 1) !== ($b['schemaVersion'] ?? 1)) {
            $out[] = 'Schema-Version: ' . (string) ($a['schemaVersion'] ?? 1) . ' → ' . (string) ($b['schemaVersion'] ?? 1);
        }
        if (json_encode($a['enrichment'] ?? null) !== json_encode($b['enrichment'] ?? null)) {
            $out[] = 'Anreicherungsregeln: ' . count($a['enrichment']['rules'] ?? []) . ' → ' . count($b['enrichment']['rules'] ?? []);
        }
        return $out ?: ['Keine inhaltlichen Änderungen.'];
    }

    /** @param array<string,mixed> $def */
    public static function toOpml(array $def): string
    {
        $o = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<opml version="2.0"><head><title>' . htmlspecialchars((string) $def['name'], ENT_XML1 | ENT_QUOTES) . '</title></head><body>' . "\n";
        foreach ($def['sources'] ?? [] as $s) {
            if (in_array($s['type'], ['rss', 'atom'], true)) {
                $o .= '<outline type="rss" text="' . htmlspecialchars((string) $s['name'], ENT_XML1 | ENT_QUOTES) . '" title="' . htmlspecialchars((string) $s['name'], ENT_XML1 | ENT_QUOTES) . '" xmlUrl="' . htmlspecialchars((string) $s['url'], ENT_XML1 | ENT_QUOTES) . '"/>' . "\n";
            }
        }
        return $o . '</body></opml>' . "\n";
    }

    /** @param array<string,mixed> $def */
    public static function toCsv(array $def): string
    {
        $f = fopen('php://temp', 'w+');
        fputcsv($f, ['url', 'name', 'typ', 'vertrauen'], ',', '"', '');
        foreach ($def['sources'] ?? [] as $s) {
            fputcsv($f, [self::csvSafe((string) $s['url']), self::csvSafe((string) $s['name']), $s['type'], $s['trust']], ',', '"', '');
        }
        rewind($f);
        return (string) stream_get_contents($f);
    }

    /** Schutz vor CSV-/Formel-Injektion in Tabellenkalkulationen. */
    private static function csvSafe(string $v): string
    {
        return preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'" . $v : $v;
    }
}
