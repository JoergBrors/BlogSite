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
    private const IDENT = ['cve' => '/^CVE-\d{4}-\d{4,7}$/', 'ghsa' => '/^GHSA(-[2-9cfghjmpqrvwx]{4}){3}$/', 'cwe' => '/^CWE-\d{1,5}$/', 'mitre_attack' => '/^T\d{4}(\.\d{3})?$/'];

    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return array{stored:int,rejected:int,runs:int} @throws \InvalidArgumentException */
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
        foreach ($results as $x) {
            $rule = is_array($x) ? ($rules[(string) ($x['rule'] ?? '')] ?? null) : null;
            if ($rule === null || !$this->one((int) $g['id'], $rule, $x)) {
                $rejected++;
                continue;
            }
            $stored++;
        }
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
        return ['stored' => $stored, 'rejected' => $rejected, 'runs' => $runs];
    }

    /** @param array<string,mixed> $rule @param array<string,mixed> $x */
    private function one(int $catalogId, array $rule, array $x): bool
    {
        $st = $this->pdo->prepare('SELECT id FROM catalog_records WHERE catalog_id = ? AND external_id = ? ORDER BY id LIMIT 1');
        $st->execute([$catalogId, substr((string) ($x['external_id'] ?? ''), 0, 190)]);
        $rid = $st->fetchColumn();
        $status = (string) ($x['status'] ?? '');
        if ($rid === false || !in_array($status, ['ok', 'failed', 'skipped', 'unavailable', 'deferred'], true)) {
            return false;
        }
        $hosts = array_map('strtolower', (array) ($rule['http']['allowedHosts'] ?? []));
        $url = null;
        if (in_array($rule['type'], ['article_url', 'reference_url'], true) && is_array($x['data'] ?? null)) {
            $p = parse_url((string) ($x['data']['url'] ?? ''));
            if (($p['scheme'] ?? '') !== 'https' || !in_array(strtolower((string) ($p['host'] ?? '')), $hosts, true) || isset($p['user']) || isset($p['pass'])) {
                return false; // Server erzwingt die Hosts der gespeicherten Regel erneut
            }
            $url = (string) $x['data']['url'];
        }
        $data = isset($x['data']) ? json_encode($x['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
        $prov = json_encode(array_slice((array) ($x['provenance'] ?? []), 0, 200), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($data === false || ($data !== null && strlen($data) > self::MAX_DATA) || $prov === false || strlen($prov) > self::MAX_DATA) {
            return false;
        }
        $cfg = isset($x['configHash']) && preg_match('/^[0-9a-f]{16}$/', (string) $x['configHash']) === 1 ? (string) $x['configHash'] : null;
        $this->pdo->prepare('REPLACE INTO catalog_enrichment_results (catalog_id, record_id, rule_id, rule_type, status, code, url_hash, config_hash, content_hash, data, provenance, fetched_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$catalogId, (int) $rid, (string) $rule['id'], (string) $rule['type'], $status, preg_match('/^[a-z0-9_:.-]{1,40}$/', (string) ($x['code'] ?? '')) === 1 ? (string) $x['code'] : 'ok', $url !== null ? hash('sha256', $url) : null, $cfg, hash('sha256', (string) $data . $prov), $data, $prov, $this->ts()]);
        $this->pdo->prepare('DELETE FROM catalog_item_identifiers WHERE record_id = ? AND rule_id = ?')->execute([(int) $rid, (string) $rule['id']]);
        $this->pdo->prepare('DELETE FROM catalog_item_references WHERE record_id = ? AND rule_id = ?')->execute([(int) $rid, (string) $rule['id']]);
        foreach ((array) ($x['identifiers'] ?? []) as $type => $vals) {
            if (!isset(self::IDENT[(string) $type]) || !is_array($vals)) {
                continue;
            }
            foreach (array_slice($vals, 0, 50) as $v) {
                if (is_string($v) && preg_match(self::IDENT[$type], $v) === 1) {
                    $this->pdo->prepare('INSERT IGNORE INTO catalog_item_identifiers (record_id, id_type, id_value, rule_id) VALUES (?,?,?,?)')->execute([(int) $rid, $type, $v, (string) $rule['id']]);
                }
            }
        }
        foreach (array_slice((array) ($x['references'] ?? []), 0, 50) as $u) {
            $p = is_string($u) && strlen($u) <= 500 ? parse_url($u) : false;
            if ($p && ($p['scheme'] ?? '') === 'https' && !isset($p['user']) && !isset($p['pass'])) {
                $this->pdo->prepare('INSERT IGNORE INTO catalog_item_references (record_id, url_hash, url, rule_id) VALUES (?,?,?,?)')->execute([(int) $rid, hash('sha256', $u), $u, (string) $rule['id']]);
            }
        }
        return true;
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
