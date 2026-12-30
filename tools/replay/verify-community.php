<?php
// Security Community (test_replay): Datensätze je Quelle, V2-Ergebnisse je Regel/Status, Artikelanreicherung (Fixture-Treffer), Wissensauswahl. Ausgabe JSON.
putenv('DB_NAME=test_replay');
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = BlogSite\Db::pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'test_replay') { exit("falsche DB\n"); }
$q = fn(string $sql) => $pdo->query($sql)->fetchAll();
$cat = "(SELECT id FROM catalogs WHERE catalog_key = 'blogsite.security-community')";
$out = ['recordsPerSource' => $q("SELECT source_id, COUNT(*) n, SUM(classification='lookup') lookups FROM catalog_records WHERE catalog_id = $cat GROUP BY source_id ORDER BY source_id"),
  'resultsPerRule' => $q("SELECT e.rule_id, e.rule_type, e.status, COUNT(*) n FROM catalog_enrichment_results e JOIN catalog_records r ON r.id = e.record_id WHERE r.catalog_id = $cat GROUP BY e.rule_id, e.rule_type, e.status ORDER BY e.rule_id, e.status"),
  'okSample' => $q("SELECT r.source_id, r.title, e.rule_id, LEFT(e.data, 600) d FROM catalog_enrichment_results e JOIN catalog_records r ON r.id = e.record_id WHERE r.catalog_id = $cat AND e.status = 'ok' AND e.rule_type = 'article_url' LIMIT 3"),
  'identifiers' => $q("SELECT i.id_type, COUNT(DISTINCT i.id_value) n FROM catalog_item_identifiers i JOIN catalog_records r ON r.id = i.record_id WHERE r.catalog_id = $cat GROUP BY i.id_type")];
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
