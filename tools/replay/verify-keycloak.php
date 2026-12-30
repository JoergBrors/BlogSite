<?php
// Prüft in test_replay (Stufen 3–10): gespeicherter Originaldatensatz, Lookup-Datensätze, V2-Ergebnisse, Kennungen, KnowledgeQuery. Ausgabe: JSON.
putenv('DB_NAME=test_replay');
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = BlogSite\Db::pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'test_replay') { exit("falsche DB\n"); }
$exp = json_decode(file_get_contents($argv[1]), true)[$argv[2] ?? 'keycloak'];
$cat = 'blogsite.security-radar';
$out = [];
$q = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); })();
foreach ($exp as $cve => $e) {
    $rec = $q("SELECT r.id, r.source_id, r.external_id, r.classification, r.title, r.enrichment_hash FROM catalog_records r JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = ? AND (r.external_id = ? OR r.title LIKE ? OR r.attributes LIKE ?)", [$cat, $cve, "%$cve%", "%$cve%"]);
    $lookups = array_values(array_filter($rec, fn($r) => $r['classification'] === 'lookup'));
    $orig = array_values(array_filter($rec, fn($r) => $r['classification'] !== 'lookup'));
    $ids = array_column($orig, 'id');
    $res = $ids ? $q('SELECT record_id, rule_id, rule_type, status FROM catalog_enrichment_results WHERE record_id IN (' . implode(',', array_map('intval', $ids)) . ')') : [];
    $ident = $ids ? $q('SELECT DISTINCT id_type, id_value FROM catalog_item_identifiers WHERE record_id IN (' . implode(',', array_map('intval', $ids)) . ')') : [];
    $out[$cve] = ['originalRecords' => array_map(fn($r) => ['id' => (int) $r['id'], 'source' => $r['source_id']], $orig), 'lookupRecordSources' => array_column($lookups, 'source_id'), 'v2Results' => $res, 'identifiers' => $ident];
}
$kq = new BlogSite\Knowledge\KnowledgeQuery($pdo, fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
$items = $kq->select([$cat], gmdate('Y-m-d H:i:s', time() - 400 * 86400), 100);
$out['_knowledge'] = ['returned' => count($items), 'items' => array_values(array_filter($items, fn($i) => preg_match('/' . implode('|', array_keys($exp)) . '/', json_encode($i)) === 1))];
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
