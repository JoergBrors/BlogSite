<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

use PDO;

/** Cockpit-Kennzahlen der Anreicherung (ADR-CATALOG-024): ausschließlich gemessene Werte aus catalog_enrichment_runs; ohne Läufe ein Leerzustand. */
final class EnrichmentMonitor
{
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /**
     * @return array{empty:bool,processed:int,enriched:int,failed:int,requests:int,cache_hits:int,cache_rate:?int,bytes:int,days:list<array{day:string,label:string,legacy:int,universal:int}>,rules:list<array<string,mixed>>}
     */
    public function summary(int $days = 7, ?string $catalogKey = null): array
    {
        $days = max(1, min(30, $days));
        $now = ($this->now)()->setTimezone(new \DateTimeZone('UTC'));
        $from = $now->setTime(0, 0)->modify('-' . ($days - 1) . ' days');
        $st = $this->pdo->prepare('SELECT DATE(r.created_at) AS d, kind, SUM(n_ok) AS ok, SUM(n_failed) AS failed, SUM(n_skipped) AS skipped, SUM(requests) AS req, SUM(cache_hits) AS hits, SUM(bytes) AS bytes FROM catalog_enrichment_runs r' . ($catalogKey !== null ? ' JOIN catalogs c ON c.id = r.catalog_id AND c.catalog_key = ?' : '') . ' WHERE r.created_at >= ? GROUP BY DATE(r.created_at), kind');
        $st->execute($catalogKey !== null ? [$catalogKey, $from->format('Y-m-d H:i:s')] : [$from->format('Y-m-d H:i:s')]);
        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $d = $from->modify("+$i days");
            $series[$d->format('Y-m-d')] = ['day' => $d->format('Y-m-d'), 'label' => ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][(int) $d->format('w')], 'legacy' => 0, 'universal' => 0];
        }
        $t = ['processed' => 0, 'enriched' => 0, 'failed' => 0, 'requests' => 0, 'cache_hits' => 0, 'bytes' => 0];
        foreach ($st->fetchAll() as $r) {
            if (isset($series[$r['d']])) {
                $series[$r['d']][$r['kind'] === 'legacy' ? 'legacy' : 'universal'] += (int) $r['ok'];
            }
            $t['processed'] += (int) $r['ok'] + (int) $r['failed'] + (int) $r['skipped'];
            $t['enriched'] += (int) $r['ok'];
            $t['failed'] += (int) $r['failed'];
            $t['requests'] += (int) $r['req'];
            $t['cache_hits'] += (int) $r['hits'];
            $t['bytes'] += (int) $r['bytes'];
        }
        $rule = $this->pdo->prepare('SELECT c.catalog_key, e.rule_id, e.kind, SUM(e.n_ok) AS ok, SUM(e.n_failed) AS failed, SUM(e.requests) AS req, SUM(e.cache_hits) AS hits, MAX(e.created_at) AS last_at FROM catalog_enrichment_runs e JOIN catalogs c ON c.id = e.catalog_id' . ($catalogKey !== null ? ' AND c.catalog_key = ?' : '') . ' WHERE e.created_at >= ? GROUP BY c.catalog_key, e.rule_id, e.kind ORDER BY failed DESC, ok DESC LIMIT 15');
        $rule->execute($catalogKey !== null ? [$catalogKey, $from->format('Y-m-d H:i:s')] : [$from->format('Y-m-d H:i:s')]);
        $total = $t['requests'] + $t['cache_hits'];
        return $t + ['empty' => $t['processed'] === 0 && $t['requests'] === 0, 'cache_rate' => $total > 0 ? (int) round($t['cache_hits'] * 100 / $total) : null, 'days' => array_values($series), 'rules' => $rule->fetchAll()];
    }

    /**
     * Übersicht der Catalogs für die zentrale Seite: V2 mit Anreicherungsstatus und Regeln, V1 getrennt.
     * @return array{v2:list<array<string,mixed>>,v1:list<array<string,mixed>>}
     */
    public function overview(): array
    {
        $repo = new CatalogRepository($this->pdo, $this->now);
        $since = ($this->now)()->modify('-7 days')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $run = $this->pdo->prepare('SELECT SUM(r.n_ok) AS ok, SUM(r.n_failed) AS failed, MAX(r.created_at) AS last_at FROM catalog_enrichment_runs r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = ? AND r.created_at >= ?');
        $out = ['v2' => [], 'v1' => []];
        foreach ($repo->all() as $c) {
            // Importierte Vorlagen können aktiv laufen; sie gehören dann zur internen Betriebsübersicht.
            if ($c['is_template'] && !$c['enabled']) {
                continue;
            }
            $g = $repo->get((string) $c['catalog_key']);
            $def = $g['definition'] ?? [];
            $row = ['key' => (string) $c['catalog_key'], 'name' => (string) $c['name'], 'visibility' => (string) $c['visibility'], 'enabled' => (bool) $c['enabled'], 'is_template' => (bool) $c['is_template']];
            if ((int) ($def['schemaVersion'] ?? 1) !== 2) {
                $out['v1'][] = $row;
                continue;
            }
            $rules = (array) ($def['enrichment']['rules'] ?? []);
            $run->execute([$row['key'], $since]);
            $r = $run->fetch();
            $out['v2'][] = $row + ['on' => !empty($def['enrichment']['enabled']), 'rules' => count($rules), 'active' => count(array_filter($rules, static fn($x) => !empty($x['enabled']))), 'ok' => (int) ($r['ok'] ?? 0), 'failed' => (int) ($r['failed'] ?? 0), 'last_at' => $r['last_at'] ?? null];
        }
        return $out;
    }

    /**
     * Bestand je V2-Catalog und Regel (ADR-UX-014): Datensätze, ohne Ergebnis (Backfill-Kandidaten), je Regel Erfolge/nie/letzter Fehlversuch/veraltet.
     * Nur Zähler; keine Inhalte. @return array<string,array<string,mixed>>
     */
    public function coverage(): array
    {
        $out = [];
        try {
            $tot = $this->pdo->query("SELECT c.catalog_key AS k, COUNT(*) AS n FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE r.classification <> 'lookup' GROUP BY c.catalog_key")->fetchAll();
            $got = $this->pdo->query("SELECT c.catalog_key AS k, COUNT(DISTINCT e.record_id) AS n FROM catalog_enrichment_results e JOIN catalogs c ON c.id = e.catalog_id WHERE e.last_ok_at IS NOT NULL GROUP BY c.catalog_key")->fetchAll(PDO::FETCH_KEY_PAIR);
            $per = $this->pdo->query("SELECT c.catalog_key AS k, e.rule_id, SUM(e.last_ok_at IS NOT NULL) AS ok, SUM(e.last_ok_at IS NULL) AS never, SUM(e.attempt_status IS NOT NULL AND e.attempt_status <> 'ok') AS lastfail, SUM(e.validity <> 'valid') AS stale, MAX(e.last_ok_at) AS last_ok, MAX(e.attempt_at) AS last_try FROM catalog_enrichment_results e JOIN catalogs c ON c.id = e.catalog_id GROUP BY c.catalog_key, e.rule_id ORDER BY c.catalog_key, e.rule_id")->fetchAll();
        } catch (\Throwable) {
            return [];
        }
        foreach ($tot as $t) {
            $out[(string) $t['k']] = ['records' => (int) $t['n'], 'missing' => max(0, (int) $t['n'] - (int) ($got[$t['k']] ?? 0)), 'rules' => []];
        }
        foreach ($per as $p) {
            $out[(string) $p['k']]['rules'][] = ['rule' => (string) $p['rule_id'], 'ok' => (int) $p['ok'], 'never' => (int) $p['never'], 'lastfail' => (int) $p['lastfail'], 'stale' => (int) $p['stale'], 'last_ok' => $p['last_ok'], 'last_try' => $p['last_try']];
        }
        return $out;
    }

    /**
     * Aktivität je V2-Catalog: aktueller Zustand (läuft gerade / angefordert / überfällig / Agent offline …), laufende Quellen,
     * nächster geplanter Abruf, offene Lookup-Kennungen und je Regel das Ergebnis des letzten gemeldeten Laufs.
     * Hinweis: Regeln werden erst nach Abschluss gemeldet; „läuft gerade“ stammt aus der Abrufmeldung des Agents.
     * @param list<array<string,mixed>> $offline
     * @return list<array<string,mixed>>
     */
    public function activity(array $offline = []): array
    {
        $repo = new CatalogRepository($this->pdo, $this->now);
        $all = $repo->statusAll();
        $live = (new EnrichmentProgress($this->pdo, $this->now))->current();
        $now = ($this->now)()->getTimestamp();
        $last = $this->pdo->prepare('SELECT e.rule_id, e.kind, e.n_ok, e.n_failed, e.n_skipped, e.requests, e.cache_hits, e.ms, e.created_at FROM catalog_enrichment_runs e JOIN (SELECT rule_id, MAX(id) AS mid FROM catalog_enrichment_runs WHERE catalog_id = ? GROUP BY rule_id) m ON m.mid = e.id WHERE e.catalog_id = ? ORDER BY e.created_at DESC LIMIT 12');
        $out = [];
        foreach ($repo->all() as $c) {
            // Importierte Vorlagen können aktiv laufen; sie gehören dann zur internen Betriebsübersicht.
            if ($c['is_template'] && !$c['enabled']) {
                continue;
            }
            $g = $repo->get((string) $c['catalog_key']);
            $def = $g['definition'] ?? [];
            if ((int) ($def['schemaVersion'] ?? 1) !== 2) {
                continue;
            }
            $ps = $all[(string) $c['catalog_key']] ?? null;
            $st = CatalogRepository::stateOf((bool) $c['enabled'], $ps, $offline, $now);
            $last->execute([(int) $g['id'], (int) $g['id']]);
            $byId = [];
            foreach ((array) ($def['enrichment']['rules'] ?? []) as $r) {
                $byId[(string) ($r['id'] ?? '')] = $r;
            }
            $rules = [];
            foreach ($last->fetchAll() as $r) {
                $id = (string) $r['rule_id'];
                $rules[] = ['rule' => $id, 'kind' => (string) $r['kind'], 'ok' => (int) $r['n_ok'], 'failed' => (int) $r['n_failed'], 'skipped' => (int) $r['n_skipped'], 'requests' => (int) $r['requests'], 'hits' => (int) $r['cache_hits'], 'ms' => (int) $r['ms'], 'at' => (string) $r['created_at'], 'enabled' => isset($byId[$id]) ? !empty($byId[$id]['enabled']) : null];
            }
            $pg = $live[(int) $g['id']] ?? null;
            if ($pg) { // Live-Meldung des Agents hat Vorrang vor dem Abrufstatus
                $st = ['läuft gerade', 'Anreicherung: Regel ' . $pg['rule'] . ' (' . $pg['ruleIndex'] . ' von ' . $pg['ruleCount'] . '), ' . $pg['done'] . ' von ' . $pg['total'] . ' Einträgen bearbeitet' . ($pg['runtime'] !== '' ? ' · Runtime ' . $pg['runtime'] : '') . ' · seit ' . substr($pg['since'], 11, 8) . ' UTC.', 'running'];
            }
            $out[] = ['progress' => $pg, 'key' => (string) $c['catalog_key'], 'name' => (string) $c['name'], 'state' => $st[0], 'detail' => $st[1], 'code' => $st[2], 'running' => $ps['running'] ?? [], 'last_at' => $ps['last_at'] ?? null, 'next_at' => $ps['next_at'] ?? null, 'open_keys' => (int) ($ps['open_keys'] ?? 0), 'lookup_sources' => (int) ($ps['lookup_sources'] ?? 0), 'rules' => $rules];
        }
        return $out;
    }
}
