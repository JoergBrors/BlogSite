<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

use PDO;

/**
 * Registry, Versionen, Ergebnisse, Historie und Aufbewahrung der Catalogs (ADR-CATALOG-001/011).
 * Klartext-Ergebnisse nur für öffentliche Catalogs; Bereinigung ohne Dauerprozess (opportunistisch + Button).
 */
final class CatalogRepository
{
    private const BATCH = 500;
    private const MAX_RECORDS = 200;

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(?\DateTimeImmutable $t = null): string
    {
        return ($t ?? ($this->now)())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Mitgelieferte Vorlagen (catalogs/templates/*.catalog.json), geprüft gegen das Schema; Vorlagen werden nie automatisch aktiviert.
     * @return list<array<string,mixed>> validierte Definitionen
     */
    public static function templates(?string $dir = null): array
    {
        $dir ??= dirname(__DIR__, 2) . '/catalogs/templates';
        $out = [];
        foreach (glob($dir . '/*.catalog.json') ?: [] as $f) {
            $d = json_decode((string) file_get_contents($f), true);
            try {
                $out[] = CatalogSchema::validate(is_array($d) ? $d : []);
            } catch (\InvalidArgumentException) {
                continue; // ungültige Vorlage wird nicht angeboten
            }
        }
        usort($out, static fn($a, $b) => strcmp((string) $a['name'], (string) $b['name']));
        return $out;
    }

    /** @param array<string,mixed> $def Rohdefinition @return array{id:int,version:int,changed:bool} @throws \InvalidArgumentException */
    public function save(array $def, ?string $by, bool $template = false): array
    {
        $v = CatalogSchema::validate($def);
        $json = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sum = hash('sha256', $json);
        $now = $this->ts();
        $st = $this->pdo->prepare('SELECT id, current_version FROM catalogs WHERE catalog_key = ?');
        $st->execute([$v['id']]);
        $row = $st->fetch();
        if (!$row) {
            $this->pdo->prepare('INSERT INTO catalogs (catalog_key, name, category, visibility, is_template, enabled, current_version, retention_days, history_days, created_by, created_at, updated_at) VALUES (?,?,?,?,?,0,1,?,?,?,?,?)')
                ->execute([$v['id'], $v['name'], $v['category'], $v['visibility'], $template ? 1 : 0, $v['retention_days'], $v['history_days'], $by, $now, $now]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO catalog_versions (catalog_id, version_no, definition, checksum, created_by, created_at) VALUES (?,?,?,?,?,?)')->execute([$id, 1, $json, $sum, $by, $now]);
            $this->syncRegistry($id, $v, $now);
            return ['id' => $id, 'version' => 1, 'changed' => true];
        }
        $id = (int) $row['id'];
        $cur = $this->pdo->prepare('SELECT checksum FROM catalog_versions WHERE catalog_id = ? AND version_no = ?');
        $cur->execute([$id, (int) $row['current_version']]);
        if ($cur->fetchColumn() === $sum) {
            return ['id' => $id, 'version' => (int) $row['current_version'], 'changed' => false];
        }
        $n = (int) $row['current_version'] + 1;
        $this->pdo->prepare('INSERT INTO catalog_versions (catalog_id, version_no, definition, checksum, created_by, created_at) VALUES (?,?,?,?,?,?)')->execute([$id, $n, $json, $sum, $by, $now]);
        $this->applyHead($id, $n, $v, $now);
        return ['id' => $id, 'version' => $n, 'changed' => true];
    }

    /** @param array<string,mixed> $v */
    private function applyHead(int $id, int $n, array $v, string $now): void
    {
        $this->pdo->prepare('UPDATE catalogs SET name = ?, category = ?, visibility = ?, retention_days = ?, history_days = ?, current_version = ?, updated_at = ? WHERE id = ?')
            ->execute([$v['name'], $v['category'], $v['visibility'], $v['retention_days'], $v['history_days'], $n, $now, $id]);
        $this->syncRegistry($id, $v, $now);
    }

    /** Source Registry (ADR-CATALOG-013): jede Quelle (Typ+URL) einmal, Catalogs referenzieren sie. */
    private function syncRegistry(int $catalogId, array $v, string $now): void
    {
        $this->pdo->prepare('DELETE FROM catalog_sources WHERE catalog_id = ?')->execute([$catalogId]);
        foreach ((array) ($v['sources'] ?? []) as $s) {
            $key = hash('sha256', $s['type'] . '|' . $s['url']);
            $this->pdo->prepare('INSERT INTO source_definitions (source_key, type, url, trust, created_at, updated_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)')
                ->execute([$key, $s['type'], mb_substr((string) $s['url'], 0, 500), in_array($s['trust'] ?? '', ['official', 'community'], true) ? $s['trust'] : 'official', $now, $now]);
            $q = $this->pdo->prepare('SELECT id FROM source_definitions WHERE source_key = ?');
            $q->execute([$key]);
            $this->pdo->prepare('INSERT INTO catalog_sources (catalog_id, source_id, source_def_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE source_def_id = VALUES(source_def_id)')->execute([$catalogId, $s['id'], (int) $q->fetchColumn()]);
        }
        $this->pdo->exec('DELETE d FROM source_definitions d LEFT JOIN catalog_sources c ON c.source_def_id = d.id WHERE c.source_def_id IS NULL');
    }

    /**
     * Source Registry: jede Quelle mit den Catalogs, die sie nutzen.
     * @return list<array{type:string,url:string,trust:string,check_status:string,catalogs:list<string>}>
     */
    public function registry(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT d.id, d.type, d.url, d.trust, d.check_status, c.catalog_key FROM source_definitions d JOIN catalog_sources s ON s.source_def_id = d.id JOIN catalogs c ON c.id = s.catalog_id ORDER BY d.url, c.catalog_key')->fetchAll() as $r) {
            $x = &$out[$r['id']];
            $x ??= ['type' => (string) $r['type'], 'url' => (string) $r['url'], 'trust' => (string) $r['trust'], 'check_status' => (string) $r['check_status'], 'catalogs' => []];
            $x['catalogs'][] = (string) $r['catalog_key'];
            unset($x);
        }
        return array_values($out);
    }

    /** Frühere Version wieder in Kraft setzen (als neue Version, Historie bleibt). */
    public function rollback(string $key, int $versionNo, ?string $by): array
    {
        $st = $this->pdo->prepare('SELECT v.definition FROM catalog_versions v JOIN catalogs c ON c.id = v.catalog_id WHERE c.catalog_key = ? AND v.version_no = ?');
        $st->execute([$key, $versionNo]);
        $def = $st->fetchColumn();
        if (!is_string($def)) {
            throw new \InvalidArgumentException('Version unbekannt.');
        }
        return $this->save(json_decode($def, true) ?: [], $by);
    }

    /**
     * Catalog samt Versionen, Ergebnissen und Anreicherung endgültig löschen (Kaskade über die Fremdschlüssel). Wissensspeicher-Belege bleiben,
     * verlieren nur den Catalog-Bezug. @return bool ob es den Catalog gab
     */
    public function delete(string $key): bool
    {
        $st = $this->pdo->prepare('SELECT id FROM catalogs WHERE catalog_key = ?');
        $st->execute([$key]);
        $id = $st->fetchColumn();
        if ($id === false) {
            return false;
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM catalog_activity WHERE catalog_id = ?')->execute([(int) $id]);
            $this->pdo->prepare('DELETE FROM catalog_enrich_progress WHERE catalog_id = ?')->execute([(int) $id]);
            $this->pdo->prepare('UPDATE evidence_records SET catalog_id = NULL WHERE catalog_id = ?')->execute([(int) $id]);
            $this->pdo->prepare('DELETE FROM catalogs WHERE id = ?')->execute([(int) $id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return true;
    }

    /**
     * V2-Kopie eines V1-Catalogs (ADR-CATALOG-024): neue ID, Original bleibt unverändert; Kopie und Quellen starten deaktiviert, Anreicherung ausgeschaltet ohne Regeln.
     * @param array<string,mixed> $def @return array<string,mixed> @throws \InvalidArgumentException
     */
    public static function v2Copy(array $def, string $newId): array
    {
        if ((int) ($def['schemaVersion'] ?? 1) !== 1) {
            throw new \InvalidArgumentException('Nur V1-Catalogs können als V2-Kopie angelegt werden.');
        }
        $def['schemaVersion'] = 2;
        $def['id'] = $newId;
        $def['name'] = mb_substr((string) ($def['name'] ?? $newId), 0, 110) . ' (V2)';
        foreach ($def['sources'] as &$s) {
            $s['enabled'] = false;
        }
        unset($s);
        $def['enrichment'] = ['enabled' => false, 'execution' => ['mode' => 'deterministic', 'maxRequestsPerRun' => 60, 'maxDepth' => 2, 'maxConcurrency' => 2, 'maxRunSeconds' => 120],
            'cache' => ['enabled' => true, 'scope' => 'public-global', 'negativeCacheHours' => 6, 'respectHttpCacheHeaders' => true], 'rules' => []];
        return CatalogSchema::validate($def);
    }

    public function setEnabled(string $key, bool $on): void
    {
        $this->pdo->prepare('UPDATE catalogs SET enabled = ?, updated_at = ? WHERE catalog_key = ?')->execute([$on ? 1 : 0, $this->ts(), $key]);
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->pdo->query('SELECT c.catalog_key, c.name, c.category, c.visibility, c.is_template, c.enabled, c.current_version, c.retention_days, c.history_days, c.updated_at,
            (SELECT COUNT(*) FROM catalog_records r WHERE r.catalog_id = c.id) AS records FROM catalogs c ORDER BY c.name')->fetchAll();
    }

    /** @return array<string,mixed>|null Definition der aktuellen Version samt Kopfdaten */
    public function get(string $key, ?int $version = null): ?array
    {
        $st = $this->pdo->prepare('SELECT id, enabled, current_version, is_template FROM catalogs WHERE catalog_key = ?');
        $st->execute([$key]);
        $c = $st->fetch();
        if (!$c) {
            return null;
        }
        $v = $this->pdo->prepare('SELECT definition FROM catalog_versions WHERE catalog_id = ? AND version_no = ?');
        $v->execute([(int) $c['id'], $version ?? (int) $c['current_version']]);
        $def = $v->fetchColumn();
        if (!is_string($def)) {
            return null;
        }
        return ['id' => (int) $c['id'], 'enabled' => (bool) $c['enabled'], 'version_no' => $version ?? (int) $c['current_version'], 'is_template' => (bool) $c['is_template'], 'definition' => json_decode($def, true) ?: []];
    }

    /** @return list<array<string,mixed>> */
    public function versions(string $key): array
    {
        $st = $this->pdo->prepare('SELECT v.version_no, v.checksum, v.created_by, v.created_at FROM catalog_versions v JOIN catalogs c ON c.id = v.catalog_id WHERE c.catalog_key = ? ORDER BY v.version_no DESC');
        $st->execute([$key]);
        return $st->fetchAll();
    }

    /**
     * Ergebnisse einer Quelle übernehmen (vom Agent). Idempotent über (Catalog, Quelle, external_id); Revision nur bei geändertem content_hash.
     * @param list<array<string,mixed>> $records
     * @return array{new:int,changed:int,same:int,dropped:int,purged:int}
     * @throws \InvalidArgumentException
     */
    /** Laufinfo bereinigen: Zähler als int; `c` = Fehlercodes je Abruf (nur [a-z0-9_]{1,24}, höchstens 8, Anzahl als int). @return array<string,mixed> */
    private static function cleanInfo(array $info): array
    {
        $out = array_map('intval', array_intersect_key($info, array_flip(['k', 't', 'ok', 'f', 'p'])));
        if (is_array($info['c'] ?? null)) {
            $c = [];
            foreach ($info['c'] as $code => $n) {
                if (is_string($code) && preg_match('/^[a-z0-9_]{1,24}$/', $code) === 1 && is_numeric($n) && count($c) < 8) {
                    $c[$code] = (int) $n;
                }
            }
            if ($c) {
                $out['c'] = $c;
            }
        }
        return $out;
    }

    public function ingest(string $key, string $sourceId, string $runtime, array $records, bool $drift = false, string $code = 'ok', ?string $next = null, ?array $info = null): array
    {
        $st = $this->pdo->prepare('SELECT id, visibility, current_version, retention_days FROM catalogs WHERE catalog_key = ? AND enabled = 1');
        $st->execute([$key]);
        $c = $st->fetch();
        if (!$c) {
            throw new \InvalidArgumentException('Catalog unbekannt oder nicht aktiv.');
        }
        if ($c['visibility'] !== 'public') {
            throw new \InvalidArgumentException('Private Catalogs speichern keine Klartext-Ergebnisse auf dem Server.');
        }
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $sourceId) !== 1 || count($records) > self::MAX_RECORDS) {
            throw new \InvalidArgumentException('Quelle oder Anzahl ungültig.');
        }
        $cid = (int) $c['id'];
        $now = $this->ts();
        $nextAt = null; // vom Agent gemeldeter nächster Abruf: nur plausible Zeit (jetzt bis +7 Tage)
        if ($next !== null && ($t = strtotime($next)) !== false && $t >= ($this->now)()->getTimestamp() - 60 && $t <= ($this->now)()->getTimestamp() + 7 * 86400) {
            $nextAt = gmdate('Y-m-d H:i:s', $t);
        }
        $n = ['new' => 0, 'changed' => 0, 'same' => 0, 'dropped' => 0, 'purged' => 0];
        $sel = $this->pdo->prepare('SELECT id, content_hash, revisions FROM catalog_records WHERE catalog_id = ? AND source_id = ? AND external_id = ?');
        foreach ($records as $raw) {
            $rawFacts = is_array($raw) && is_array($raw['facts'] ?? null) ? array_slice(array_values($raw['facts']), 0, 10) : [];
            $r = $this->cleanRecord(is_array($raw) ? $raw : []);
            if ($r === null) {
                $n['dropped']++;
                continue;
            }
            $sel->execute([$cid, $sourceId, $r['external_id']]);
            $ex = $sel->fetch();
            if (!$ex) {
                $this->pdo->prepare('INSERT INTO catalog_records (catalog_id, source_id, external_id, catalog_version, title, summary, canonical_url, published_at, updated_at, effective_at, retrieved_at, first_seen_at, vendor, products, classification, trust_level, relevance_score, content_hash, evidence, attributes, revisions) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)')
                    ->execute([$cid, $sourceId, $r['external_id'], (int) $c['current_version'], $r['title'], $r['summary'], $r['canonical_url'], $r['published_at'], $r['updated_at'], $r['effective_at'], $now, $now, $r['vendor'], $r['products'], $r['classification'], $r['trust_level'], $r['relevance_score'], $r['content_hash'], $r['evidence'], $r['attributes']]);
                $rid = (int) $this->pdo->lastInsertId();
                $this->revision($rid, $cid, 1, $r, $now);
                $this->storeFacts($cid, $rid, $r, $rawFacts);
                $n['new']++;
            } elseif ($ex['content_hash'] === $r['content_hash']) {
                $this->pdo->prepare('UPDATE catalog_records SET retrieved_at = ? WHERE id = ?')->execute([$now, (int) $ex['id']]);
                $n['same']++;
            } else {
                $rev = (int) $ex['revisions'] + 1;
                $this->pdo->prepare('UPDATE catalog_records SET catalog_version = ?, title = ?, summary = ?, canonical_url = ?, published_at = ?, updated_at = ?, effective_at = ?, retrieved_at = ?, vendor = ?, products = ?, classification = ?, trust_level = ?, relevance_score = ?, content_hash = ?, evidence = ?, attributes = ?, revisions = ? WHERE id = ?')
                    ->execute([(int) $c['current_version'], $r['title'], $r['summary'], $r['canonical_url'], $r['published_at'], $r['updated_at'], $r['effective_at'], $now, $r['vendor'], $r['products'], $r['classification'], $r['trust_level'], $r['relevance_score'], $r['content_hash'], $r['evidence'], $r['attributes'], $rev, (int) $ex['id']]);
                $this->revision((int) $ex['id'], $cid, $rev, $r, $now);
                $this->storeFacts($cid, (int) $ex['id'], $r, $rawFacts);
                $n['changed']++;
            }
        }
        $this->pdo->prepare('INSERT INTO catalog_runs (catalog_id, source_id, runtime, n_new, n_changed, n_same, n_dropped, code, drift, created_at, next_at, info) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cid, $sourceId, mb_substr($runtime, 0, 80), $n['new'], $n['changed'], $n['same'], $n['dropped'], mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower($code)) ?: 'ok', 0, 40), $drift ? 1 : 0, $now, $nextAt, $info === null ? null : json_encode(self::cleanInfo($info))]);
        $ok = preg_replace('/[^a-z0-9_]/', '', strtolower($code)) === 'ok';
        $this->pdo->prepare('UPDATE source_definitions d JOIN catalog_sources s ON s.source_def_id = d.id SET d.check_status = ?, d.checked_at = ? WHERE s.catalog_id = ? AND s.source_id = ?')
            ->execute([$ok && ($n['new'] + $n['changed'] + $n['same']) > 0 ? 'verified' : ($ok ? 'unverified' : 'failed'), $now, $cid, $sourceId]); // Prüfstatus der Registry aus echten Abrufen
        $p = $this->purge($cid);
        $n['purged'] = $p['records'] + $p['revisions'];
        return $n;
    }

    /** Deterministisch extrahierte Fakten (Herkunft „extracted“) mit Beleg speichern; ungültige werden übersprungen. @param array<string,mixed> $r @param list<mixed> $facts */
    private function storeFacts(int $cid, int $rid, array $r, array $facts): void
    {
        if (!$facts) {
            return;
        }
        $kn = new \BlogSite\Knowledge\KnowledgeRepository($this->pdo, $this->now);
        $ev = null;
        foreach ($facts as $f) {
            try {
                $e = is_array($f) && is_array($f['e'] ?? null) ? $f['e'] : [];
                $ev ??= $kn->evidence($cid, $rid, (string) $r['canonical_url'], (string) $r['content_hash'], (string) $r['title']);
                $kn->addFact($kn->entity((string) ($e['t'] ?? ''), (string) ($e['n'] ?? '')), (string) ($f['p'] ?? ''), (string) ($f['v'] ?? ''), 'extracted', $ev);
            } catch (\InvalidArgumentException) {
                continue;
            }
        }
    }

    /** @param array<string,mixed> $r */
    private function revision(int $rid, int $cid, int $no, array $r, string $now): void
    {
        $this->pdo->prepare('INSERT INTO catalog_record_revisions (record_id, catalog_id, revision_no, title, summary, content_hash, snapshot, retrieved_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$rid, $cid, $no, $r['title'], $r['summary'], $r['content_hash'], $r['attributes'], $now]);
    }

    /** @param array<string,mixed> $r @return array<string,mixed>|null */
    private function cleanRecord(array $r): ?array
    {
        $str = static fn(mixed $v, int $max): string => mb_substr(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', (string) $v) ?? '', 0, $max);
        $eid = $str($r['external_id'] ?? '', 190);
        $title = $str($r['title'] ?? '', 300);
        $url = (string) ($r['canonical_url'] ?? '');
        if ($eid === '' || $title === '' || ($url !== '' && (preg_match('#^https://[^\s<>"]{4,490}$#', $url) !== 1))) {
            return null;
        }
        $date = static function (mixed $v): ?string {
            if (!is_string($v) || $v === '') {
                return null;
            }
            try {
                return (new \DateTimeImmutable($v))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                return null;
            }
        };
        $trust = in_array($r['trust_level'] ?? '', CatalogSchema::TRUST, true) ? (string) $r['trust_level'] : 'unknown';
        $attrs = isset($r['attributes']) && is_array($r['attributes']) ? json_encode($r['attributes'], JSON_UNESCAPED_UNICODE) : null;
        $evid = isset($r['evidence']) && is_array($r['evidence']) ? json_encode(array_slice(array_values(array_filter($r['evidence'], 'is_string')), 0, 20), JSON_UNESCAPED_UNICODE) : null;
        $summary = $str($r['summary'] ?? '', 4000);
        $hash = hash('sha256', $title . "\n" . $summary . "\n" . $url . "\n" . ($attrs ?? ''));
        return ['external_id' => $eid, 'title' => $title, 'summary' => $summary === '' ? null : $summary, 'canonical_url' => $url,
            'published_at' => $date($r['published_at'] ?? null), 'updated_at' => $date($r['updated_at'] ?? null), 'effective_at' => $date($r['effective_at'] ?? null),
            'vendor' => $str($r['vendor'] ?? '', 80), 'products' => $str(is_array($r['products'] ?? null) ? implode(', ', array_filter($r['products'], 'is_string')) : ($r['products'] ?? ''), 300),
            'classification' => $str($r['classification'] ?? '', 40), 'trust_level' => $trust, 'relevance_score' => max(0, min(100, (int) ($r['relevance_score'] ?? 0))),
            'content_hash' => $hash, 'evidence' => $evid, 'attributes' => $attrs !== null && strlen($attrs) <= 20000 ? $attrs : null];
    }

    /** Anzahl, die bei dieser Frist entfiele (Vorschau vor dem Verkürzen). @return array{records:int,revisions:int} */
    public function purgeable(int $catalogId, ?int $retention = null, ?int $history = null): array
    {
        $c = $this->pdo->prepare('SELECT retention_days, history_days FROM catalogs WHERE id = ?');
        $c->execute([$catalogId]);
        $h = $c->fetch() ?: ['retention_days' => 90, 'history_days' => 90];
        $r = $this->pdo->prepare('SELECT COUNT(*) FROM catalog_records WHERE catalog_id = ? AND retrieved_at < ?');
        $r->execute([$catalogId, $this->cutoff($retention ?? (int) $h['retention_days'])]);
        $v = $this->pdo->prepare('SELECT COUNT(*) FROM catalog_record_revisions WHERE catalog_id = ? AND retrieved_at < ?');
        $v->execute([$catalogId, $this->cutoff($history ?? (int) $h['history_days'])]);
        return ['records' => (int) $r->fetchColumn(), 'revisions' => (int) $v->fetchColumn()];
    }

    private function cutoff(int $days): string
    {
        return $this->ts(($this->now)()->modify('-' . max(1, $days) . ' days'));
    }

    /** Bereinigung in begrenzten Paketen (nur dieser Catalog). @return array{records:int,revisions:int} */
    public function purge(int $catalogId): array
    {
        $c = $this->pdo->prepare('SELECT retention_days, history_days FROM catalogs WHERE id = ?');
        $c->execute([$catalogId]);
        $h = $c->fetch();
        if (!$h) {
            return ['records' => 0, 'revisions' => 0];
        }
        $dr = $this->pdo->prepare('DELETE FROM catalog_records WHERE catalog_id = ? AND retrieved_at < ? LIMIT 500');
        $dr->execute([$catalogId, $this->cutoff((int) $h['retention_days'])]);
        $dv = $this->pdo->prepare('DELETE FROM catalog_record_revisions WHERE catalog_id = ? AND retrieved_at < ? LIMIT 500');
        $dv->execute([$catalogId, $this->cutoff((int) $h['history_days'])]);
        $dd = $this->pdo->prepare('DELETE FROM catalog_runs WHERE catalog_id = ? AND created_at < ? LIMIT 500');
        $dd->execute([$catalogId, $this->cutoff(max((int) $h['retention_days'], (int) $h['history_days']))]);
        return ['records' => $dr->rowCount(), 'revisions' => $dv->rowCount()];
    }

    /**
     * Ergebnisse lesen (Filter, begrenzt).
     * @param array{source?:string,class?:string,q?:string,since?:string,limit?:int} $f
     * @return list<array<string,mixed>>
     */
    public function records(string $key, array $f = []): array
    {
        $st = $this->pdo->prepare('SELECT r.id, r.source_id, r.external_id, r.title, r.summary, r.canonical_url, r.published_at, r.updated_at, r.effective_at, r.retrieved_at, r.vendor, r.products, r.classification, r.trust_level, r.relevance_score, r.revisions
            FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id
            WHERE c.catalog_key = :k AND c.visibility = \'public\' AND (:s = \'\' OR r.source_id = :s2) AND (:cl = \'\' OR r.classification = :cl2)
              AND (:q = \'\' OR r.title LIKE :q2 OR r.summary LIKE :q3) AND r.retrieved_at >= :since
            ORDER BY COALESCE(r.published_at, r.retrieved_at) DESC LIMIT 200');
        $q = trim((string) ($f['q'] ?? ''));
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $st->execute([':k' => $key, ':s' => (string) ($f['source'] ?? ''), ':s2' => (string) ($f['source'] ?? ''), ':cl' => (string) ($f['class'] ?? ''), ':cl2' => (string) ($f['class'] ?? ''),
            ':q' => $q, ':q2' => $like, ':q3' => $like, ':since' => (string) ($f['since'] ?? '1970-01-01 00:00:00')]);
        return $st->fetchAll();
    }

    /** Ein Datensatz so, wie ihn der Agent geliefert hat (normalisiertes JSON; Attribute entpackt). @return ?string JSON */
    public function recordJson(string $key, int $id): ?string
    {
        $st = $this->pdo->prepare("SELECT r.source_id, r.external_id, r.title, r.summary, r.canonical_url, r.published_at, r.updated_at, r.effective_at, r.retrieved_at, r.vendor, r.products, r.classification, r.trust_level, r.relevance_score, r.revisions, r.content_hash, r.attributes
            FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE r.id = ? AND c.catalog_key = ? AND c.visibility = 'public'");
        $st->execute([$id, $key]);
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        foreach (['attributes', 'products'] as $f) {
            $d = $r[$f] !== null && $r[$f] !== '' ? json_decode((string) $r[$f], true) : null;
            $r[$f] = is_array($d) ? $d : $r[$f];
        }
        return json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE) ?: null;
    }

    /** @return list<array<string,mixed>> Revisionsverlauf einer Meldung */
    public function history(int $recordId): array
    {
        $st = $this->pdo->prepare('SELECT revision_no, title, summary, content_hash, retrieved_at FROM catalog_record_revisions WHERE record_id = ? ORDER BY revision_no DESC LIMIT 100');
        $st->execute([$recordId]);
        return $st->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function runs(string $key, int $limit = 30): array
    {
        $st = $this->pdo->prepare('SELECT u.source_id, u.runtime, u.n_new, u.n_changed, u.n_same, u.n_dropped, u.code, u.drift, u.created_at FROM catalog_runs u JOIN catalogs c ON c.id = u.catalog_id WHERE c.catalog_key = ? ORDER BY u.id DESC LIMIT 100');
        $st->execute([$key]);
        return array_slice($st->fetchAll(), 0, max(1, min(100, $limit)));
    }

    /** Der Catalog-Worker des Agents ruft jede Quelle höchstens einmal je Stunde ab (agent/src/catalog/worker.mjs: sourceEveryMs). */
    public const FETCH_INTERVAL_SECONDS = 3600;

    /**
     * Agent-Status eines Catalogs: je Runtime letzter Abruf, Quellenzahl, fehlerhafte Quellen und voraussichtlich nächster Abruf (nur bei aktivem Catalog).
     * @return list<array{runtime:string,last_at:string,sources:int,failing:int,drift:bool,next_at:?string,reported:bool}>
     */
    public function agentStatus(string $key): array
    {
        $c = $this->get($key);
        if (!$c) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT u.runtime, u.source_id, u.code, u.drift, u.created_at, u.next_at FROM catalog_runs u JOIN (SELECT runtime, source_id, MAX(id) AS mid FROM catalog_runs WHERE catalog_id = ? GROUP BY runtime, source_id) m ON m.mid = u.id ORDER BY u.runtime');
        $st->execute([$c['id']]);
        $by = [];
        foreach ($st->fetchAll() as $r) {
            $x = &$by[$r['runtime']];
            $x ??= ['runtime' => (string) $r['runtime'], 'last_at' => '', 'sources' => 0, 'failing' => 0, 'drift' => false, 'next_at' => null, 'reported' => false, 'rn' => null];
            $x['sources']++;
            $x['failing'] += $r['code'] === 'ok' ? 0 : 1;
            $x['drift'] = $x['drift'] || (bool) $r['drift'];
            if ($r['next_at'] !== null) {
                $x['rn'] = $x['rn'] === null ? (string) $r['next_at'] : min($x['rn'], (string) $r['next_at']);
            }
            $x['last_at'] = max($x['last_at'], (string) $r['created_at']);
            unset($x);
        }
        foreach ($by as &$x) {
            $t = strtotime($x['last_at'] . ' UTC');
            $x['reported'] = $x['rn'] !== null;
            $x['next_at'] = !$c['enabled'] ? null : ($x['rn'] ?? ($t !== false ? gmdate('Y-m-d H:i:s', max($t + self::FETCH_INTERVAL_SECONDS, ($this->now)()->getTimestamp())) : null));
            unset($x['rn']);
        }
        unset($x);
        return array_values($by);
    }

    /**
     * Verarbeitungsstatus aller Catalogs für die Übersicht: Läufe (gesamt/24 h), letzter und nächster Abruf, fehlerhafte Quellen.
     * @return array<string,array{runs:int,runs24:int,last_at:?string,next_at:?string,failing:int}>
     */
    public const ACTIVITY_TTL = 300;
    public const ACK_WAIT_SECONDS = 300;

    /**
     * Angeforderte Sofortabrufe („Jetzt ausführen“), die der Agent noch nicht bestätigt hat.
     * @return array<string,array{n:int,since:string,state:string}> je Catalog-Schlüssel; state = pending (Agent hat es noch nicht abgeholt) oder delivered (abgeholt, wird ausgeführt)
     */
    public function queuedFetches(): array
    {
        $st = $this->pdo->prepare("SELECT params, status, created_at FROM connect_commands WHERE kind = 'catalog.fetch' AND status IN ('pending','delivered','acknowledged') AND created_at >= ? AND expires_at >= ? ORDER BY id LIMIT 300");
        $now = ($this->now)()->getTimestamp();
        $st->execute([gmdate('Y-m-d H:i:s', $now - 3600), gmdate('Y-m-d H:i:s', $now)]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $p = json_decode((string) $r['params'], true);
            $k = is_array($p) ? (string) ($p['catalog'] ?? '') : '';
            if ($k === '' || ($r['status'] === 'acknowledged' && strtotime((string) $r['created_at'] . ' UTC') < $now - self::ACK_WAIT_SECONDS)) {
                continue; // bestätigte Befehle zeigen nur kurz „übernommen, Abruf startet“ (Quellen ohne Änderung erzeugen keinen Laufeintrag)
            }
            $out[$k] ??= ['n' => 0, 'since' => (string) $r['created_at'], 'state' => 'delivered'];
            $out[$k]['n']++;
            if ($r['status'] === 'pending') {
                $out[$k]['state'] = 'pending';
            }
        }
        return $out;
    }

    /** Agent meldet Start (running=true) oder Ende eines Abrufs. Alte Meldungen verfallen nach ACTIVITY_TTL (Agent abgestürzt). */
    public function activity(string $key, string $source, string $runtime, bool $running): void
    {
        $c = $this->get($key);
        if (!$c || preg_match('/^[a-z0-9][a-z0-9_-]{1,59}$/', $source) !== 1) {
            return;
        }
        if ($running) {
            $this->pdo->prepare('DELETE FROM catalog_activity WHERE started_at < ?')->execute([gmdate('Y-m-d H:i:s', ($this->now)()->getTimestamp() - 86400)]); // verfallene Meldungen aufräumen
            $this->pdo->prepare('INSERT INTO catalog_activity (catalog_id, source_id, runtime, started_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE runtime = VALUES(runtime), started_at = VALUES(started_at)')
                ->execute([$c['id'], $source, mb_substr($runtime, 0, 80), gmdate('Y-m-d H:i:s', ($this->now)()->getTimestamp())]);
            return;
        }
        $this->pdo->prepare('DELETE FROM catalog_activity WHERE catalog_id = ? AND source_id = ?')->execute([$c['id'], $source]);
    }

    /** @return array<string,list<array{source:string,since:string,runtime:string}>> laufende Abrufe je Catalog-Schlüssel */
    public function running(): array
    {
        $st = $this->pdo->prepare('SELECT c.catalog_key, a.source_id, a.runtime, a.started_at FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE a.started_at >= ? ORDER BY a.started_at');
        $st->execute([gmdate('Y-m-d H:i:s', ($this->now)()->getTimestamp() - self::ACTIVITY_TTL)]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[(string) $r['catalog_key']][] = ['source' => (string) $r['source_id'], 'since' => (string) $r['started_at'], 'runtime' => (string) $r['runtime']];
        }
        return $out;
    }

    /**
     * Anzeigestatus eines Catalogs (gemeinsam für Catalog-Liste und Anreicherungs-Monitor): [Kurzstatus, Erklärung, Kennung].
     * @param array<string,mixed>|null $ps Eintrag aus statusAll()
     * @param list<array<string,mixed>> $offline
     * @return array{0:string,1:string,2:string}
     */
    public static function stateOf(bool $enabled, ?array $ps, array $offline, int $now): array
    {
        if (!$enabled) { return ['deaktiviert', 'Catalog ist ausgeschaltet.', 'off']; }
        if (!empty($ps['queued']) && empty($ps['running'])) { return [$ps['queued']['state'] === 'pending' ? 'in Warteschlange' : 'wird gestartet', 'Sofortabruf angefordert um ' . substr((string) $ps['queued']['since'], 11, 8) . ' UTC' . ($ps['queued']['state'] === 'pending' ? '; der Agent holt ihn bei der nächsten Synchronisation (ca. 20 s).' : '; der Agent hat ihn übernommen.') . ($offline ? ' Achtung: ein Agent ist offline, der Abruf wartet.' : ''), 'queued']; }
        if (!$ps || $ps['runs'] < 1) { return ['wartet auf Agent', 'Noch kein Lauf gemeldet – Agent läuft nicht oder Catalog noch nicht abgerufen.', 'waiting']; }
        if (!empty($ps['running'])) { return ['läuft gerade', 'Abruf läuft: ' . implode(', ', array_column($ps['running'], 'source')) . ' (seit ' . substr((string) $ps['running'][0]['since'], 11, 8) . ' UTC, Runtime ' . $ps['running'][0]['runtime'] . ').', 'running']; }
        if ($offline) { return ['Agent offline', 'Die Runtime ' . implode(', ', array_column($offline, 'name')) . ' meldet sich nicht mehr; der Abruf ruht, bis der Agent wieder läuft.', 'offline']; }
        if ($ps['failing'] > 0) { return ['Fehler (' . (int) $ps['failing'] . ')', 'Mindestens eine Quelle meldete beim letzten Lauf einen Fehler; Details im Reiter Status.', 'error']; }
        if ($ps['next_at'] && strtotime((string) $ps['next_at'] . ' UTC') < $now - 900) { return ['überfällig', 'Der geplante Abruf ist seit über 15 Minuten fällig – Agent prüfen.', 'overdue']; }
        if ($ps['runs24'] < 1) { return ['ruhig', 'Seit 24 Stunden kein Lauf.', 'idle']; }
        return ['läuft', 'Letzter Lauf ohne Fehler, nächster Abruf geplant.', 'ok'];
    }

    public function statusAll(): array
    {
        $since = gmdate('Y-m-d H:i:s', ($this->now)()->getTimestamp() - 86400);
        $st = $this->pdo->prepare('SELECT c.catalog_key, c.enabled, COUNT(r.id) AS runs, COALESCE(SUM(r.created_at >= ?), 0) AS runs24, MAX(r.created_at) AS last_at FROM catalogs c LEFT JOIN catalog_runs r ON r.catalog_id = c.id GROUP BY c.id, c.catalog_key, c.enabled');
        $st->execute([$since]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[(string) $r['catalog_key']] = ['runs' => (int) $r['runs'], 'runs24' => (int) $r['runs24'], 'last_at' => $r['last_at'] === null ? null : (string) $r['last_at'], 'next_at' => null, 'failing' => 0, 'running' => [], 'queued' => null, 'open_keys' => 0, 'lookup_sources' => 0, 'enabled' => (bool) $r['enabled']];
        }
        // Nur Quellen, die in der aktuellen Version aktiv sind: deaktivierte Quellen haben alte Abrufzeiten und dürfen weder „überfällig“ noch „Fehler“ auslösen.
        $active = [];
        foreach ($this->pdo->query('SELECT c.catalog_key, v.definition FROM catalogs c JOIN catalog_versions v ON v.catalog_id = c.id AND v.version_no = c.current_version')->fetchAll() as $r) {
            foreach (json_decode((string) $r['definition'], true)['sources'] ?? [] as $src) {
                if (!empty($src['enabled'])) {
                    $active[(string) $r['catalog_key']][(string) ($src['id'] ?? '')] = true;
                }
            }
        }
        $lt = $this->pdo->query("SELECT c.catalog_key, u.source_id, u.next_at, u.code FROM catalog_runs u JOIN (SELECT catalog_id, source_id, runtime, MAX(id) AS mid FROM catalog_runs GROUP BY catalog_id, source_id, runtime) m ON m.mid = u.id JOIN catalogs c ON c.id = u.catalog_id");
        foreach ($lt->fetchAll() as $r) {
            $k = (string) $r['catalog_key'];
            if (!isset($out[$k]) || !isset($active[$k][(string) $r['source_id']])) {
                continue;
            }
            if ($r['next_at'] !== null && ($out[$k]['next_at'] === null || (string) $r['next_at'] < $out[$k]['next_at'])) {
                $out[$k]['next_at'] = (string) $r['next_at'];
            }
            $out[$k]['failing'] += $r['code'] !== 'ok' ? 1 : 0;
        }
        $il = $this->pdo->query("SELECT c.catalog_key, u.source_id, u.info FROM catalog_runs u JOIN (SELECT catalog_id, source_id, runtime, MAX(id) AS mid FROM catalog_runs GROUP BY catalog_id, source_id, runtime) m ON m.mid = u.id JOIN catalogs c ON c.id = u.catalog_id WHERE u.info IS NOT NULL");
        foreach ($il->fetchAll() as $r) { // offene Lookup-Kennungen: Summe der letzten Lookup-Läufe je Quelle
            $i = json_decode((string) $r['info'], true);
            if (is_array($i) && isset($out[(string) $r['catalog_key']]) && isset($active[(string) $r['catalog_key']][(string) $r['source_id']])) { // nur aktive Quellen
                $out[(string) $r['catalog_key']]['open_keys'] += (int) ($i['p'] ?? 0);
                $out[(string) $r['catalog_key']]['lookup_sources']++;
            }
        }
        foreach ($this->running() as $k => $list) {
            if (isset($out[$k])) {
                $out[$k]['running'] = $list;
            }
        }
        foreach ($this->queuedFetches() as $k => $q) {
            if (isset($out[$k]) && !($q['state'] === 'delivered' && $out[$k]['last_at'] !== null && $out[$k]['last_at'] >= $q['since'])) { // Lauf nach der Anforderung gemeldet: erledigt
                $out[$k]['queued'] = $q;
            }
        }
        return $out;
    }

    /**
     * Status und Warteschlange eines Catalogs: je Quelle Läufe (gesamt/7 Tage), letzter Lauf, nächster Abruf, Lookup-Warteschlange; dazu die letzten Läufe.
     * @return array{sources:list<array<string,mixed>>,recent:list<array<string,mixed>>,queue:list<array<string,mixed>>}
     */
    public function status(string $key): array
    {
        $c = $this->get($key);
        if (!$c) {
            return ['sources' => [], 'recent' => [], 'queue' => []];
        }
        $now = ($this->now)()->getTimestamp();
        $cnt = $this->pdo->prepare('SELECT source_id, COUNT(*) AS n, COALESCE(SUM(created_at >= ?), 0) AS n7, MAX(id) AS last_id FROM catalog_runs WHERE catalog_id = ? GROUP BY source_id');
        $cnt->execute([gmdate('Y-m-d H:i:s', $now - 7 * 86400), $c['id']]);
        $by = [];
        foreach ($cnt->fetchAll() as $r) {
            $by[(string) $r['source_id']] = $r;
        }
        $last = $this->pdo->prepare('SELECT id, source_id, runtime, code, n_new, n_changed, n_same, n_dropped, created_at, next_at, info FROM catalog_runs WHERE catalog_id = ? ORDER BY id DESC LIMIT 400');
        $last->execute([$c['id']]);
        $rows = $last->fetchAll();
        $latest = [];
        foreach ($rows as $r) {
            $latest[(string) $r['source_id']] ??= $r;
        }
        $sources = [];
        $queue = [];
        $runningSince = [];
        foreach ($this->running()[$key] ?? [] as $a) {
            $runningSince[$a['source']] = $a['since'];
        }
        foreach ($c['definition']['sources'] ?? [] as $s) {
            $id = (string) $s['id'];
            $l = $latest[$id] ?? null;
            $info = $l !== null && $l['info'] !== null ? json_decode((string) $l['info'], true) : null;
            $next = null;
            if (!empty($s['enabled']) && $c['enabled']) {
                $t = $l !== null ? strtotime((string) $l['created_at'] . ' UTC') : false;
                $next = $l !== null && $l['next_at'] !== null ? (string) $l['next_at'] : ($t !== false ? gmdate('Y-m-d H:i:s', max($t + self::FETCH_INTERVAL_SECONDS, $now)) : null);
            }
            $row = ['running' => $runningSince[$id] ?? null, 'id' => $id, 'name' => (string) ($s['name'] ?? $id), 'type' => (string) $s['type'], 'lookup' => !empty($s['lookup']), 'enabled' => !empty($s['enabled']), 'runs' => (int) ($by[$id]['n'] ?? 0), 'runs7' => (int) ($by[$id]['n7'] ?? 0),
                'last_at' => $l['created_at'] ?? null, 'code' => $l['code'] ?? null, 'new' => (int) ($l['n_new'] ?? 0), 'changed' => (int) ($l['n_changed'] ?? 0), 'same' => (int) ($l['n_same'] ?? 0), 'dropped' => (int) ($l['n_dropped'] ?? 0),
                'next_at' => $next, 'info' => is_array($info) ? $info : null, 'maxPerRun' => !empty($s['lookup']) ? (int) ($s['lookup']['maxPerRun'] ?? 20) : null];
            $sources[] = $row;
            if ($next !== null || !empty($s['enabled'])) {
                $queue[] = ['running' => $runningSince[$id] ?? null, 'id' => $id, 'name' => $row['name'], 'lookup' => $row['lookup'], 'next_at' => $next, 'pending' => is_array($info) ? (int) ($info['p'] ?? 0) : null, 'never' => $l === null];
            }
        }
        usort($queue, static fn($a, $b) => strcmp((string) ($a['next_at'] ?? '9999'), (string) ($b['next_at'] ?? '9999')));
        $names = array_column($sources, 'name', 'id');
        $recent = array_map(static fn($r) => ['at' => (string) $r['created_at'], 'source' => (string) $r['source_id'], 'name' => $names[(string) $r['source_id']] ?? (string) $r['source_id'], 'runtime' => (string) $r['runtime'], 'code' => (string) $r['code'],
            'new' => (int) $r['n_new'], 'changed' => (int) $r['n_changed'], 'same' => (int) $r['n_same'], 'dropped' => (int) $r['n_dropped'], 'info' => $r['info'] !== null ? json_decode((string) $r['info'], true) : null], array_slice($rows, 0, 20));
        return ['sources' => $sources, 'recent' => $recent, 'queue' => $queue];
    }

    /**
     * Catalogs einer Komponente mit Agent-Status je Runtime (Agent-Menü).
     * @param list<string> $catalogKeys @return list<array{key:string,name:string,enabled:bool,last_at:?string,next_at:?string,failing:int}>
     */
    public function forAgent(array $catalogKeys, string $runtime): array
    {
        $out = [];
        foreach ($catalogKeys as $k) {
            $c = $this->get($k);
            $row = ['key' => $k, 'name' => $c ? (string) ($c['definition']['name'] ?? $k) : $k, 'enabled' => $c ? (bool) $c['enabled'] : false, 'last_at' => null, 'next_at' => null, 'failing' => 0, 'reported' => false, 'missing' => !$c];
            foreach ($c ? $this->agentStatus($k) : [] as $s) {
                if ($s['runtime'] === $runtime) {
                    $row['last_at'] = $s['last_at'];
                    $row['next_at'] = $s['next_at'];
                    $row['failing'] = $s['failing'];
                    $row['reported'] = $s['reported'];
                }
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Für das Monitoring: aktive Catalogs mit Agent-Status je Runtime (ein Eintrag je Catalog und Runtime; ohne Abruf ein Eintrag ohne Runtime).
     * @return list<array{key:string,name:string,runtime:?string,last_at:?string,next_at:?string,reported:bool,sources:int,failing:int,drift:bool}>
     */
    public function monitorOverview(): array
    {
        $out = [];
        foreach ($this->all() as $row) {
            if (!$row['enabled']) {
                continue;
            }
            $k = (string) $row['catalog_key'];
            $st = $this->agentStatus($k);
            if (!$st) {
                $out[] = ['key' => $k, 'name' => (string) $row['name'], 'runtime' => null, 'last_at' => null, 'next_at' => null, 'reported' => false, 'sources' => 0, 'failing' => 0, 'drift' => false];
            }
            foreach ($st as $s) {
                $out[] = ['key' => $k, 'name' => (string) $row['name'], 'runtime' => $s['runtime'], 'last_at' => $s['last_at'], 'next_at' => $s['next_at'], 'reported' => $s['reported'], 'sources' => $s['sources'], 'failing' => $s['failing'], 'drift' => $s['drift']];
            }
        }
        return $out;
    }

    /**
     * Auswahl für den Recherche-Assistenten: aktive Catalogs mit Datensatzzahl, neuestem Eintrag und Health (ok/fehler/unbekannt aus den letzten Abrufen).
     * @return list<array<string,mixed>>
     */
    public function choices(): array
    {
        $out = [];
        foreach ($this->all() as $c) {
            if (!$c['enabled']) {
                continue;
            }
            $q = $this->pdo->prepare('SELECT MAX(COALESCE(r.updated_at, r.published_at, r.retrieved_at)) FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = ?');
            $q->execute([$c['catalog_key']]);
            $st = $this->agentStatus((string) $c['catalog_key']);
            $c['newest'] = $q->fetchColumn() ?: null;
            $c['health'] = !$st ? 'unknown' : (array_sum(array_column($st, 'failing')) > 0 ? 'failing' : 'ok');
            $out[] = $c;
        }
        return $out;
    }
}
