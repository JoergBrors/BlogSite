<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

use PDO;

/** Live-Status der Anreicherung (ADR-CATALOG-028): nur Zähler und Regelkennung vom Agent, nie Inhalte; verfällt nach TTL. */
final class EnrichmentProgress
{
    public const TTL = 180;

    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @param array<string,mixed> $in Meldung des Agents (op enrich_progress); ungültige Werte werden begrenzt, nie übernommen. */
    public function report(int $catalogId, string $runtime, array $in): void
    {
        if (($in['state'] ?? '') === 'end') {
            $this->pdo->prepare('DELETE FROM catalog_enrich_progress WHERE catalog_id = ?')->execute([$catalogId]);
            return;
        }
        $rule = preg_replace('/[^A-Za-z0-9_.-]/', '', (string) ($in['rule'] ?? '')) ?? '';
        $type = preg_replace('/[^a-z0-9_]/', '', (string) ($in['ruleType'] ?? '')) ?? '';
        if ($rule === '') {
            throw new \InvalidArgumentException('rule');
        }
        $n = static fn(string $k, int $max = 1_000_000): int => max(0, min($max, (int) ($in[$k] ?? 0)));
        $ts = gmdate('Y-m-d H:i:s', ($this->now)()->getTimestamp());
        $count = max($n('ruleCount', 500), $n('ruleIndex', 500));
        $this->pdo->prepare('INSERT INTO catalog_enrich_progress (catalog_id, runtime, rule_id, rule_type, rule_index, rule_count, done, total, n_ok, n_failed, requests, cache_hits, started_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE runtime = VALUES(runtime), rule_id = VALUES(rule_id), rule_type = VALUES(rule_type), rule_index = VALUES(rule_index), rule_count = VALUES(rule_count), done = VALUES(done), total = VALUES(total), n_ok = VALUES(n_ok), n_failed = VALUES(n_failed), requests = VALUES(requests), cache_hits = VALUES(cache_hits), updated_at = VALUES(updated_at)')
            ->execute([$catalogId, mb_substr($runtime, 0, 80), mb_substr($rule, 0, 60), mb_substr($type, 0, 40), $n('ruleIndex', 500), $count, $n('done'), $n('total'), $n('ok'), $n('failed'), $n('requests'), $n('cacheHits'), $ts, $ts]);
    }

    /** @return array<int,array<string,mixed>> aktuelle (nicht verfallene) Meldungen je Catalog-ID */
    public function current(): array
    {
        $st = $this->pdo->prepare('SELECT * FROM catalog_enrich_progress WHERE updated_at >= ?');
        $st->execute([gmdate('Y-m-d H:i:s', ($this->now)()->getTimestamp() - self::TTL)]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[(int) $r['catalog_id']] = ['runtime' => (string) $r['runtime'], 'rule' => (string) $r['rule_id'], 'type' => (string) $r['rule_type'], 'ruleIndex' => (int) $r['rule_index'], 'ruleCount' => (int) $r['rule_count'], 'done' => (int) $r['done'], 'total' => (int) $r['total'], 'ok' => (int) $r['n_ok'], 'failed' => (int) $r['n_failed'], 'requests' => (int) $r['requests'], 'cacheHits' => (int) $r['cache_hits'], 'since' => (string) $r['started_at'], 'updated' => (string) $r['updated_at']];
        }
        return $out;
    }
}
