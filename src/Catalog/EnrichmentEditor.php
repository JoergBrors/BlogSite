<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Bearbeitung der Anreicherungsregeln aus der Oberfläche (ADR-CATALOG-024). Reine Funktionen auf der Definition: dasselbe Modell wie der JSON-Reiter.
 * Jede Änderung wird vor dem Speichern vom V2-Validator geprüft (Hosts, Grenzen, Zyklen); gespeichert wird als neue Catalog-Version.
 */
final class EnrichmentEditor
{
    private const LINES = '/\R/';

    /** @return list<string> */
    private static function lines(mixed $v): array
    {
        return array_values(array_filter(array_map('trim', preg_split(self::LINES, (string) $v) ?: []), static fn($x) => $x !== ''));
    }

    /**
     * Vorlagen der Lookup-Bibliothek (catalogs/enrichment-templates/*.json): vorkonfigurierte Regelbausteine für den Assistenten.
     * @return list<array{id:string,title:string,subtitle:string,icon:string,available:bool,note:string,rule:array<string,mixed>}>
     */
    public static function library(): array
    {
        $out = [];
        foreach (glob(dirname(__DIR__, 2) . '/catalogs/enrichment-templates/*.json') ?: [] as $f) {
            $t = json_decode((string) file_get_contents($f), true);
            if (is_array($t) && isset($t['id'], $t['title'], $t['rule'])) {
                $out[] = ['id' => (string) $t['id'], 'title' => (string) $t['title'], 'subtitle' => (string) ($t['subtitle'] ?? ''), 'icon' => (string) ($t['icon'] ?? ''), 'available' => !empty($t['available']), 'note' => (string) ($t['note'] ?? ''), 'rule' => (array) $t['rule']];
            }
        }
        usort($out, static fn($a, $b) => [$b['available'], $a['title']] <=> [$a['available'], $b['title']]);
        return $out;
    }

    /** @param array<string,mixed> $in rohe Formulardaten @return array<string,mixed> Regel (noch ungeprüft) */
    public static function buildRule(array $in): array
    {
        $type = (string) ($in['type'] ?? '');
        $lookupField = $type === 'legacy_lookup_ghsa' ? 'identifiers.ghsa' : ($type === 'legacy_lookup_adv' ? 'identifiers.adv' : 'identifiers.cve');
        $type = in_array($type, ['legacy_lookup_ghsa', 'legacy_lookup_adv'], true) ? 'legacy_lookup' : $type;
        $hosts = self::lines($in['hosts'] ?? '');
        $http = ['method' => 'GET', 'allowedHosts' => $hosts, 'allowedContentTypes' => $type === 'json_api' ? ['application/json'] : ['text/html'], 'maxBytes' => (int) ($in['maxBytes'] ?? 500000), 'timeoutSeconds' => (int) ($in['timeout'] ?? 20), 'maxRedirects' => (int) ($in['maxRedirects'] ?? 2)];
        $r = ['id' => trim((string) ($in['rule_id'] ?? '')), 'name' => trim((string) ($in['name'] ?? '')), 'type' => $type, 'enabled' => false,
            'input' => ['field' => trim((string) ($in['field'] ?? '')) !== '' ? trim((string) $in['field']) : ($type === 'article_url' ? 'canonical_url' : ($type === 'reference_url' ? 'references' : $lookupField))]];
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', (string) ($in['profile_id'] ?? '')) === 1 && (int) ($in['profile_version'] ?? 0) > 0) {
            $r['profile'] = ['id' => (string) $in['profile_id'], 'version' => (int) $in['profile_version']];
        }
        $src = array_values(array_filter((array) ($in['sourceIds'] ?? []), 'is_string'));
        if ($src) {
            $r['sourceIds'] = $src;
        }
        $dep = array_values(array_filter((array) ($in['dependsOn'] ?? []), 'is_string'));
        if ($dep) {
            $r['dependsOn'] = $dep;
        }
        if (($in['when_field'] ?? '') !== '' && ($in['when_op'] ?? '') !== '') {
            $r['when'] = ['field' => (string) $in['when_field'], 'operator' => (string) $in['when_op']] + (($in['when_value'] ?? '') !== '' ? ['value' => (string) $in['when_value']] : []);
        }
        $r['limits'] = ['maxPerRun' => (int) ($in['maxPerRun'] ?? 30), 'cacheDays' => (int) ($in['cacheDays'] ?? 7), 'minIntervalMs' => (int) ($in['minIntervalMs'] ?? 2000)];
        $r['output'] = ['target' => 'enrichment.' . trim((string) ($in['target'] ?? '')), 'includeProvenance' => true, 'persistRawBody' => false];
        if ($type === 'legacy_lookup') {
            $r['lookupSources'] = [];
            foreach (self::lines($in['lookups'] ?? '') as $l) {
                [$c, $s] = array_pad(explode('/', $l, 2), 2, '');
                $r['lookupSources'][] = ['catalogId' => $c, 'sourceId' => $s];
            }
            $strategy = (string) ($in['lookupStrategy'] ?? 'all');
            if ($strategy !== 'all') { // Standard wird nicht gespeichert; Ungültiges lehnt das Schema ab
                $r['lookupStrategy'] = $strategy;
            }
            unset($r['limits']['minIntervalMs']);
            return $r;
        }
        $r['http'] = $http;
        if ($type === 'json_api') {
            $r['url'] = trim((string) ($in['url'] ?? ''));
            $map = [];
            foreach (self::lines($in['map'] ?? '') as $l) {
                [$k, $p] = array_pad(array_map('trim', explode('=', $l, 2)), 2, '');
                if ($k !== '') {
                    $map[$k] = $p;
                }
            }
            $r['rules'] = ['items' => trim((string) ($in['items'] ?? '')), 'map' => $map];
            $pm = (string) ($in['pg_mode'] ?? '');
            if ($pm !== '') { // ohne Auswahl: keine Pagination (erste Seite, höchstens 5 Ergebnisse)
                $pg = ['mode' => $pm];
                foreach (['param' => 'pg_param', 'sizeParam' => 'pg_size_param', 'cursorPath' => 'pg_cursor_path'] as $k => $f) {
                    if (trim((string) ($in[$f] ?? '')) !== '') {
                        $pg[$k] = trim((string) $in[$f]);
                    }
                }
                foreach (['maxPages' => 'pg_max_pages', 'maxResults' => 'pg_max_results', 'size' => 'pg_size'] as $k => $f) {
                    if (trim((string) ($in[$f] ?? '')) !== '') {
                        $pg[$k] = (int) $in[$f];
                    }
                }
                $r['pagination'] = $pg;
            }
            return $r;
        }
        $ex = (array) ($in['extract'] ?? []);
        $r['extract'] = ['title' => in_array('title', $ex, true), 'description' => in_array('description', $ex, true), 'articleBody' => in_array('articleBody', $ex, true), 'author' => in_array('author', $ex, true),
            'publishedAt' => in_array('publishedAt', $ex, true), 'updatedAt' => in_array('updatedAt', $ex, true), 'references' => in_array('references', $ex, true),
            'identifiers' => array_values(array_filter((array) ($in['identifiers'] ?? []), 'is_string'))];
        return $r;
    }

    /**
     * @param array<string,mixed> $def V2-Definition @param array<string,mixed> $args op: add|replace|toggle|delete|duplicate|up|down|switch
     * @return array<string,mixed> geprüfte Definition @throws \InvalidArgumentException
     */
    public static function apply(array $def, string $op, array $args): array
    {
        if ((int) ($def['schemaVersion'] ?? 1) !== 2) {
            throw new \InvalidArgumentException('Anreicherung gibt es nur in Catalogs mit SchemaVersion 2. Lege zuerst eine V2-Kopie an.');
        }
        $en = &$def['enrichment'];
        $en['rules'] = array_values((array) ($en['rules'] ?? []));
        $id = (string) ($args['id'] ?? '');
        $idx = null;
        foreach ($en['rules'] as $i => $r) {
            if ($r['id'] === $id) {
                $idx = $i;
            }
        }
        if (in_array($op, ['toggle', 'delete', 'duplicate', 'up', 'down', 'replace'], true) && $idx === null) {
            throw new \InvalidArgumentException('Regel unbekannt.');
        }
        switch ($op) {
            case 'switch':
                $en['enabled'] = ($args['on'] ?? false) === true;
                break;
            case 'add':
                $new = (array) $args['rule'];
                foreach ($en['rules'] as $r) {
                    if ($r['id'] === ($new['id'] ?? '')) {
                        throw new \InvalidArgumentException('Regel-ID existiert bereits.');
                    }
                }
                $en['rules'][] = $new;
                break;
            case 'replace':
                $en['rules'][$idx] = (array) $args['rule'] + ['enabled' => (bool) $en['rules'][$idx]['enabled']];
                break;
            case 'toggle':
                $en['rules'][$idx]['enabled'] = !$en['rules'][$idx]['enabled'];
                break;
            case 'delete':
                foreach ($en['rules'] as $r) {
                    if (in_array($id, (array) ($r['dependsOn'] ?? []), true)) {
                        throw new \InvalidArgumentException('Regel „' . $r['id'] . '“ hängt von ihr ab; entferne zuerst die Abhängigkeit.');
                    }
                }
                array_splice($en['rules'], $idx, 1);
                break;
            case 'duplicate':
                $copy = $en['rules'][$idx];
                $n = 2;
                while (in_array($id . '-' . $n, array_column($en['rules'], 'id'), true)) {
                    $n++;
                }
                $copy['id'] = substr($id, 0, 35) . '-' . $n;
                $copy['name'] = substr((string) $copy['name'], 0, 100) . ' (Kopie)';
                $copy['enabled'] = false;
                $en['rules'][] = $copy;
                break;
            case 'up':
            case 'down':
                $j = $op === 'up' ? $idx - 1 : $idx + 1;
                if (isset($en['rules'][$j])) {
                    [$en['rules'][$idx], $en['rules'][$j]] = [$en['rules'][$j], $en['rules'][$idx]];
                }
                break;
            default:
                throw new \InvalidArgumentException('Aktion unbekannt.');
        }
        unset($en);
        return CatalogSchema::validate($def); // wirft mit verständlicher Meldung
    }
}
