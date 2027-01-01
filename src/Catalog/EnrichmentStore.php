<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

use PDO;

/**
 * Ablage der Anreicherungsergebnisse (ADR-CATALOG-024). Der Server ruft nie fremde URLs ab; er nimmt Ergebnisse des Agenten an und prüft sie erneut:
 * nur öffentliche, aktive V2-Catalogs mit eingeschalteter Anreicherung, nur Regeln, die in der gespeicherten Definition stehen und aktiv sind,
 * Adressen nur auf den `allowedHosts` der Regel, begrenzte Größen, feste Kennungsformate. Rohinhalte (Seiten-Body) werden nie gespeichert.
 */
final class EnrichmentStore
{
    public const MAX_RESULTS = 200;
    public const MAX_DATA = 65536;
    private const IDENT = ['cve' => '/^CVE-\d{4}-\d{4,7}$/', 'ghsa' => '/^GHSA(-[2-9cfghjmpqrvwx]{4}){3}$/', 'adv' => '/^ADV\d{6}$/', 'cwe' => '/^CWE-\d{1,5}$/', 'mitre_attack' => '/^T\d{4}(\.\d{3})?$/'];

    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return array{stored:int,rejected:int,runs:int,reasons:array<string,int>,acks:list<array<string,string>>} @throws \InvalidArgumentException */
    public function store(CatalogRepository $repo, array $in): array
    {
        $key = (string) ($in['catalog'] ?? '');
        $g = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $key) === 1 ? $repo->get($key) : null;
        $def = $g['definition'] ?? [];
        $en = $def['enrichment'] ?? null;
        if (!$g || !$g['enabled'] || ($def['visibility'] ?? '') !== 'public' || (int) ($def['schemaVersion'] ?? 1) !== 2 || empty($en['enabled'])) {
            throw new \InvalidArgumentException('enrichment_not_allowed');
        }
        $rules = [];
        foreach ((array) ($en['rules'] ?? []) as $r) {
            if (!empty($r['enabled'])) {
                $rules[(string) $r['id']] = $r;
            }
        }
        $results = is_array($in['results'] ?? null) ? array_slice($in['results'], 0, self::MAX_RESULTS) : [];
        $stored = 0;
        $rejected = 0;
        $reasons = [];
        $acks = [];
        foreach ($results as $x) {
            $rule = is_array($x) ? ($rules[(string) ($x['rule'] ?? '')] ?? null) : null;
            $ack = is_array($x) ? $this->ackKey($x) : '';
            $why = $rule === null ? 'rule_unknown' : $this->one((int) $g['id'], $rule, $x);
            if ($why === 'stored') {
                $stored++;
                $acks[] = ['k' => $ack, 's' => 'stored'];
            } else {
                $rejected++;
                $reasons[$why] = ($reasons[$why] ?? 0) + 1;
                $acks[] = ['k' => $ack, 's' => 'rejected', 'r' => $why];
            }
        }
        $this->pdo->prepare('DELETE FROM catalog_enrichment_history WHERE changed_at < ? LIMIT 500')->execute([($this->now)()->modify('-90 days')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
        $runs = 0;
        foreach (array_slice((array) ($in['runs'] ?? []), 0, 30) as $r) {
            if (is_array($r) && isset($rules[(string) ($r['rule'] ?? '')])) {
                $c = [];
                foreach (array_slice((array) ($r['codes'] ?? []), 0, 12, true) as $code => $n) {
                    if (is_string($code) && preg_match('/^[a-z0-9_:.-]{1,30}$/', $code) === 1) {
                        $c[$code] = (int) $n;
                    }
                }
                $i = fn(string $k): int => max(0, min(2000000000, (int) ($r[$k] ?? 0)));
                $this->pdo->prepare('INSERT INTO catalog_enrichment_runs (catalog_id, rule_id, kind, requests, cache_hits, n_ok, n_failed, n_skipped, bytes, ms, codes, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([(int) $g['id'], (string) $r['rule'], ($rules[(string) $r['rule']]['type'] ?? '') === 'legacy_lookup' ? 'legacy' : 'universal', $i('requests'), $i('cacheHits'), $i('ok'), $i('failed'), $i('skipped'), $i('bytes'), $i('ms'), json_encode($c), $this->ts()]);
                $runs++;
            }
        }
        return ['stored' => $stored, 'rejected' => $rejected, 'runs' => $runs, 'reasons' => $reasons, 'acks' => $acks];
    }

    /** Quittungsschlüssel eines Ergebnisses: vom Agent mitgegeben (`key`) oder `source|external_id|rule`; nur druckbare Zeichen. */
    private function ackKey(array $x): string
    {
        $k = isset($x['key']) && is_string($x['key']) ? $x['key'] : (string) ($x['source'] ?? '') . '|' . (string) ($x['external_id'] ?? '') . '|' . (string) ($x['rule'] ?? '');
        return substr((string) preg_replace('/[^\x20-\x7E]/', '?', $k), 0, 240);
    }

    private function validUrl(mixed $u, array $hosts): bool
    {
        $p = is_string($u) && strlen($u) <= 500 ? parse_url($u) : false;
        return $p !== false && ($p['scheme'] ?? '') === 'https' && in_array(strtolower((string) ($p['host'] ?? '')), $hosts, true) && !isset($p['user']) && !isset($p['pass']);
    }

    /**
     * Adressen eines article_url/reference_url-Ergebnisses einzeln prüfen (Formate: Objekt mit `url`, Liste von Objekten mit `url`, Objekt mit `items`).
     * Ungültige Einträge einer Liste werden verworfen; bleibt keine gültige Adresse, wird das Ergebnis abgelehnt.
     * @param array<string,mixed> $hosts
     * @return array{0:?array<mixed>,1:?string}|null null = ablehnen; sonst [bereinigte Daten, erste Adresse]
     */
    private function checkUrls(array $data, array $hosts): ?array
    {
        if (isset($data['url'])) {
            return $this->validUrl($data['url'], $hosts) ? [$data, (string) $data['url']] : null;
        }
        $isItems = isset($data['items']) && is_array($data['items']);
        $list = $isItems ? $data['items'] : (array_is_list($data) ? $data : []);
        $ok = [];
        foreach (array_slice($list, 0, 50) as $e) {
            if (is_array($e) && $this->validUrl($e['url'] ?? null, $hosts)) {
                $ok[] = $e;
            }
        }
        if ($ok === []) {
            return null;
        }
        if ($isItems) {
            $data['items'] = $ok;
        } else {
            $data = $ok;
        }
        return [$data, (string) $ok[0]['url']];
    }

    /** @return array<string,list<string>> */
    private function cleanIdentifiers(mixed $ids): array
    {
        $out = [];
        foreach ((array) $ids as $type => $vals) {
            if (!is_string($type) || !isset(self::IDENT[$type]) || !is_array($vals)) {
                continue;
            }
            foreach (array_slice($vals, 0, 50) as $v) {
                if (is_string($v) && preg_match(self::IDENT[$type], $v) === 1) {
                    $out[$type][$v] = $v;
                }
            }
            if (isset($out[$type])) {
                $out[$type] = array_values($out[$type]);
                sort($out[$type]);
            }
        }
        ksort($out);
        return $out;
    }

    /** @return list<string> */
    private function cleanReferences(mixed $refs): array
    {
        $out = [];
        foreach (array_slice((array) $refs, 0, 50) as $u) {
            $p = is_string($u) && strlen($u) <= 500 ? parse_url($u) : false;
            if ($p && ($p['scheme'] ?? '') === 'https' && !isset($p['user']) && !isset($p['pass'])) {
                $out[$u] = $u;
            }
        }
        $out = array_values($out);
        sort($out);
        return $out;
    }

    /** Kanonische Form (sortierte Schlüssel) für den Inhaltshash; Zeitpunkte und Provenance gehören nicht dazu. */
    private function canon(mixed $v): string
    {
        $sort = function (mixed $x) use (&$sort): mixed {
            if (!is_array($x)) {
                return $x;
            }
            $x = array_map($sort, $x);
            if (!array_is_list($x)) {
                ksort($x);
            }
            return $x;
        };
        return (string) json_encode($sort($v), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Ein Ergebnis ablegen. Das letzte erfolgreiche Ergebnis bleibt erhalten, spätere Fehlversuche ändern nur die Versuchsfelder.
     * @param array<string,mixed> $rule @param array<string,mixed> $x
     * @return string `stored` oder ein Ablehnungsgrund (`record_not_found`, `ambiguous`, `status_invalid`, `host_not_allowed`, `too_large`, `storage_error`)
     */
    private function one(int $catalogId, array $rule, array $x): string
    {
        $status = (string) ($x['status'] ?? '');
        if (!in_array($status, ['ok', 'failed', 'skipped', 'unavailable', 'deferred'], true)) {
            return 'status_invalid';
        }
        $ext = substr((string) ($x['external_id'] ?? ''), 0, 190);
        $src = (string) ($x['source'] ?? '');
        if ($src !== '') { // eindeutige Identität: catalog + source + external_id (uq_catrec)
            $st = $this->pdo->prepare('SELECT id FROM catalog_records WHERE catalog_id = ? AND source_id = ? AND external_id = ? LIMIT 2');
            $st->execute([$catalogId, substr($src, 0, 60), $ext]);
        } else { // ältere Agents: nur eindeutig, wenn genau ein Datensatz die Kennung trägt
            $st = $this->pdo->prepare('SELECT id FROM catalog_records WHERE catalog_id = ? AND external_id = ? LIMIT 2');
            $st->execute([$catalogId, $ext]);
        }
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if ($ids === []) {
            return 'record_not_found';
        }
        if (count($ids) > 1) {
            return 'ambiguous';
        }
        $rid = (int) $ids[0];
        $hosts = array_map('strtolower', (array) ($rule['http']['allowedHosts'] ?? []));
        $data = $x['data'] ?? null;
        $url = null;
        if (in_array($rule['type'], ['article_url', 'reference_url'], true) && is_array($data)) {
            $chk = $this->checkUrls($data, $hosts); // Server erzwingt die Hosts der gespeicherten Regel erneut, je Adresse
            if ($chk === null) {
                return 'host_not_allowed';
            }
            [$data, $url] = $chk;
        }
        $ident = $this->cleanIdentifiers($x['identifiers'] ?? []);
        $refs = $this->cleanReferences($x['references'] ?? []);
        $json = $data !== null ? json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
        $prov = json_encode(array_slice((array) ($x['provenance'] ?? []), 0, 200), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || ($json !== null && strlen($json) > self::MAX_DATA) || $prov === false || strlen($prov) > self::MAX_DATA) {
            return 'too_large';
        }
        $cfg = isset($x['configHash']) && preg_match('/^[0-9a-f]{16}$/', (string) $x['configHash']) === 1 ? (string) $x['configHash'] : null;
        $code = preg_match('/^[a-z0-9_:.-]{1,40}$/', (string) ($x['code'] ?? '')) === 1 ? (string) $x['code'] : ($status === 'ok' ? 'ok' : 'error');
        $schema = max(1, min(9, (int) ($x['schema'] ?? 1)));
        $hash = hash('sha256', $this->canon(['d' => $data, 'i' => $ident, 'r' => $refs]));
        $now = $this->ts();
        $rule_id = (string) $rule['id'];
        $own = !$this->pdo->inTransaction();
        try {
            if ($own) {
                $this->pdo->beginTransaction();
            }
            $ex = $this->pdo->prepare('SELECT status, content_hash FROM catalog_enrichment_results WHERE record_id = ? AND rule_id = ?');
            $ex->execute([$rid, $rule_id]);
            $old = $ex->fetch();
            if ($status === 'ok') {
                $validity = ($x['withdrawn'] ?? false) === true ? 'withdrawn' : 'valid';
                $this->pdo->prepare("INSERT INTO catalog_enrichment_results (catalog_id, record_id, rule_id, rule_type, status, code, url_hash, config_hash, content_hash, data, provenance, fetched_at, last_ok_at, attempt_status, attempt_code, attempt_at, attempts, validity, result_schema)
                    VALUES (?,?,?,?, 'ok', ?,?,?,?,?,?,?,?, 'ok', ?,?, 0, ?, ?)
                    ON DUPLICATE KEY UPDATE rule_type = VALUES(rule_type), status = 'ok', code = VALUES(code), url_hash = VALUES(url_hash), config_hash = VALUES(config_hash), content_hash = VALUES(content_hash), data = VALUES(data), provenance = VALUES(provenance),
                    fetched_at = VALUES(fetched_at), last_ok_at = VALUES(last_ok_at), attempt_status = 'ok', attempt_code = VALUES(attempt_code), attempt_at = VALUES(attempt_at), attempts = 0, validity = VALUES(validity), result_schema = VALUES(result_schema)")
                    ->execute([$catalogId, $rid, $rule_id, (string) $rule['type'], $code, $url !== null ? hash('sha256', $url) : null, $cfg, $hash, $json, $prov, $now, $now, $code, $now, $validity, $schema]);
                $lc = $this->lifecycle($x['lifecycle'] ?? null);
                if ($lc !== null) {
                    $this->pdo->prepare("UPDATE catalog_enrichment_results SET rule_hash = ?, link_policy_hash = ?, fact_schema_hash = ?, adapter_version = ?, evaluated_config_hash = ?, evaluated_at = ?, lifecycle_state = 'complete' WHERE record_id = ? AND rule_id = ?")
                        ->execute([$lc['rule'], $lc['lp'], $lc['fs'], $lc['ad'], $lc['eval'], $lc['at'], $rid, $rule_id]);
                }
                $this->pdo->prepare('DELETE FROM catalog_item_identifiers WHERE record_id = ? AND rule_id = ?')->execute([$rid, $rule_id]);
                $this->pdo->prepare('DELETE FROM catalog_item_references WHERE record_id = ? AND rule_id = ?')->execute([$rid, $rule_id]);
                foreach ($ident as $type => $vals) {
                    foreach ($vals as $v) {
                        $this->pdo->prepare('INSERT IGNORE INTO catalog_item_identifiers (record_id, id_type, id_value, rule_id) VALUES (?,?,?,?)')->execute([$rid, $type, $v, $rule_id]);
                    }
                }
                foreach ($refs as $u) {
                    $this->pdo->prepare('INSERT IGNORE INTO catalog_item_references (record_id, url_hash, url, rule_id) VALUES (?,?,?,?)')->execute([$rid, hash('sha256', $u), $u, $rule_id]);
                }
                if ($old === false || (string) $old['content_hash'] !== $hash || (string) $old['status'] !== 'ok') {
                    $this->pdo->prepare('INSERT INTO catalog_enrichment_history (catalog_id, record_id, rule_id, content_hash, prev_hash, changed_at) VALUES (?,?,?,?,?,?)')
                        ->execute([$catalogId, $rid, $rule_id, $hash, $old !== false && (string) $old['status'] === 'ok' ? (string) $old['content_hash'] : null, $now]);
                }
                $this->refreshRecordHash($rid, $now);
            } elseif ($old !== false) { // letzter Erfolg bleibt: nur Versuchsfelder (bei nie erfolgreichen Zeilen auch der Status)
                if ((string) $old['status'] === 'ok') {
                    $this->pdo->prepare('UPDATE catalog_enrichment_results SET attempt_status = ?, attempt_code = ?, attempt_at = ?, attempts = attempts + 1 WHERE record_id = ? AND rule_id = ?')
                        ->execute([$status, $code, $now, $rid, $rule_id]);
                } else {
                    $this->pdo->prepare('UPDATE catalog_enrichment_results SET attempt_status = ?, attempt_code = ?, attempt_at = ?, attempts = attempts + 1, status = ?, code = ?, fetched_at = ? WHERE record_id = ? AND rule_id = ?')
                        ->execute([$status, $code, $now, $status, $code, $now, $rid, $rule_id]);
                }
            } else {
                $this->pdo->prepare("INSERT INTO catalog_enrichment_results (catalog_id, record_id, rule_id, rule_type, status, code, url_hash, config_hash, content_hash, data, provenance, fetched_at, last_ok_at, attempt_status, attempt_code, attempt_at, attempts, validity, result_schema)
                    VALUES (?,?,?,?,?,?, NULL,?,?, NULL, ?, ?, NULL, ?,?,?, 1, 'valid', ?)")
                    ->execute([$catalogId, $rid, $rule_id, (string) $rule['type'], $status, $code, $cfg, hash('sha256', ''), $prov, $now, $status, $code, $now, $schema]);
            }
            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return 'storage_error';
        }
        return 'stored';
    }

    /** Lifecycle-Angaben des Agents (ADR-CATALOG-031) strikt prüfen; fehlt etwas Gültiges, bleiben die Spalten leer (unbekannt). */
    private function lifecycle(mixed $l): ?array
    {
        if (!is_array($l)) {
            return null;
        }
        $hx = static fn (mixed $v, string $re): ?string => is_string($v) && preg_match($re, $v) === 1 ? $v : null;
        $rule = $hx($l['ruleHash'] ?? null, '/^[0-9a-f]{16}$/');
        $eval = $hx($l['evaluatedConfigHash'] ?? null, '/^[0-9a-f]{16}$/');
        if ($rule === null || $eval === null) {
            return null;
        }
        $at = is_string($l['evaluatedAt'] ?? null) ? strtotime($l['evaluatedAt']) : false;
        return ['rule' => $rule, 'eval' => $eval,
            'lp' => $hx($l['linkPolicyHash'] ?? null, '/^(off|[0-9a-f]{12,16})$/'),
            'fs' => $hx($l['factSchemaHash'] ?? null, '/^(none|[0-9a-f]{16})$/'),
            'ad' => $hx($l['adapterVersion'] ?? null, '/^[A-Za-z0-9_.:-]{1,32}$/'),
            'at' => $at !== false ? gmdate('Y-m-d H:i:s', $at) : $this->ts()];
    }

    /** Enrichment-Hash des Datensatzes aus den gültigen Ergebnissen neu bilden; `enriched_at` nur bei fachlicher Änderung. */
    private function refreshRecordHash(int $rid, string $now): void
    {
        $st = $this->pdo->prepare("SELECT rule_id, content_hash FROM catalog_enrichment_results WHERE record_id = ? AND status = 'ok' AND validity <> 'withdrawn' ORDER BY rule_id");
        $st->execute([$rid]);
        $parts = [];
        foreach ($st->fetchAll() as $r) {
            $parts[] = $r['rule_id'] . ':' . $r['content_hash'];
        }
        $h = $parts === [] ? null : hash('sha256', implode("\n", $parts));
        $cur = $this->pdo->prepare('SELECT enrichment_hash FROM catalog_records WHERE id = ?');
        $cur->execute([$rid]);
        $c = $cur->fetchColumn();
        if (($c === false ? null : ($c === null ? null : (string) $c)) !== $h) {
            $this->pdo->prepare('UPDATE catalog_records SET enrichment_hash = ?, enriched_at = ? WHERE id = ?')->execute([$h, $now, $rid]);
        }
    }

    /**
     * Frisches öffentliches Ergebnis zu derselben Adresse und Regelkonfiguration (Catalog-übergreifend): der Agent kann den Abruf sparen.
     * @return array<string,mixed>|null
     */
    public function cached(string $url, string $configHash, int $maxAgeDays = 7): ?array
    {
        $p = parse_url($url);
        if (($p['scheme'] ?? '') !== 'https' || preg_match('/^[0-9a-f]{16}$/', $configHash) !== 1) {
            return null;
        }
        $since = ($this->now)()->modify('-' . max(1, min(30, $maxAgeDays)) . ' days')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $st = $this->pdo->prepare("SELECT data, provenance, fetched_at FROM catalog_enrichment_results WHERE url_hash = ? AND config_hash = ? AND status = 'ok' AND fetched_at >= ? ORDER BY fetched_at DESC LIMIT 1");
        $st->execute([hash('sha256', $url), $configHash, $since]);
        $r = $st->fetch();
        return $r ? ['data' => json_decode((string) $r['data'], true), 'provenance' => json_decode((string) $r['provenance'], true), 'fetched_at' => $r['fetched_at']] : null;
    }
}
