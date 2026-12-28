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
    public function summary(int $days = 7): array
    {
        $days = max(1, min(30, $days));
        $now = ($this->now)()->setTimezone(new \DateTimeZone('UTC'));
        $from = $now->setTime(0, 0)->modify('-' . ($days - 1) . ' days');
        $st = $this->pdo->prepare('SELECT DATE(created_at) AS d, kind, SUM(n_ok) AS ok, SUM(n_failed) AS failed, SUM(n_skipped) AS skipped, SUM(requests) AS req, SUM(cache_hits) AS hits, SUM(bytes) AS bytes FROM catalog_enrichment_runs WHERE created_at >= ? GROUP BY DATE(created_at), kind');
        $st->execute([$from->format('Y-m-d H:i:s')]);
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
        $rule = $this->pdo->prepare('SELECT c.catalog_key, e.rule_id, e.kind, SUM(e.n_ok) AS ok, SUM(e.n_failed) AS failed, SUM(e.requests) AS req, SUM(e.cache_hits) AS hits, MAX(e.created_at) AS last_at FROM catalog_enrichment_runs e JOIN catalogs c ON c.id = e.catalog_id WHERE e.created_at >= ? GROUP BY c.catalog_key, e.rule_id, e.kind ORDER BY failed DESC, ok DESC LIMIT 15');
        $rule->execute([$from->format('Y-m-d H:i:s')]);
        $total = $t['requests'] + $t['cache_hits'];
        return $t + ['empty' => $t['processed'] === 0 && $t['requests'] === 0, 'cache_rate' => $total > 0 ? (int) round($t['cache_hits'] * 100 / $total) : null, 'days' => array_values($series), 'rules' => $rule->fetchAll()];
    }
}
