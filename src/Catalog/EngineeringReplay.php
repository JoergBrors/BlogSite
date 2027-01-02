<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

use BlogSite\ArticleRepository;
use BlogSite\Knowledge\{FactStore, KnowledgeQuery};
use BlogSite\Mcp\{Jobs, McpServer, ResearchTools};

/**
 * Isolierter Server-Replay (ADR-CATALOG-030, AP12): führt Datensätze und Anreicherungsergebnisse eines Dry-Runs durch den echten Server-Code
 * (CatalogRepository::ingest, EnrichmentStore::store, KnowledgeQuery, MCP-Werkzeug knowledge_get_item) und verwirft alles wieder.
 * Isolation: die Definition erhält eine Wegwerf-ID (nie ein echter Catalog-Schlüssel); alle Schreibzugriffe liegen in einer Transaktion bzw. einem
 * Savepoint, der immer zurückgerollt wird. Es gibt keinen Commit, keine Netzzugriffe und keine Aktivierung echter Catalogs. Private Catalogs
 * werden nicht wiedergegeben (Klartext zentral nur für öffentliche Catalogs).
 */
final class EngineeringReplay
{
    public const MAX_RECORDS = 200; // identisch mit der maximalen Dry-Run-Stichprobe am Agent
    public const MAX_ENRICH = self::MAX_RECORDS * CatalogSchemaV2::MAX_RULES;
    public const MAX_DOCS = 20;
    public const MAX_FACTS = 500;

    /** @param callable():\DateTimeImmutable $now */
    public function __construct(private \PDO $pdo, private $now)
    {
    }

    /**
     * @param array<string,mixed> $definition @param list<array<string,mixed>> $records je Datensatz mit `_src` (Quellen-ID) @param list<array<string,mixed>> $enrich Upload-Elemente wie am Agent
     * @return array<string,mixed>
     */
    public function run(array $definition, array $records, array $enrich, array $documents = [], array $documentFailures = [], array $facts = []): array
    {
        if (($definition['visibility'] ?? 'public') !== 'public') {
            return ['status' => 'blocked', 'code' => 'private_not_replayed', 'note' => 'Private Catalogs werden nicht zentral wiedergegeben.'];
        }
        // Eine zu große Stichprobe ist ein expliziter Fehler, niemals eine teilweise grüne Übernahme.
        if (count($records) > self::MAX_RECORDS || count($enrich) > self::MAX_ENRICH) {
            return ['status' => 'error', 'code' => 'replay_limit_exceeded', 'submitted' => ['records' => count($records), 'enrichment' => count($enrich)], 'limits' => ['records' => self::MAX_RECORDS, 'enrichment' => self::MAX_ENRICH]];
        }
        $key = 'replay-' . bin2hex(random_bytes(6));
        $definition['id'] = $key;
        $definition['visibility'] = 'public';
        $own = !$this->pdo->inTransaction();
        $own ? $this->pdo->beginTransaction() : $this->pdo->exec('SAVEPOINT eng_replay');
        $out = ['status' => 'ok', 'isolated' => true, 'committed' => false, 'catalog' => 'wegwerf', 'stages' => []];
        try {
            $repo = new CatalogRepository($this->pdo, $this->now);
            $repo->save($definition, 'engineering-replay');
            $repo->setEnabled($key, true);
            $bySrc = [];
            foreach ($records as $r) {
                $bySrc[preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', (string) ($r['_src'] ?? '')) === 1 ? (string) $r['_src'] : 'unbekannt'][] = $r;
            }
            $stored = ['new' => 0, 'changed' => 0, 'same' => 0, 'dropped' => 0];
            foreach ($bySrc as $sid => $list) {
                try {
                    $n = $repo->ingest($key, $sid, 'engineering-replay', array_map(static function ($r) {
                        unset($r['_src'], $r['_key'], $r['knowledge']);
                        return $r;
                    }, $list));
                    foreach ($stored as $k => $_) {
                        $stored[$k] += (int) ($n[$k] ?? 0);
                    }
                } catch (\InvalidArgumentException $e) {
                    $out['stages']['persistence']['errors'][] = mb_substr($e->getMessage(), 0, 120);
                }
            }
            $en = ['stored' => 0, 'rejected' => 0, 'reasons' => []];
            if ($enrich !== [] && (int) ($definition['schemaVersion'] ?? 1) === 2) {
                $enrichStore = new EnrichmentStore($this->pdo, $this->now);
                $en['rejectedItems'] = [];
                foreach (array_chunk($enrich, EnrichmentStore::MAX_RESULTS) as $batch) {
                    $res = $enrichStore->store($repo, ['catalog' => $key, 'results' => array_map(static fn($x) => ['source' => (string) ($x['source'] ?? '')] + $x, $batch)]);
                    $en['stored'] += (int) ($res['stored'] ?? 0);
                    $en['rejected'] += (int) ($res['rejected'] ?? 0);
                    foreach (($res['reasons'] ?? []) as $reason => $n) {
                        $en['reasons'][$reason] = ($en['reasons'][$reason] ?? 0) + (int) $n;
                    }
                    $rejectedItems = array_values(array_map(static fn($a) => ['k' => (string) ($a['k'] ?? ''), 'r' => (string) ($a['r'] ?? '')], array_filter((array) ($res['acks'] ?? []), static fn($a) => ($a['s'] ?? '') === 'rejected')));
                    $en['rejectedItems'] = array_slice(array_merge($en['rejectedItems'], $rejectedItems), 0, 20);
                    if (count($res['acks'] ?? []) !== count($batch)) {
                        $out['stages']['persistence']['errors'][] = 'incomplete_enrichment_ack';
                    }
                }
                if ($en['stored'] + $en['rejected'] !== count($enrich)) {
                    $out['stages']['persistence']['errors'][] = 'incomplete_enrichment_replay';
                }
            }
            if ($stored['new'] + $stored['changed'] + $stored['same'] !== count($records) || $stored['dropped'] !== 0) {
                $out['stages']['persistence']['errors'][] = 'incomplete_record_replay';
            }
            $out['stages']['persistence'] = ($out['stages']['persistence'] ?? []) + ['status' => ($out['stages']['persistence']['errors'] ?? []) === [] && $en['rejected'] === 0 ? 'ok' : 'failed', 'records' => $stored, 'enrichment' => $en];
            // Vollständiger Replay derselben Knowledge-Projektion, ohne die produktiven Auswahl-/Zeitgrenzen zu ändern.
            $items = (new KnowledgeQuery($this->pdo, $this->now))->select([$key], '', max(1, count($records)), 'full', true);
            $out['stages']['knowledge'] = ['status' => count($items) === count($records) ? 'ok' : 'failed', 'items' => count($items), 'withIdentifiers' => count(array_filter($items, static fn($i) => !empty($i['identifiers']))), 'withReferences' => count(array_filter($items, static fn($i) => !empty($i['references'])))];
            $out['items'] = array_map(static fn($i) => array_intersect_key($i, array_flip(['id', 'external_id', 'title', 'summary', 'url', 'published_at', 'updated_at', 'source', 'source_id', 'vendor', 'classification', 'trust_level', 'identifiers', 'references', 'facts', 'knowledge', 'enrichmentHash', 'enrich', 'attributes', 'relevance_score', 'evidence_count'])), $items);
            $out['stages']['documents'] = $this->documents($repo, $key, $definition, $documents, $documentFailures);
            $out['stages']['facts'] = $this->facts($repo, $key, $definition, $facts);
            // MCP: über das echte Werkzeug (JSON-RPC-Pfad von McpServer) für den ersten Eintrag
            $out['stages']['mcp'] = $this->mcp($items);
        } catch (\Throwable $e) {
            $out['status'] = 'error';
            $out['stages']['error'] = ['class' => (new \ReflectionClass($e))->getShortName(), 'message' => mb_substr($e->getMessage(), 0, 160)];
        } finally {
            $own ? $this->pdo->rollBack() : $this->pdo->exec('ROLLBACK TO SAVEPOINT eng_replay');
        }
        $left = $this->pdo->prepare('SELECT COUNT(*) FROM catalogs WHERE catalog_key = ?');
        $left->execute([$key]);
        $out['leftover'] = (int) $left->fetchColumn(); // Beweis: 0 nach Rollback
        return $out;
    }

    /**
     * Deep-Link-Dokumente des Dry-Runs durch den echten Server-Pfad: Richtlinienprüfung wie bei op document, Speicherung (storeDocument),
     * Indexierung (Abschnitte, Suche) und Abruf über die MCP-Werkzeuge knowledge_search_documents / knowledge_get_document. Alles im Rollback.
     * @param list<array<string,mixed>> $docs @param list<array<string,mixed>> $fails @return array<string,mixed>
     */
    private function documents(CatalogRepository $repo, string $key, array $definition, array $docs, array $fails): array
    {
        $lp = $definition['linkPolicy'] ?? null;
        if (!is_array($lp) || empty($lp['enabled'])) {
            return ['status' => 'skipped', 'note' => 'linkPolicy nicht aktiviert', 'submitted' => count($docs)];
        }
        $docs = array_slice($docs, 0, self::MAX_DOCS);
        $cat = $repo->get($key);
        $kq = new KnowledgeQuery($this->pdo, $this->now);
        $stored = 0;
        $sections = 0;
        $rejected = [];
        $urls = [];
        foreach ($docs as $d) {
            $url = (string) ($d['url'] ?? '');
            $why = LinkPolicy::check($lp, $url);
            if ($why !== null || !$cat) {
                $rejected[$why ?? 'no_catalog'] = ($rejected[$why ?? 'no_catalog'] ?? 0) + 1;
                continue;
            }
            try {
                $r = $kq->storeDocument((int) $cat['id'], (string) ($d['source'] ?? ''), ['status' => 'ok'] + $d);
                if ((int) $r['sections'] > 0) {
                    $stored++;
                    $sections += (int) $r['sections'];
                    $urls[] = $url;
                } else {
                    $rejected['no_sections'] = ($rejected['no_sections'] ?? 0) + 1;
                }
            } catch (\InvalidArgumentException) {
                $rejected['invalid'] = ($rejected['invalid'] ?? 0) + 1;
            }
        }
        $gaps = 0;
        foreach (array_slice($fails, 0, 40) as $f) {
            $url = (string) ($f['url'] ?? '');
            if ($cat && LinkPolicy::check($lp, $url) === null) {
                try {
                    $kq->storeDocument((int) $cat['id'], (string) ($f['source'] ?? ''), ['url' => $url, 'status' => (string) ($f['status'] ?? 'error')]);
                    $gaps++;
                } catch (\InvalidArgumentException) {
                }
            }
        }
        $mcp = $this->mcpDocuments($urls, $key);
        $n = count($docs);
        return ['status' => $n === 0 ? 'skipped' : ($stored === $n && ($mcp['status'] ?? '') === 'ok' ? 'ok' : 'failed'), 'submitted' => $n, 'stored' => $stored, 'sections' => $sections, 'gaps' => $gaps, 'rejected' => $rejected, 'mcp' => $mcp];
    }

    /**
     * Fakten des Dry-Runs durch den echten Server-Pfad (FactStore: Schema- und Schlüsselprüfung, Revisionen, Konflikte); Nachweis der Speicherung durch Rücklesen. Alles im Rollback.
     * @param list<array<string,mixed>> $facts je Fakt source, url, type, schemaVersion, normalized, provenance @return array<string,mixed>
     */
    private function facts(CatalogRepository $repo, string $key, array $definition, array $facts): array
    {
        if (empty($definition['factSchemas'])) {
            return ['status' => 'skipped', 'note' => 'keine Faktenschemas', 'submitted' => count($facts)];
        }
        $cat = $repo->get($key);
        if (!$cat || $facts === []) {
            return ['status' => 'skipped', 'note' => $facts === [] ? 'keine Fakten extrahiert' : 'kein Catalog', 'submitted' => count($facts)];
        }
        $fs = new FactStore($this->pdo, $this->now);
        $tot = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'conflicts' => 0];
        $rej = [];
        $groups = [];
        foreach (array_slice($facts, 0, self::MAX_FACTS) as $f) {
            if (is_array($f)) {
                $groups[(string) ($f['source'] ?? '') . "
" . (string) ($f['url'] ?? '')][] = $f;
            }
        }
        foreach ($groups as $g => $list) {
            [$src, $url] = explode("
", $g, 2);
            if ($url !== '' && LinkPolicy::check($definition['linkPolicy'] ?? null, $url) !== null) {
                $rej['host_not_allowed'] = ($rej['host_not_allowed'] ?? 0) + count($list);
                continue;
            }
            $r = $fs->ingest((int) $cat['id'], $definition, $list, ['source' => $src, 'url' => $url]);
            foreach ($tot as $k => $_) {
                $tot[$k] += $r[$k];
            }
            foreach ($r['rejected'] as $x) {
                $rej[$x['reason']] = ($rej[$x['reason']] ?? 0) + 1;
            }
        }
        $n = count($facts);
        $rows = $this->pdo->prepare('SELECT COUNT(*) FROM catalog_facts WHERE catalog_id = ?');
        $rows->execute([(int) $cat['id']]);
        $stored = (int) $rows->fetchColumn(); // Rücklesen innerhalb der Transaktion
        $bad = array_sum($rej);
        $read = $this->mcpFacts($key, $stored);
        return ['status' => $bad === 0 && $stored > 0 ? 'ok' : 'failed', 'submitted' => $n] + $tot + ['stored' => $stored, 'rejected' => $rej, 'mcp' => $read];
    }

    /** Abruf der gespeicherten Fakten über das echte öffentliche MCP-Werkzeug catalog_get_facts (JSON-RPC-Pfad, Scope articles:read). @return array<string,mixed> */
    private function mcpFacts(string $key, int $stored): array
    {
        $srv = new McpServer(new ArticleRepository($this->pdo), new Jobs($this->pdo, $this->now), fn() => true, fn() => null, null, new ResearchTools($this->pdo, $this->now(...)));
        $auth = ['oid' => 'engineering-replay', 'scopes' => ['articles:read'], 'kind' => 'personal'];
        $r = $srv->handle((string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'catalog_get_facts', 'arguments' => ['catalog' => $key, 'limit' => 5]]]), $auth)[1]['result'] ?? [];
        $sc = $r['structuredContent'] ?? null;
        $ok = !($r['isError'] ?? true) && is_array($sc) && (int) ($sc['total'] ?? 0) === $stored && ($sc['returned'] ?? 0) > 0;
        return ['status' => $ok ? 'ok' : 'failed', 'tool' => 'catalog_get_facts', 'total' => (int) ($sc['total'] ?? 0), 'returned' => (int) ($sc['returned'] ?? 0)];
    }

    /** @param list<string> $urls @return array<string,mixed> */
    private function mcpDocuments(array $urls, string $key): array
    {
        if ($urls === []) {
            return ['status' => 'skipped', 'note' => 'keine gespeicherten Dokumente'];
        }
        $srv = new McpServer(new ArticleRepository($this->pdo), new Jobs($this->pdo, $this->now), fn() => true, fn() => null, null, new ResearchTools($this->pdo, $this->now(...)));
        $auth = ['oid' => 'engineering-replay', 'scopes' => ['articles:read'], 'kind' => 'personal'];
        $call = static fn(string $tool, array $args) => $srv->handle((string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]), $auth)[1]['result'] ?? [];
        $ok = 0;
        foreach (array_slice($urls, 0, 5) as $u) {
            $r = $call('knowledge_get_document', ['url' => $u]);
            $sc = $r['structuredContent'] ?? null;
            if (!($r['isError'] ?? true) && is_array($sc) && !empty($sc['document']['sections'])) {
                $ok++;
            }
        }
        $checked = min(5, count($urls));
        return ['status' => $ok === $checked ? 'ok' : 'failed', 'tool' => 'knowledge_get_document', 'checked' => $checked, 'ok' => $ok, 'search' => 'not_verifiable_in_rollback', 'searchNote' => 'Der Volltextindex (InnoDB FULLTEXT) sieht nur festgeschriebene Zeilen; knowledge_search_documents kann im zurückgerollten Replay nicht belegt werden. Belegt sind Speicherung der Abschnitte und knowledge_get_document.'];
    }

    /** @param list<array<string,mixed>> $items @return array<string,mixed> */
    private function mcp(array $items): array
    {
        if ($items === []) {
            return ['status' => 'skipped', 'note' => 'keine Einträge'];
        }
        $srv = new McpServer(new ArticleRepository($this->pdo), new Jobs($this->pdo, $this->now), fn() => true, fn() => null, null, new ResearchTools($this->pdo, $this->now(...)));
        $checked = 0;
        $ok = 0;
        $fields = [];
        foreach (array_slice($items, 0, 5) as $i) {
            $r = $srv->handle((string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'knowledge_get_item', 'arguments' => ['recordId' => (int) $i['id'], 'detail' => 'full']]]), ['oid' => 'engineering-replay', 'kind' => 'personal', 'scopes' => ['articles:read']])[1] ?? [];
            $checked++;
            $sc = $r['result']['structuredContent'] ?? null;
            if (!($r['result']['isError'] ?? true) && is_array($sc) && isset($sc['item']['title'])) {
                $ok++;
                $fields = array_values(array_unique(array_merge($fields, array_keys($sc['item']))));
            }
        }
        return ['status' => $ok === $checked ? 'ok' : 'failed', 'tool' => 'knowledge_get_item', 'checked' => $checked, 'ok' => $ok, 'fields' => array_slice($fields, 0, 30)];
    }

    private function now(): \DateTimeImmutable
    {
        return ($this->now)();
    }
}
