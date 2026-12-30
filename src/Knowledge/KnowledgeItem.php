<?php

declare(strict_types=1);

namespace BlogSite\Knowledge;

use PDO;

/**
 * Wissensmodell v2 (ADR-DATA-005): fasst die Anreicherung eines Datensatzes batchweise zusammen
 * (Kennungen, Referenzen, Regelergebnisse mit Aktualität/Status). Liest nur vorhandene Tabellen, ruft nichts ab und schreibt nichts.
 */
final class KnowledgeItem
{
    public const SCHEMA = 2;
    public const LEVELS = ['summary', 'standard', 'full'];
    private const LIMITS = ['summary' => [0, 0, 0], 'standard' => [12, 5, 6], 'full' => [100, 40, 30]]; // Kennungen, Referenzen, Regeln

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function level(string $l): string
    {
        return in_array($l, self::LEVELS, true) ? $l : 'standard';
    }

    /**
     * @param list<int> $ids
     * @return array<int,array<string,mixed>> je Datensatz: identifiers[], references[], results[], enrichmentStatus, enrichmentHash, enrichedAt
     */
    public function forRecords(array $ids, string $level = 'standard'): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $level = self::level($level);
        if ($ids === []) {
            return [];
        }
        [$li, $lr, $lx] = self::LIMITS[$level];
        $cond = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['identifiers' => [], 'references' => [], 'results' => [], 'enrichmentStatus' => 'none', 'enrichmentHash' => null, 'enrichedAt' => null];
        }
        try {
            $q = $this->pdo->prepare("SELECT id, enrichment_hash, enriched_at FROM catalog_records WHERE id IN ($cond)");
            $q->execute($ids);
            foreach ($q->fetchAll() as $r) {
                $out[(int) $r['id']]['enrichmentHash'] = $r['enrichment_hash'] ?: null;
                $out[(int) $r['id']]['enrichedAt'] = $r['enriched_at'] ?: null;
            }
            if ($level === 'summary') {
                return $this->status($out);
            }
            $q = $this->pdo->prepare("SELECT record_id, id_type, id_value, rule_id FROM catalog_item_identifiers WHERE record_id IN ($cond) ORDER BY record_id, id_type, id_value, rule_id");
            $q->execute($ids);
            $seen = [];
            foreach ($q->fetchAll() as $r) {
                $rid = (int) $r['record_id'];
                $k = $rid . '|' . $r['id_type'] . '|' . $r['id_value'];
                if (!isset($seen[$k])) {
                    if (count($out[$rid]['identifiers']) >= $li) {
                        continue;
                    }
                    $seen[$k] = [$rid, count($out[$rid]['identifiers'])];
                    $out[$rid]['identifiers'][] = ['type' => (string) $r['id_type'], 'value' => (string) $r['id_value'], 'rules' => []];
                }
                [$rr, $ix] = $seen[$k];
                $out[$rr]['identifiers'][$ix]['rules'][] = (string) $r['rule_id'];
            }
            $q = $this->pdo->prepare("SELECT record_id, url, rule_id FROM catalog_item_references WHERE record_id IN ($cond) ORDER BY record_id, url, rule_id");
            $q->execute($ids);
            $seen = [];
            foreach ($q->fetchAll() as $r) {
                $rid = (int) $r['record_id'];
                $k = $rid . '|' . $r['url'];
                if (!isset($seen[$k])) {
                    if (count($out[$rid]['references']) >= $lr) {
                        continue;
                    }
                    $seen[$k] = [$rid, count($out[$rid]['references'])];
                    $out[$rid]['references'][] = ['url' => (string) $r['url'], 'rules' => []];
                }
                [$rr, $ix] = $seen[$k];
                $out[$rr]['references'][$ix]['rules'][] = (string) $r['rule_id'];
            }
            $q = $this->pdo->prepare("SELECT record_id, rule_id, rule_type, status, validity, last_ok_at, attempt_status, attempt_code, attempt_at, attempts, content_hash, data, provenance, fetched_at FROM catalog_enrichment_results WHERE record_id IN ($cond) ORDER BY record_id, rule_id");
            $q->execute($ids);
            foreach ($q->fetchAll() as $r) {
                $rid = (int) $r['record_id'];
                if (count($out[$rid]['results']) >= $lx) {
                    continue;
                }
                $data = json_decode((string) $r['data'], true);
                $prov = json_decode((string) $r['provenance'], true);
                $e = [
                    'rule' => (string) $r['rule_id'], 'type' => (string) $r['rule_type'], 'status' => (string) $r['status'], 'validity' => (string) $r['validity'],
                    'lastOkAt' => $r['last_ok_at'] ?: ($r['status'] === 'ok' ? $r['fetched_at'] : null),
                    'lastAttempt' => ['status' => $r['attempt_status'] ?: $r['status'], 'code' => $r['attempt_code'], 'at' => $r['attempt_at'] ?: $r['fetched_at'], 'attempts' => (int) $r['attempts']],
                    'contentHash' => (string) $r['content_hash'],
                ];
                if ($level === 'full') {
                    $e['data'] = is_array($data) ? $data : null;
                    $e['provenance'] = is_array($prov) ? $prov : null;
                } else { // Standard: Kurzform ohne Rohdaten
                    $e['fields'] = is_array($data) ? array_slice(array_keys($data), 0, 12) : [];
                    $e['source'] = is_array($prov) ? ($prov['host'] ?? $prov['url'] ?? null) : null;
                }
                $out[$rid]['results'][] = $e;
            }
        } catch (\Throwable) { // ohne Migration 055/063 bleibt die Anreicherung leer (kompatibel)
            return $this->status($out);
        }
        return $this->status($out);
    }

    /** @param array<int,array<string,mixed>> $out @return array<int,array<string,mixed>> */
    private function status(array $out): array
    {
        foreach ($out as &$o) {
            $res = $o['results'];
            if ($res === []) {
                $o['enrichmentStatus'] = $o['enrichmentHash'] !== null ? 'complete' : 'none';
                continue;
            }
            $ok = count(array_filter($res, static fn($r) => $r['lastOkAt'] !== null));
            $o['enrichmentStatus'] = $ok === count($res) ? 'complete' : ($ok > 0 ? 'partial' : 'failed');
        }
        unset($o);
        return $out;
    }
}
