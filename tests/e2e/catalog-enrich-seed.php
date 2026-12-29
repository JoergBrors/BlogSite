<?php
// Legt für den Browser-Test einen synthetischen V1-Catalog an (tst-e2e-v1) bzw. räumt alle tst-e2e-* wieder auf. Aufruf: catalog-enrich-seed.php seed|clean
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$p = BlogSite\Db::pdo();
$repo = new BlogSite\Catalog\CatalogRepository($p, fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
if (($argv[1] ?? '') === 'seed') {
    $repo->save(['id' => 'tst-e2e-v1', 'name' => 'E2E V1', 'visibility' => 'public', 'retention_days' => 30, 'sources' => [['id' => 'feed-a', 'name' => 'Feed A', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'trust' => 'official']], 'processing' => [['type' => 'normalize']]], 'test-e2e');
    echo "seeded\n";
    return;
}
if (($argv[1] ?? '') === 'progress') { // Live-Status über die echte Agent-Operation (AgentPush::catalogs op enrich_progress)
    $ap = new BlogSite\Connect\AgentPush($p, fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
    echo json_encode($ap->catalogs(0, ['op' => 'enrich_progress', 'catalog' => $argv[2], 'rule' => 'art', 'ruleType' => 'article_url', 'ruleIndex' => 1, 'ruleCount' => 2, 'done' => (int) ($argv[3] ?? 7), 'total' => 20, 'ok' => 5, 'failed' => 1, 'requests' => 6, 'cacheHits' => 2])), "\n";
    return;
}
if (($argv[1] ?? '') === 'runs') { // synthetische Messwerte für die Cockpit-Ansicht
    $q = $p->prepare('SELECT id FROM catalogs WHERE catalog_key = ?'); $q->execute([$argv[2] ?? 'tst-e2e-v1']); $id = (int) $q->fetchColumn();
    $ins = $p->prepare("INSERT INTO catalog_enrichment_runs (catalog_id, rule_id, kind, requests, cache_hits, n_ok, n_failed, n_skipped, bytes, ms, codes, created_at) VALUES (?,?,?,?,?,?,?,?,0,0,'{}',?)");
    foreach ([[6, 'legacy', 70], [6, 'universal', 45], [5, 'legacy', 85], [5, 'universal', 98], [4, 'legacy', 75], [4, 'universal', 120], [3, 'legacy', 93], [3, 'universal', 155], [2, 'universal', 170], [1, 'universal', 138], [0, 'universal', 190], [0, 'legacy', 78]] as [$d, $k, $ok]) {
        $ins->execute([$id, $k === 'legacy' ? 'lk' : 'art', $k, 40, 200, $ok, 3, 5, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify("-$d days")->format('Y-m-d H:i:s')]);
    }
    echo "runs\n";
    return;
}
try { $p->exec("DELETE FROM enrichment_profiles WHERE profile_key LIKE 'tst-%'"); } catch (\Throwable) {}
$n = 0;
foreach ($p->query("SELECT catalog_key FROM catalogs WHERE catalog_key LIKE 'tst-e2e-%'")->fetchAll(PDO::FETCH_COLUMN) as $k) { $repo->delete((string) $k); $n++; }
echo "cleaned $n\n";
