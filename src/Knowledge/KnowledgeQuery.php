<?php
declare(strict_types=1);

namespace BlogSite\Knowledge;

use PDO;

/**
 * Lesende und schreibende Operationen des Knowledge Stores für Agenten und Recherche-Werkzeuge
 * (catalog.search / get_item / get_evidence / get_document / get_changes / get_related_items). Nur öffentliche Catalogs liegen zentral vor.
 */
final class KnowledgeQuery
{
    public const DOC_TYPES = ['html', 'json', 'text', 'markdown', 'pdf'];

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Volltextsuche über Einträge und Dokumentabschnitte (öffentliche, aktive Catalogs). Ohne Suchbegriff: neueste Einträge.
     * @return list<array<string,mixed>>
     */
    public function search(string $q, string $catalog = '', int $limit = 10): array
    {
        $q = trim(mb_substr($q, 0, 200));
        $limit = max(1, min(30, $limit));
        if ($q === '') {
            $st = $this->pdo->prepare("SELECT r.id, c.catalog_key AS catalog, r.title, r.canonical_url AS url, r.published_at, SUBSTRING(r.summary, 1, 300) AS summary, 'record' AS kind FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.enabled = 1 AND (? = '' OR c.catalog_key = ?) ORDER BY r.published_at DESC, r.id DESC LIMIT 30");
            $st->execute([$catalog, $catalog]);
            return array_slice($st->fetchAll(), 0, $limit);
        }
        $st = $this->pdo->prepare("SELECT r.id, c.catalog_key AS catalog, r.title, r.canonical_url AS url, r.published_at, SUBSTRING(r.summary, 1, 300) AS summary, 'record' AS kind, MATCH(r.title, r.summary) AGAINST (? IN NATURAL LANGUAGE MODE) AS score
            FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.enabled = 1 AND (? = '' OR c.catalog_key = ?) AND MATCH(r.title, r.summary) AGAINST (? IN NATURAL LANGUAGE MODE) ORDER BY score DESC LIMIT 30");
        $st->execute([$q, $catalog, $catalog, $q]);
        $out = array_slice($st->fetchAll(), 0, $limit);
        $sec = $this->pdo->prepare("SELECT d.id AS doc_id, c.catalog_key AS catalog, d.title, d.url, s.heading, SUBSTRING(s.body, 1, 300) AS summary, 'section' AS kind FROM technical_document_sections s JOIN technical_documents d ON d.id = s.doc_id JOIN catalogs c ON c.id = d.catalog_id
            WHERE c.enabled = 1 AND d.status = 'ok' AND (? = '' OR c.catalog_key = ?) AND MATCH(s.heading, s.body) AGAINST (? IN NATURAL LANGUAGE MODE) LIMIT 10");
        $sec->execute([$catalog, $catalog, $q]);
        return array_merge($out, array_slice($sec->fetchAll(), 0, max(0, $limit - count($out) > 0 ? 5 : 0)));
    }

    /**
     * Auswahl für eine Recherche (Orchestrator, Phase „SQL-Selektion“): Einträge der Catalogs seit einem Zeitpunkt, wichtigste zuerst, mit wenigen Fakten und der Zahl der Belege.
     * @param list<string> $keys @return list<array<string,mixed>>
     */
    public function select(array $keys, string $since, int $limit, string $detail = 'standard', bool $completeReplay = false): array
    {
        // Nur Wegwerf-Catalogs der isolierten Engineering-Transaktion dürfen die Stichprobe vollständig projizieren.
        if ($completeReplay && (count($keys) !== 1 || preg_match('/^replay-[0-9a-f]{12}$/', $keys[0]) !== 1 || !$this->pdo->inTransaction())) {
            throw new \InvalidArgumentException('complete_replay_only');
        }
        $t = strtotime($since);
        $from = $completeReplay ? '1000-01-01 00:00:00' : gmdate('Y-m-d H:i:s', $t === false ? time() - 7 * 86400 : $t);
        $limit = max(1, min($completeReplay ? \BlogSite\Catalog\EngineeringReplay::MAX_RECORDS : 100, $limit));
        $perSource = $completeReplay ? $limit : 30;
        $candidateLimit = $completeReplay ? $limit : 150;
        $out = [];
        $st = $this->pdo->prepare('SELECT r.id, c.catalog_key AS catalog, r.source_id AS source, r.external_id, r.attributes, r.title, r.summary, r.canonical_url AS url, r.published_at, r.vendor, r.classification, r.trust_level, r.content_hash, r.revisions, r.retrieved_at, r.enrichment_hash, r.enriched_at,
            (SELECT COUNT(*) FROM evidence_records e WHERE e.record_id = r.id) AS evidence FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id
            WHERE c.catalog_key = ? AND c.enabled = 1 AND r.source_id = ? AND r.classification <> \'lookup\' AND (COALESCE(r.updated_at, r.published_at, r.retrieved_at) >= ? OR r.enriched_at >= ?) ORDER BY r.relevance_score DESC, r.published_at DESC, r.id DESC LIMIT ' . $candidateLimit);
        $sq = $this->pdo->prepare('SELECT DISTINCT r.source_id FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = ? AND c.enabled = 1 AND r.classification <> \'lookup\' AND (COALESCE(r.updated_at, r.published_at, r.retrieved_at) >= ? OR r.enriched_at >= ?)');
        $fq = $this->pdo->prepare('SELECT t.name AS entity, f.predicate, f.value, f.origin FROM evidence_records e JOIN fact_evidence x ON x.evidence_id = e.id JOIN technical_facts f ON f.id = x.fact_id JOIN technical_entities t ON t.id = f.entity_id WHERE e.record_id = ? ORDER BY f.id LIMIT 5');
        foreach (array_slice(array_values(array_unique($keys)), 0, 10) as $k) {
            $sq->execute([$k, $from, $from]);
            foreach ($sq->fetchAll(PDO::FETCH_COLUMN) as $src) { // je Quelle die jüngsten Einträge: eine große Quelle verdrängt die anderen nicht schon in der Abfrage
                $st->execute([$k, (string) $src, $from, $from]);
                $cand = $st->fetchAll();
                // Kandidatenvorauswahl (F-04): Datensätze, deren Kennung in mehreren Quellen belegt ist, vor reinen Neuheiten; stabil nach Relevanz/Datum
                $breadth = $this->sourceBreadth(array_map(static fn($r) => (int) $r['id'], $cand));
                if ($breadth) {
                    usort($cand, static fn($x, $y) => ($breadth[(int) $y['id']] ?? 1) <=> ($breadth[(int) $x['id']] ?? 1)); // usort ist stabil: Relevanz-/Datumsreihenfolge bleibt innerhalb gleicher Breite
                }
                foreach (array_slice($cand, 0, $perSource) as $r) {
                    $fq->execute([$r['id']]);
                    $r['facts'] = $fq->fetchAll();
                    $r['_b'] = $breadth[(int) $r['id']] ?? 1;
                    $out[] = $r;
                }
            }
        }
        usort($out, static fn($a, $b) => ($b['_b'] <=> $a['_b']) ?: strcmp((string) $b['published_at'], (string) $a['published_at'])); // innerhalb jeder Quelle zuerst Mehrquellen-Einträge (F-04)
        // Quellen im Wechsel berücksichtigen, damit eine große Quelle (z. B. Advisories) nicht alle anderen (z. B. KEV, MSRC) verdrängt
        $by = [];
        foreach ($out as $r) {
            $by[(string) $r['catalog'] . '/' . (string) $r['source']][] = $r;
        }
        $mix = [];
        while (count($mix) < $limit && $by) {
            foreach ($by as $k => &$rows) {
                $mix[] = array_shift($rows);
                if (!$rows) {
                    unset($by[$k]);
                }
                if (count($mix) >= $limit) {
                    break;
                }
            }
            unset($rows);
        }
        $mix = $this->withSiblings($mix, $from, $limit);
        foreach ($mix as &$mr) {
            unset($mr['_b']);
        }
        unset($mr);
        usort($mix, static fn($a, $b) => strcmp((string) $b['published_at'], (string) $a['published_at']));
        // Darstellungsregeln und Kennungstypen kommen aus der Catalog-Definition (JSON), nicht aus dem Code
        $repo = new \BlogSite\Catalog\CatalogRepository($this->pdo, $this->now);
        $meta = [];
        foreach (array_unique(array_map(static fn($r) => (string) $r['catalog'], $mix)) as $ck) {
            $def = $repo->get($ck)['definition'] ?? [];
            $meta[$ck] = ['display' => [], 'types' => []];
            foreach ((array) ($def['sources'] ?? []) as $s) {
                if (!empty($s['display'])) {
                    $meta[$ck]['display'][(string) $s['id']] = $s['display'];
                }
                if (!empty($s['enabled']) && !empty($s['lookup']['keyType'])) {
                    $meta[$ck]['types'][(string) $s['lookup']['keyType']] = true;
                }
            }
        }
        // Anreicherung (Lookup-Quellen, ADR-CATALOG-016): Kennzahlen und Beschreibung je Kennung (CVE) den Einträgen zuordnen
        $eq = $this->pdo->prepare("SELECT r.source_id, r.summary, r.attributes FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = ? AND c.enabled = 1 AND r.classification = 'lookup' AND r.external_id = ? ORDER BY r.source_id LIMIT 6");
        $cache = [];
        $iq = $rq = null;
        try { // Universelle Anreicherung (ADR-CATALOG-024): erkannte Kennungen und Referenzen; ohne Migration 055 entfällt der Zusatz
            $iq = $this->pdo->prepare('SELECT DISTINCT id_type, id_value FROM catalog_item_identifiers WHERE record_id = ? ORDER BY id_type, id_value LIMIT 12');
            $rq = $this->pdo->prepare('SELECT url FROM catalog_item_references WHERE record_id = ? ORDER BY url LIMIT 5');
        } catch (\Throwable) {
            $iq = $rq = null;
        }
        foreach ($mix as &$m) {
            if ($iq !== null && $rq !== null) {
                try {
                    $iq->execute([(int) $m['id']]);
                    $rq->execute([(int) $m['id']]);
                    $m['identifiers'] = array_map(static fn($x) => $x['id_type'] . ':' . $x['id_value'], $iq->fetchAll());
                    $m['references'] = $rq->fetchAll(PDO::FETCH_COLUMN);
                } catch (\Throwable) {
                    $iq = $rq = null;
                }
            }
            $at = json_decode((string) $m['attributes'], true);
            $m['attributes'] = is_array($at) ? array_slice($at, 0, 8) : [];
            $disp = $meta[(string) $m['catalog']]['display'][(string) $m['source']] ?? null;
            if ($disp) {
                $m['display'] = $disp;
            }
            $hay = (string) $m['external_id'] . ' ' . (string) $m['title'] . ' ' . implode(' ', array_map('strval', $m['attributes']));
            $found = [];
            foreach (array_keys($meta[(string) $m['catalog']]['types']) as $type) { // nur Kennungstypen, für die der Catalog eine Lookup-Quelle hat
                preg_match_all(\BlogSite\Catalog\CatalogSchema::KEY_PATTERNS[$type], $hay, $ids);
                foreach ($ids[0] as $x) {
                    $found[] = $type === 'ghsa' ? 'GHSA' . strtolower(substr($x, 4)) : strtoupper($x);
                }
            }
            $m['enrich'] = [];
            foreach (array_slice(array_unique($found), 0, 3) as $cve) {
                $ck = $m['catalog'] . '|' . $cve;
                if (!isset($cache[$ck])) {
                    $eq->execute([(string) $m['catalog'], $cve]);
                    $cache[$ck] = [];
                    foreach ($eq->fetchAll() as $e) {
                        $a = json_decode((string) $e['attributes'], true);
                        $cache[$ck][] = ['id' => $cve, 'source' => (string) $e['source_id'], 'summary' => mb_substr((string) $e['summary'], 0, 300), 'attributes' => is_array($a) ? $a : []];
                    }
                }
                array_push($m['enrich'], ...$cache[$ck]);
            }
            if ($m['enrich'] === []) {
                unset($m['enrich']);
            }
        }
        unset($m);
        $kv = (new KnowledgeItem($this->pdo))->forRecords(array_map(static fn($r) => (int) $r['id'], $mix), $detail);
        foreach ($mix as &$m) {
            $m['knowledge'] = $kv[(int) $m['id']] ?? null;
            $m['enrichmentHash'] = $m['enrichment_hash'] ?: null;
            unset($m['enrichment_hash']);
        }
        unset($m);
        return $mix;
    }

    /** @return ?array<string,mixed> */
    public function getItem(int $id, string $detail = 'full'): ?array
    {
        $st = $this->pdo->prepare('SELECT r.id, c.catalog_key AS catalog, r.source_id, r.external_id, r.title, r.summary, r.canonical_url AS url, r.published_at, r.updated_at, r.vendor, r.products, r.classification, r.trust_level, r.revisions, r.retrieved_at FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE r.id = ? AND c.enabled = 1');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        $row['knowledge'] = (new KnowledgeItem($this->pdo))->forRecords([$id], $detail)[$id] ?? null;
        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function getEvidence(int $recordId): array
    {
        $st = $this->pdo->prepare('SELECT e.id, e.source_url, e.content_hash, e.excerpt, e.retrieved_at FROM evidence_records e WHERE e.record_id = ? ORDER BY e.id DESC LIMIT 20');
        $st->execute([$recordId]);
        $out = $st->fetchAll();
        foreach ($out as &$e) {
            $f = $this->pdo->prepare('SELECT t.name AS entity, f.predicate, f.value, f.origin, f.status FROM fact_evidence x JOIN technical_facts f ON f.id = x.fact_id JOIN technical_entities t ON t.id = f.entity_id WHERE x.evidence_id = ? LIMIT 20');
            $f->execute([$e['id']]);
            $e['facts'] = $f->fetchAll();
        }
        return $out;
    }

    /** @return ?array<string,mixed> */
    public function getDocument(string $url): ?array
    {
        $st = $this->pdo->prepare('SELECT id, url, title, content_type, content_hash, status, fetched_at FROM technical_documents WHERE url_hash = ? ORDER BY fetched_at DESC LIMIT 1');
        $st->execute([hash('sha256', $url)]);
        $d = $st->fetch();
        if (!$d) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT position, heading, body FROM technical_document_sections WHERE doc_id = ? ORDER BY position LIMIT 40');
        $s->execute([$d['id']]);
        $d['sections'] = $s->fetchAll();
        return $d;
    }

    /**
     * Öffentliche Dokumentabschnitte durchsuchen (F-25, MCP knowledge_search_documents): nur aktivierte, öffentliche Catalogs und Dokumente mit Status ok.
     * Relevanz = Volltext-Score; Ausgabe mit Seitenführung (offset), Gesamtzahl und Zeichenbudget (maxChars, grobes Tokenbudget: etwa 4 Zeichen je Token).
     * @return array{total:int, items:list<array<string,mixed>>, truncated:bool, nextOffset:?int, charsUsed:int}
     */
    public function searchPublicSections(string $q, string $catalog = '', int $limit = 8, int $offset = 0, int $maxChars = 6000): array
    {
        $q = trim(mb_substr($q, 0, 200));
        $limit = max(1, min(20, $limit));
        $offset = max(0, min(500, $offset));
        $maxChars = max(500, min(20000, $maxChars));
        if (mb_strlen($q) < 3) {
            throw new \InvalidArgumentException('Suchbegriff: mindestens 3 Zeichen.');
        }
        $cnt = $this->pdo->prepare("SELECT COUNT(*) FROM technical_document_sections s JOIN technical_documents d ON d.id = s.doc_id JOIN catalogs c ON c.id = d.catalog_id WHERE c.enabled = 1 AND c.visibility = 'public' AND d.status = 'ok' AND (? = '' OR c.catalog_key = ?) AND MATCH(s.heading, s.body) AGAINST (? IN NATURAL LANGUAGE MODE)");
        $cnt->execute([$catalog, $catalog, $q]);
        $total = (int) $cnt->fetchColumn();
        $st = $this->pdo->prepare("SELECT d.id AS doc_id, c.catalog_key AS catalog, d.source_id, d.url, d.title, d.content_type, d.fetched_at, d.content_hash, d.parent_record_id, s.position, s.heading, s.body, MATCH(s.heading, s.body) AGAINST (? IN NATURAL LANGUAGE MODE) AS score
            FROM technical_document_sections s JOIN technical_documents d ON d.id = s.doc_id JOIN catalogs c ON c.id = d.catalog_id WHERE c.enabled = 1 AND c.visibility = 'public' AND d.status = 'ok' AND (? = '' OR c.catalog_key = ?) AND MATCH(s.heading, s.body) AGAINST (? IN NATURAL LANGUAGE MODE) ORDER BY score DESC, d.id, s.position LIMIT 521");
        $st->execute([$q, $catalog, $catalog, $q]);
        $rows = array_slice($st->fetchAll(), $offset, $limit + 1); // höchstens 500 + 20 + 1 Zeilen; Seitenführung über offset
        $items = [];
        $used = 0;
        $more = count($rows) > $limit;
        foreach (array_slice($rows, 0, $limit) as $r) {
            $room = $maxChars - $used;
            if ($room < 120 && $items !== []) {
                $more = true;
                break;
            }
            $body = trim((string) $r['body']);
            $ex = mb_substr($body, 0, min(600, max(100, $room - mb_strlen((string) $r['heading']))));
            $used += mb_strlen($ex) + mb_strlen((string) $r['heading']);
            $items[] = ['documentId' => (int) $r['doc_id'], 'catalog' => (string) $r['catalog'], 'url' => (string) $r['url'], 'host' => (string) (parse_url((string) $r['url'], PHP_URL_HOST) ?: ''), 'title' => (string) $r['title'], 'type' => (string) $r['content_type'],
                'section' => (int) $r['position'], 'heading' => (string) $r['heading'], 'excerpt' => $ex, 'excerptTruncated' => mb_strlen($body) > mb_strlen($ex), 'relevance' => round((float) $r['score'], 4),
                'provenance' => ['catalog' => (string) $r['catalog'], 'sourceId' => (string) $r['source_id'], 'url' => (string) $r['url'], 'fetchedAt' => (string) $r['fetched_at'], 'contentHash' => (string) $r['content_hash'], 'recordId' => $r['parent_record_id'] !== null ? (int) $r['parent_record_id'] : null]];
        }
        return ['total' => $total, 'items' => $items, 'truncated' => $more || $total > $offset + count($items), 'nextOffset' => ($offset + count($items) < $total && $items !== []) ? $offset + count($items) : null, 'charsUsed' => $used];
    }

    /**
     * Ein öffentliches Dokument mit Abschnitten, seitenweise und mit Zeichenbudget (F-25, MCP knowledge_get_document). Nur aktivierte, öffentliche Catalogs.
     * @return ?array<string,mixed>
     */
    public function getPublicDocument(string $url, int $id, int $from = 0, int $count = 5, int $maxChars = 8000): ?array
    {
        $from = max(0, min(500, $from));
        $count = max(1, min(10, $count));
        $maxChars = max(500, min(20000, $maxChars));
        $st = $this->pdo->prepare($id > 0
            ? "SELECT d.id, c.catalog_key AS catalog, d.source_id, d.url, d.title, d.content_type, d.content_hash, d.status, d.fetched_at, d.parent_record_id FROM technical_documents d JOIN catalogs c ON c.id = d.catalog_id WHERE c.enabled = 1 AND c.visibility = 'public' AND d.id = ? LIMIT 1"
            : "SELECT d.id, c.catalog_key AS catalog, d.source_id, d.url, d.title, d.content_type, d.content_hash, d.status, d.fetched_at, d.parent_record_id FROM technical_documents d JOIN catalogs c ON c.id = d.catalog_id WHERE c.enabled = 1 AND c.visibility = 'public' AND d.url_hash = ? ORDER BY d.fetched_at DESC LIMIT 1");
        $st->execute([$id > 0 ? $id : hash('sha256', $url)]);
        $d = $st->fetch();
        if (!$d) {
            return null;
        }
        $tot = $this->pdo->prepare('SELECT COUNT(*) FROM technical_document_sections WHERE doc_id = ?');
        $tot->execute([$d['id']]);
        $total = (int) $tot->fetchColumn();
        $mt = $this->pdo->prepare('SELECT truncated, original_chars, stored_chars, revision, extraction_status, index_status, quality_status, quality_metrics, quality_causes, unreliable_pages, doc_type, season, doc_class, parent_record_id FROM technical_documents WHERE id = ?');
        $mt->execute([$d['id']]);
        $meta = $mt->fetch() ?: [];
        $s = $this->pdo->prepare('SELECT position, heading, body FROM technical_document_sections WHERE doc_id = ? AND position >= ? ORDER BY position LIMIT 10');
        $s->execute([$d['id'], $from]);
        $sections = [];
        $used = 0;
        foreach (array_slice($s->fetchAll(), 0, $count) as $r) {
            $room = $maxChars - $used;
            if ($room < 120 && $sections !== []) {
                break;
            }
            $body = trim((string) $r['body']);
            $text = mb_substr($body, 0, max(120, $room));
            $used += mb_strlen($text);
            $sections[] = ['position' => (int) $r['position'], 'heading' => (string) $r['heading'], 'text' => $text, 'truncated' => mb_strlen($body) > mb_strlen($text)];
        }
        $next = $sections === [] ? null : (int) end($sections)['position'] + 1;
        return ['documentId' => (int) $d['id'], 'catalog' => (string) $d['catalog'], 'url' => (string) $d['url'], 'host' => (string) (parse_url((string) $d['url'], PHP_URL_HOST) ?: ''), 'title' => (string) $d['title'], 'type' => (string) $d['content_type'], 'status' => (string) $d['status'],
            'provenance' => ['catalog' => (string) $d['catalog'], 'sourceId' => (string) $d['source_id'], 'url' => (string) $d['url'], 'fetchedAt' => (string) $d['fetched_at'], 'contentHash' => (string) $d['content_hash'], 'recordId' => $d['parent_record_id'] !== null ? (int) $d['parent_record_id'] : null],
            'documentTruncated' => isset($meta['truncated']) && $meta['truncated'] !== null ? (bool) $meta['truncated'] : null, 'originalChars' => isset($meta['original_chars']) ? (int) $meta['original_chars'] : null, 'storedChars' => isset($meta['stored_chars']) ? (int) $meta['stored_chars'] : null,
            'quality' => self::qualityOf($meta), 'revision' => (int) ($meta['revision'] ?? 1), 'extractionStatus' => $meta['extraction_status'] ?? null, 'indexStatus' => $meta['index_status'] ?? null, 'docType' => $meta['doc_type'] ?? null, 'season' => isset($meta['season']) ? (int) $meta['season'] : null, 'docClass' => $meta['doc_class'] ?? null, 'parentRecordId' => isset($meta['parent_record_id']) ? (int) $meta['parent_record_id'] : null,
            'totalSections' => $total, 'returnedSections' => count($sections), 'sections' => $sections, 'truncated' => $next !== null && $next < $total, 'nextSection' => $next !== null && $next < $total ? $next : null, 'charsUsed' => $used];
    }

    /** Geänderte Einträge (neue Revisionen) seit einem Zeitpunkt. @return list<array<string,mixed>> */
    public function getChanges(string $catalog, string $since, int $limit = 20): array
    {
        $t = strtotime($since);
        $from = gmdate('Y-m-d H:i:s', $t === false ? time() - 7 * 86400 : $t);
        $st = $this->pdo->prepare("SELECT r.id AS record_id, c.catalog_key AS catalog, v.revision_no, v.title, v.retrieved_at FROM catalog_record_revisions v JOIN catalog_records r ON r.id = v.record_id JOIN catalogs c ON c.id = v.catalog_id
            WHERE c.enabled = 1 AND (? = '' OR c.catalog_key = ?) AND v.revision_no > 1 AND v.retrieved_at >= ? ORDER BY v.retrieved_at DESC LIMIT 30");
        $st->execute([$catalog, $catalog, $from]);
        return array_slice($st->fetchAll(), 0, max(1, min(30, $limit)));
    }

    /** Verwandte Einträge über gemeinsame Entitäten (z. B. dieselbe CVE oder dasselbe Produkt). @return list<array<string,mixed>> */
    public function getRelated(int $recordId, int $limit = 10): array
    {
        $st = $this->pdo->prepare('SELECT DISTINCT r2.id, c.catalog_key AS catalog, r2.title, r2.canonical_url AS url, t.name AS via FROM evidence_records e JOIN fact_evidence x ON x.evidence_id = e.id JOIN technical_facts f ON f.id = x.fact_id JOIN technical_facts f2 ON f2.entity_id = f.entity_id JOIN fact_evidence x2 ON x2.fact_id = f2.id AND x2.evidence_id <> e.id
            JOIN evidence_records e2 ON e2.id = x2.evidence_id JOIN catalog_records r2 ON r2.id = e2.record_id JOIN catalogs c ON c.id = r2.catalog_id JOIN technical_entities t ON t.id = f.entity_id WHERE e.record_id = ? AND r2.id <> ? AND c.enabled = 1 LIMIT 30');
        $st->execute([$recordId, $recordId]);
        return array_slice($st->fetchAll(), 0, max(1, min(30, $limit)));
    }

    /**
     * Abgerufenes Dokument (oder eine Wissenslücke) ablegen; Abschnitte, Beleg und deterministisch extrahierte Fakten.
     * @param array<string,mixed> $in url, title, type, hash, status, record (optional), sections[{h,t}], facts[{e:{t,n},p,v}]
     * @return array{doc:int,sections:int,facts:int}
     */
    public function storeDocument(int $catalogId, string $sourceId, array $in): array
    {
        $url = (string) ($in['url'] ?? '');
        if (preg_match('#^https://[^\s<>"]{4,490}$#', $url) !== 1) {
            throw new \InvalidArgumentException('Dokument-Adresse ungültig.');
        }
        $status = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($in['status'] ?? 'ok'))) ?: 'ok';
        $type = in_array($in['type'] ?? '', self::DOC_TYPES, true) ? (string) $in['type'] : '';
        $hash = preg_match('/^[0-9a-f]{64}$/', (string) ($in['hash'] ?? '')) === 1 ? (string) $in['hash'] : hash('sha256', $url . '|' . $status);
        $rec = isset($in['record']) && is_int($in['record']) ? $in['record'] : null;
        $now = $this->ts();
        $prev = $this->pdo->prepare('SELECT id, content_hash, revision, adapter_version FROM technical_documents WHERE catalog_id = ? AND url_hash = ?'); // ADR-CATALOG-031: Revisionen nur bei geändertem Inhalt
        $prev->execute([$catalogId, hash('sha256', $url)]);
        $was = $prev->fetch();
        $this->pdo->prepare('INSERT INTO technical_documents (catalog_id, source_id, url, url_hash, title, content_type, content_hash, fetched_at, status, parent_record_id) VALUES (?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE title = VALUES(title), content_type = VALUES(content_type), content_hash = VALUES(content_hash), fetched_at = VALUES(fetched_at), status = VALUES(status), parent_record_id = VALUES(parent_record_id)')
            ->execute([$catalogId, mb_substr($sourceId, 0, 40), $url, hash('sha256', $url), mb_substr(trim((string) ($in['title'] ?? '')), 0, 300), $type, $hash, $now, mb_substr($status, 0, 20), $rec]);
        $q = $this->pdo->prepare('SELECT id FROM technical_documents WHERE catalog_id = ? AND url_hash = ?');
        $q->execute([$catalogId, hash('sha256', $url)]);
        $doc = (int) $q->fetchColumn();
        $this->documentMeta($doc, $in, $status, $hash, $was === false ? null : (string) $was['content_hash'], $was === false ? 0 : (int) $was['revision'], $now, $was === false || $was['adapter_version'] === null ? null : (string) $was['adapter_version']);
        $this->pdo->prepare('DELETE FROM technical_document_sections WHERE doc_id = ?')->execute([$doc]);
        $n = 0;
        if ($status === 'ok') {
            // verlustfrei: lange Abschnitte werden geteilt, nie abgeschnitten; gekürzt wird nur oberhalb von MAX_SECTIONS und dann ausdrücklich gemeldet
            $all = [];
            $orig = 0;
            foreach (array_values((array) ($in['sections'] ?? [])) as $s) {
                if (is_array($s) && is_string($s['t'] ?? null) && trim($s['t']) !== '') {
                    $orig += mb_strlen(trim($s['t']));
                    $parts = self::chunk($s['t']);
                    foreach ($parts as $k => $part) {
                        $h = trim((string) ($s['h'] ?? ''));
                        $all[] = [count($parts) > 1 && !str_contains($h, '(Teil ') ? mb_substr(($h !== '' ? $h . ' ' : '') . '(Teil ' . ($k + 1) . '/' . count($parts) . ')', 0, 200) : mb_substr($h, 0, 200), $part];
                    }
                }
            }
            $stored = 0;
            foreach (array_slice($all, 0, self::MAX_SECTIONS) as $i => [$h, $b]) {
                $this->pdo->prepare('INSERT INTO technical_document_sections (doc_id, position, heading, body) VALUES (?,?,?,?)')->execute([$doc, $i, $h, $b]);
                $stored += mb_strlen($b);
                $n++;
            }
            $claim = is_array($in['truncation'] ?? null) ? $in['truncation'] : [];
            $origAgent = isset($claim['originalChars']) && is_int($claim['originalChars']) && $claim['originalChars'] >= 0 ? min($claim['originalChars'], 100_000_000) : null;
            $trunc = count($all) > self::MAX_SECTIONS || !empty($claim['truncated']);
            $this->pdo->prepare('UPDATE technical_documents SET truncated = ?, original_chars = ?, stored_chars = ? WHERE id = ?')->execute([$trunc ? 1 : 0, max($origAgent ?? 0, $orig), $stored, $doc]);
        }
        $this->classification($doc, $in, $rec);
        $facts = 0;
        if ($status === 'ok' && is_array($in['facts'] ?? null) && $in['facts']) {
            $kn = new KnowledgeRepository($this->pdo, $this->now);
            $ev = $kn->evidence($catalogId, $rec, $url, $hash, (string) ($in['title'] ?? $url));
            foreach (array_slice($in['facts'], 0, 30) as $f) {
                try {
                    $e = is_array($f) && is_array($f['e'] ?? null) ? $f['e'] : [];
                    $kn->addFact($kn->entity((string) ($e['t'] ?? ''), (string) ($e['n'] ?? '')), (string) ($f['p'] ?? ''), (string) ($f['v'] ?? ''), 'extracted', $ev);
                    $facts++;
                } catch (\InvalidArgumentException) {
                    continue;
                }
            }
        }
        $tables = $status === 'ok' ? $this->storeTables($doc, (array) ($in['tables'] ?? [])) : 0;
        return ['doc' => $doc, 'sections' => $n, 'facts' => $facts, 'tables' => $tables];
    }

    /** Erweiterte Dokumentangaben (ADR-CATALOG-031, M8): Revision bei Inhaltsänderung, Extraktions-/Indexstatus, Adapterversion, Größe, Datenklasse, Gültigkeit. @param array<string,mixed> $in */
    private const MAX_SECTIONS = 200;
    private const CHUNK = 3500;

    /** Text in Stücke ≤ CHUNK teilen (Absatz, Zeile, Satz, sonst hart); gleiche Regel wie im Agent (extract.mjs chunkText). @return list<string> */
    public static function chunk(string $text): array
    {
        $out = [];
        $rest = trim($text);
        while (mb_strlen($rest) > 4000) {
            $win = mb_substr($rest, 0, self::CHUNK);
            $cut = (int) (mb_strrpos($win, "\n\n") ?: 0);
            if ($cut < self::CHUNK * 0.5) {
                $cut = (int) (mb_strrpos($win, "\n") ?: 0);
            }
            if ($cut < self::CHUNK * 0.5 && preg_match_all('/[.!?…]["\')\]]?\s/u', $win, $m, PREG_OFFSET_CAPTURE) > 0) {
                $last = end($m[0]);
                $cut = mb_strlen(substr($win, 0, $last[1] + strlen($last[0])));
            }
            if ($cut < self::CHUNK * 0.3) {
                $cut = self::CHUNK;
            }
            $out[] = trim(mb_substr($rest, 0, $cut));
            $rest = trim(mb_substr($rest, $cut));
        }
        if ($rest !== '') {
            $out[] = $rest;
        }
        return $out;
    }

    /** Dokumenttyp, Saison, Klasse und übergeordneten Datensatz ablegen (alles optional; Datensatz über die Adresse im selben Catalog). */
    private function classification(int $doc, array $in, ?int $rec): void
    {
        $type = is_string($in['docType'] ?? null) && preg_match('/^[a-z][a-z0-9_-]{0,23}$/', $in['docType']) === 1 ? $in['docType'] : null;
        $class = is_string($in['docClass'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,24}$/', $in['docClass']) === 1 ? $in['docClass'] : null;
        $season = isset($in['season']) && is_int($in['season']) && $in['season'] >= 1900 && $in['season'] <= 2100 ? $in['season'] : null;
        $this->pdo->prepare('UPDATE technical_documents SET doc_type = ?, season = ?, doc_class = ? WHERE id = ?')->execute([$type, $season, $class, $doc]);
        if ($rec === null && is_string($in['parentUrl'] ?? null) && preg_match('#^https://[^\s<>"]{4,490}$#', $in['parentUrl']) === 1) {
            $this->pdo->prepare('UPDATE technical_documents d SET d.parent_record_id = (SELECT r.id FROM catalog_records r WHERE r.catalog_id = d.catalog_id AND r.canonical_url = ? ORDER BY r.id LIMIT 1) WHERE d.id = ? AND d.parent_record_id IS NULL')->execute([$in['parentUrl'], $doc]);
        }
    }

    /**
     * Textqualität aus der Agent-Meldung (nur bekannte Schlüssel, feste Muster und Grenzen; Unbekanntes wird verworfen, nie ergänzt).
     * @param array<string,mixed> $in @return array{status:string,metrics:string,causes:string,pages:string}|null
     */
    private static function cleanQuality(array $in): ?array
    {
        $q = $in['quality'] ?? null;
        if (!is_array($q) || !in_array($q['status'] ?? '', ['good', 'degraded', 'unreliable', 'empty'], true)) {
            return null;
        }
        $m = [];
        foreach (['pagesTotal', 'pagesWithText', 'pagesGood', 'pageCoverage', 'chars', 'controlRatio', 'replacementRatio', 'privateUseRatio', 'undecodedRatio', 'fontsTotal', 'fontsUndecodable'] as $k) {
            if (isset($q['metrics'][$k]) && (is_int($q['metrics'][$k]) || is_float($q['metrics'][$k])) && $q['metrics'][$k] >= 0 && $q['metrics'][$k] < 1e10) {
                $m[$k] = $q['metrics'][$k];
            }
        }
        $c = array_values(array_unique(array_filter(array_map(static fn($x): string => is_string($x) && preg_match('/^[a-z0-9_:]{1,40}$/', $x) === 1 ? $x : '', array_slice((array) ($q['causes'] ?? []), 0, 12)))));
        $p = array_values(array_unique(array_filter(array_map(static fn($x): int => is_int($x) && $x >= 1 && $x <= 100000 ? $x : 0, array_slice((array) ($q['unreliablePages'] ?? []), 0, 60)))));
        return ['status' => (string) $q['status'], 'metrics' => (string) json_encode($m === [] ? new \stdClass() : $m), 'causes' => mb_substr(implode(',', $c), 0, 400), 'pages' => mb_substr(implode(',', $p), 0, 400)];
    }

    /** Qualität eines Dokuments für MCP/Cockpit; NULL-Status = nie bewertet (unbekannt, nicht „gut“). @param array<string,mixed> $r @return array<string,mixed> */
    public static function qualityOf(array $r): array
    {
        $st = $r['quality_status'] ?? null;
        return $st === null ? ['status' => 'unknown'] : ['status' => (string) $st, 'reliable' => $st === 'good', 'metrics' => json_decode((string) ($r['quality_metrics'] ?? '{}'), true) ?: new \stdClass(),
            'causes' => ($r['quality_causes'] ?? '') === '' ? [] : explode(',', (string) $r['quality_causes']), 'unreliablePages' => ($r['unreliable_pages'] ?? '') === '' ? [] : array_map('intval', explode(',', (string) $r['unreliable_pages']))];
    }

    private function documentMeta(int $doc, array $in, string $status, string $hash, ?string $oldHash, int $oldRev, string $now, ?string $oldAdapter = null): void
    {
        $ad0 = is_string($in['adapterVersion'] ?? null) && preg_match('/^[A-Za-z0-9_.:-]{1,32}$/', $in['adapterVersion']) === 1 ? $in['adapterVersion'] : null;
        $adapterChanged = $oldAdapter !== null && $ad0 !== null && $oldAdapter !== $ad0; // erneute Extraktion mit neuem Adapter: eigene Revision, die alte bleibt in der Historie
        $rev = $oldHash === null ? 1 : (($oldHash !== $hash || $adapterChanged) && $status === 'ok' ? $oldRev + 1 : max(1, $oldRev));
        $qual = self::cleanQuality($in);
        $hasSections = false;
        foreach ((array) ($in['sections'] ?? []) as $s) {
            if (is_array($s) && is_string($s['t'] ?? null) && trim($s['t']) !== '') {
                $hasSections = true;
                break;
            }
        }
        $ext = in_array($in['extraction'] ?? '', ['ok', 'partial', 'not_extractable', 'failed'], true) ? (string) $in['extraction'] : ($status === 'ok' ? 'ok' : 'failed');
        $class = in_array($in['dataClass'] ?? '', \BlogSite\Catalog\FactSchemas::DATA_CLASSES, true) ? (string) $in['dataClass'] : null;
        $until = is_string($in['validUntil'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $in['validUntil']) === 1 ? $in['validUntil'] : null;
        $ad = is_string($in['adapterVersion'] ?? null) && preg_match('/^[A-Za-z0-9_.:-]{1,32}$/', $in['adapterVersion']) === 1 ? $in['adapterVersion'] : null;
        $bytes = isset($in['bytes']) && is_int($in['bytes']) && $in['bytes'] >= 0 ? min($in['bytes'], 2_000_000_000) : null;
        $this->pdo->prepare('UPDATE technical_documents SET revision = ?, extraction_status = ?, index_status = ?, adapter_version = ?, bytes = ?, data_class = ?, valid_until = ? WHERE id = ?')
            ->execute([$rev, $qual !== null && $qual['status'] !== 'good' && $ext === 'ok' ? 'partial' : $ext, $status !== 'ok' || !$hasSections ? 'none' : ($qual !== null && $qual['status'] !== 'good' ? 'degraded' : 'indexed'), $ad, $bytes, $class, $until, $doc]);
        $this->pdo->prepare('UPDATE technical_documents SET quality_status = ?, quality_metrics = ?, quality_causes = ?, unreliable_pages = ? WHERE id = ?')
            ->execute([$qual['status'] ?? null, $qual['metrics'] ?? null, $qual['causes'] ?? null, $qual['pages'] ?? null, $doc]);
        if ($status === 'ok' && ($oldHash === null || $oldHash !== $hash || $adapterChanged)) {
            $this->pdo->prepare('INSERT INTO technical_document_revisions (doc_id, revision, content_hash, fetched_at, adapter_version, quality_status) VALUES (?,?,?,?,?,?)')->execute([$doc, $rev, $hash, $now, $ad, $qual['status'] ?? null]);
            $this->pdo->prepare('DELETE FROM technical_document_revisions WHERE doc_id = ? AND id NOT IN (SELECT id FROM (SELECT id FROM technical_document_revisions WHERE doc_id = ? ORDER BY id DESC LIMIT 20) x)')->execute([$doc, $doc]);
        }
    }

    /** Tabellenstruktur statt Fließtext: Kopf, Zeilenzahl, begrenzte Stichprobe (höchstens 10 Tabellen, 20 Zeilen). @param list<mixed> $tables */
    private function storeTables(int $doc, array $tables): int
    {
        $this->pdo->prepare('DELETE FROM technical_document_tables WHERE doc_id = ?')->execute([$doc]);
        $n = 0;
        foreach (array_slice(array_values($tables), 0, 10) as $i => $t) {
            if (!is_array($t) || !is_array($t['header'] ?? null)) {
                continue;
            }
            $header = json_encode(array_slice(array_map(static fn($h) => mb_substr((string) $h, 0, 80), array_values($t['header'])), 0, 40), JSON_UNESCAPED_UNICODE);
            $rows = array_slice(array_values(array_filter((array) ($t['rows'] ?? []), 'is_array')), 0, 20);
            $sample = json_encode(array_map(static fn($r) => array_slice(array_map(static fn($c) => mb_substr((string) $c, 0, 120), array_values($r)), 0, 40), $rows), JSON_UNESCAPED_UNICODE);
            $this->pdo->prepare('INSERT INTO technical_document_tables (doc_id, position, heading, header, row_count, sample) VALUES (?,?,?,?,?,?)')
                ->execute([$doc, $i, mb_substr(trim((string) ($t['heading'] ?? '')), 0, 200), (string) $header, max(0, min(1_000_000, (int) ($t['rowCount'] ?? count($rows)))), $sample === false || strlen($sample) > 60000 ? null : $sample]);
            $n++;
        }
        return $n;
    }

    /** Wissenslücken: Referenzen, die nicht abgerufen werden konnten. @return list<array{catalog:string,url:string,status:string,fetched_at:string}> */
    public function gaps(string $catalog = '', int $limit = 50): array
    {
        $st = $this->pdo->prepare("SELECT c.catalog_key AS catalog, d.url, d.status, d.fetched_at FROM technical_documents d JOIN catalogs c ON c.id = d.catalog_id WHERE d.status <> 'ok' AND (? = '' OR c.catalog_key = ?) ORDER BY d.fetched_at DESC LIMIT 100");
        $st->execute([$catalog, $catalog]);
        return array_slice($st->fetchAll(), 0, max(1, min(100, $limit)));
    }

    /**
     * Auswahl nach fachlicher Entität (ADR-CATALOG-029): Datensätze verschiedener Quellen mit derselben Kennung (z. B. CVE) werden gemeinsam
     * ausgewählt, damit die Herkunft aus mehreren Quellen nicht an der Quellenverteilung scheitert. Das Limit bleibt hart; je Ausgangseintrag
     * höchstens 5 weitere Quellen-Datensätze, nur im selben Catalog und Zeitfenster, nie Lookup-Datensätze.
     *
     * @param list<array<string,mixed>> $mix
     * @return list<array<string,mixed>>
     */
    private function withSiblings(array $mix, string $from, int $limit): array
    {
        if (count($mix) < 2) {
            return $mix;
        }
        try {
            $iq = $this->pdo->prepare('SELECT DISTINCT id_type, id_value FROM catalog_item_identifiers WHERE record_id = ? LIMIT 12');
            $sib = $this->pdo->prepare('SELECT DISTINCT r.id FROM catalog_item_identifiers i JOIN catalog_records r ON r.id = i.record_id JOIN catalogs c ON c.id = r.catalog_id
                WHERE i.id_type = ? AND i.id_value = ? AND c.catalog_key = ? AND c.enabled = 1 AND r.id <> ? AND r.source_id <> ? AND r.classification <> \'lookup\'
                AND (COALESCE(r.updated_at, r.published_at, r.retrieved_at) >= ? OR r.enriched_at >= ?) ORDER BY r.id DESC LIMIT 5');
            $one = $this->pdo->prepare('SELECT r.id, c.catalog_key AS catalog, r.source_id AS source, r.external_id, r.attributes, r.title, r.summary, r.canonical_url AS url, r.published_at, r.vendor, r.classification, r.trust_level, r.content_hash, r.revisions, r.retrieved_at, r.enrichment_hash, r.enriched_at,
                (SELECT COUNT(*) FROM evidence_records e WHERE e.record_id = r.id) AS evidence FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE r.id = ?');
            $fq = $this->pdo->prepare('SELECT t.name AS entity, f.predicate, f.value, f.origin FROM evidence_records e JOIN fact_evidence x ON x.evidence_id = e.id JOIN technical_facts f ON f.id = x.fact_id JOIN technical_entities t ON t.id = f.entity_id WHERE e.record_id = ? ORDER BY f.id LIMIT 5');
        } catch (\Throwable) {
            return $mix; // ohne Migration 055 keine Entitätsgruppierung
        }
        $out = [];
        $have = [];
        foreach ($mix as $r) {
            if (count($out) >= $limit) {
                break;
            }
            if (isset($have[(int) $r['id']])) {
                continue;
            }
            $have[(int) $r['id']] = true;
            $out[] = $r;
            $added = 0;
            $iq->execute([(int) $r['id']]);
            foreach ($iq->fetchAll() as $ident) {
                $sib->execute([$ident['id_type'], $ident['id_value'], (string) $r['catalog'], (int) $r['id'], (string) $r['source'], $from, $from]);
                foreach ($sib->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                    if (count($out) >= $limit || $added >= 5 || isset($have[(int) $sid])) {
                        continue;
                    }
                    $one->execute([(int) $sid]);
                    $row = $one->fetch();
                    if (!$row) {
                        continue;
                    }
                    $fq->execute([(int) $sid]);
                    $row['facts'] = $fq->fetchAll();
                    $have[(int) $sid] = true;
                    $out[] = $row;
                    $added++;
                }
            }
        }
        return $out;
    }

    /**
     * Anzahl verschiedener Quellen, die dieselbe Kennung (CVE usw.) wie der Datensatz belegen (mindestens 1); leer ohne Kennungstabelle.
     *
     * @param list<int> $ids
     * @return array<int,int>
     */
    private function sourceBreadth(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        try {
            $in = implode(',', array_map('intval', $ids));
            $rows = $this->pdo->query('SELECT i.record_id, COUNT(DISTINCT r2.source_id) AS n FROM catalog_item_identifiers i JOIN catalog_item_identifiers j ON j.id_type = i.id_type AND j.id_value = i.id_value
                JOIN catalog_records r2 ON r2.id = j.record_id AND r2.classification <> \'lookup\' WHERE i.record_id IN (' . $in . ') GROUP BY i.record_id')->fetchAll();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['record_id']] = (int) $r['n'];
        }
        return $out;
    }
}
