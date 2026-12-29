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
            if ($c['is_template']) {
                continue;
            }
            $g = $repo->get((string) $c['catalog_key']);
            $def = $g['definition'] ?? [];
            $row = ['key' => (string) $c['catalog_key'], 'name' => (string) $c['name'], 'visibility' => (string) $c['visibility'], 'enabled' => (bool) $c['enabled']];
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
}
