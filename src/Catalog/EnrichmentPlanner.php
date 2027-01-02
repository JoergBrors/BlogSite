<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Reenrichment-Plan nach Aktivierung (P0 Post-Activation): rein lesend. Sagt, was der Server SICHER weiß: Fingerabdruck der wirksamen
 * Konfiguration, Zahl gespeicherter Ergebnisse mit/ohne nachgewiesenen Auswertungsstand, Fakten, Dokumente innerhalb/außerhalb der
 * aktuellen Link-Richtlinie und letzte Läufe. Fehlender Nachweis (NULL) gilt nie als aktuell, sondern als „nicht nachgewiesen“ (stale).
 * Ruft nichts ab, ändert nichts; Ausführung nur nach Antrag und Freigabe (EnrichmentRunProposals, EnrichmentRuns).
 */
final class EnrichmentPlanner
{
    private CatalogRepository $repo;

    /** @param callable():\DateTimeImmutable $now */
    public function __construct(private \PDO $pdo, private $now)
    {
        $this->repo = new CatalogRepository($pdo, $now);
    }

    /**
     * Fingerabdruck dessen, was Reenrichment-Ergebnisse bestimmt: Regeln, Link-Richtlinie, Faktenschemas. Änderung ⇒ alter Antrag ungültig.
     * @param array<string,mixed> $def
     */
    public static function fingerprint(array $def): string
    {
        $parts = ['rules' => $def['enrichment']['rules'] ?? [], 'linkPolicy' => $def['linkPolicy'] ?? null, 'factSchemas' => $def['factSchemas'] ?? []];
        return substr(hash('sha256', (string) json_encode(self::canon($parts), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /** @param mixed $v @return mixed */
    private static function canon(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        $o = array_map([self::class, 'canon'], $v);
        if (!array_is_list($o)) {
            ksort($o);
        }
        return $o;
    }

    /** @return array<string,mixed> */
    public function plan(string $key): array
    {
        $c = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $key) === 1 ? $this->repo->get($key) : null;
        if (!$c) {
            throw new \InvalidArgumentException('Catalog unbekannt.');
        }
        $def = (array) $c['definition'];
        $public = ($def['visibility'] ?? 'public') === 'public';
        $v2 = (int) ($def['schemaVersion'] ?? 1) === 2;
        $fp = self::fingerprint($def);
        $cid = (int) $this->scalar('SELECT id FROM catalogs WHERE catalog_key = ?', [$key]);

        $rules = [];
        $q = $this->pdo->prepare('SELECT rule_id, COUNT(*) AS n, SUM(evaluated_config_hash IS NOT NULL) AS known FROM catalog_enrichment_results WHERE catalog_id = ? GROUP BY rule_id ORDER BY rule_id');
        $q->execute([$cid]);
        $results = 0;
        $unproven = 0;
        foreach ($q->fetchAll() as $r) {
            $n = (int) $r['n'];
            $k = (int) $r['known'];
            $results += $n;
            $unproven += $n - $k;
            $rules[(string) $r['rule_id']] = ['results' => $n, 'proven' => $k, 'unproven' => $n - $k];
        }
        $enabledRules = [];
        foreach ((array) ($def['enrichment']['rules'] ?? []) as $r) {
            if (!empty($r['enabled'])) {
                $enabledRules[] = (string) $r['id'];
                $rules[(string) $r['id']] ??= ['results' => 0, 'proven' => 0, 'unproven' => 0];
            }
        }

        $facts = (int) $this->scalar('SELECT COUNT(*) FROM catalog_facts WHERE catalog_id = ? AND is_current = 1', [$cid]);
        $expected = array_values(array_filter(array_map(static fn($f): string => (string) ($f['type'] ?? ''), (array) ($def['factSchemas'] ?? []))));

        $lp = $def['linkPolicy'] ?? null;
        $inScope = 0;
        $outScope = 0;
        $dq = $this->pdo->prepare('SELECT url, scope_state, quality_status FROM technical_documents WHERE catalog_id = ?');
        $dq->execute([$cid]);
        $docs = $dq->fetchAll();
        $degraded = 0;
        foreach ($docs as $d) {
            LinkPolicy::check($lp, (string) $d['url']) === null ? $inScope++ : $outScope++;
            if (in_array($d['quality_status'], ['degraded', 'unreliable'], true) && LinkPolicy::check($lp, (string) $d['url']) === null) {
                $degraded++; // Text nicht verlässlich extrahiert: Neuextraktion nach Adapteränderung betrifft nur diese Dokumente
            }
        }

        $runs = (new EnrichmentRuns($this->pdo, $this->now))->recent($key, 5);
        $lastProven = null;
        foreach ($runs as $r) {
            if ($r['state'] === 'completed' && !($r['counters']['dryRun'] ?? false)) {
                $lastProven = $r;
                break;
            }
        }
        $pending = (int) $this->scalar("SELECT COUNT(*) FROM enrichment_proposals WHERE kind = 'run' AND target = ? AND status = 'pending'", [$key]);

        $reasons = [];
        if ($unproven > 0) {
            $reasons['evaluation_unproven'] = $unproven;
        }
        if ($enabledRules !== [] && $results === 0) {
            $reasons['no_results'] = count($enabledRules);
        }
        if ($expected !== [] && $facts === 0) {
            $reasons['no_facts'] = count($expected);
        }
        if ($outScope > 0) {
            $reasons['documents_out_of_scope'] = $outScope;
        }
        if ($degraded > 0) {
            $reasons['documents_degraded'] = $degraded;
        }
        if ($lastProven === null && $enabledRules !== []) {
            $reasons['no_completed_run'] = 1;
        }
        $eligible = $c['enabled'] && $v2 && $public && !empty($def['enrichment']['enabled']);
        $verdict = !$eligible ? 'NOT_APPLICABLE' : ($reasons === [] ? 'CURRENT' : 'STALE');

        return [
            'catalog' => $key, 'version' => (int) $c['version_no'], 'enabled' => (bool) $c['enabled'], 'public' => $public, 'eligible' => $eligible,
            'planHash' => $fp, 'verdict' => $verdict, 'staleReasons' => $reasons === [] ? new \stdClass() : $reasons,
            'rules' => $rules === [] ? new \stdClass() : $rules,
            'results' => ['total' => $results, 'unproven' => $unproven],
            'facts' => ['current' => $facts, 'schemas' => count($expected)],
            'documents' => ['total' => count($docs), 'inScope' => $inScope, 'outOfScope' => $outScope, 'degraded' => $degraded],
            'runs' => $runs, 'pendingProposals' => $pending,
            'recommended' => $verdict === 'STALE' ? ['mode' => 'stale_only', 'limit' => 100, 'note' => 'Nur betroffene Paare; Antrag mit enrichment_run_propose (planHash und baseVersion übernehmen), Freigabe im Cockpit.'] : null,
            'unknown' => ['adapterVersions' => 'nur am Agent bekannt (Runtime-Capabilities), hier nicht geraten'],
        ];
    }

    /**
     * Dokumente, die die aktuelle Link-Richtlinie nicht mehr zulässt, als „außerhalb des Scopes“ markieren (nie löschen; Historie,
     * Revisionen und Abschnitte bleiben). Wieder zulässige Dokumente werden zurückgesetzt. @return array{inScope:int,outOfScope:int,changed:int}
     */
    public function reconcileScope(string $key): array
    {
        $c = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $key) === 1 ? $this->repo->get($key) : null;
        if (!$c) {
            throw new \InvalidArgumentException('Catalog unbekannt.');
        }
        $lp = $c['definition']['linkPolicy'] ?? null;
        $cid = (int) $this->scalar('SELECT id FROM catalogs WHERE catalog_key = ?', [$key]);
        $now = ($this->now)()->format('Y-m-d H:i:s');
        $dq = $this->pdo->prepare('SELECT id, url, scope_state FROM technical_documents WHERE catalog_id = ?');
        $dq->execute([$cid]);
        $in = $out = $changed = 0;
        $up = $this->pdo->prepare('UPDATE technical_documents SET scope_state = ?, scope_checked_at = ? WHERE id = ?');
        $this->pdo->beginTransaction();
        try {
            foreach ($dq->fetchAll() as $d) {
                $state = LinkPolicy::check($lp, (string) $d['url']) === null ? 'in_scope' : 'out_of_scope';
                $state === 'in_scope' ? $in++ : $out++;
                if ($d['scope_state'] !== $state) {
                    $changed++;
                }
                $up->execute([$state, $now, (int) $d['id']]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['inScope' => $in, 'outOfScope' => $out, 'changed' => $changed];
    }

    /** @param list<mixed> $args */
    private function scalar(string $sql, array $args): mixed
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    }
}
